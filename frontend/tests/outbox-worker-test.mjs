/**
 * ITI ERP — Outbox worker end-to-end test
 * Run: node tests/outbox-worker-test.mjs   (npm run test:outbox)
 *
 * Requires a disposable test API/database (see tests/README.md). A small local SMTP server captures
 * the mail, the worker is run for real, and the database rows are checked afterwards.
 *
 * Covers: a valid reset email is delivered and its stored token is erased; a token that was superseded
 * (invalidated by a newer request) or already consumed is cancelled without sending; legacy v1
 * ciphertext still decrypts while OUTBOX_ENCRYPTION_KEY (v2) is set; a refused SMS with a long Hindi reason does
 * not hold back the next one; an SMS with no clear answer, or left by a stopped worker, is not sent twice.
 */
import http from 'node:http'
import net from 'node:net'
import { spawn, spawnSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'
import { randomBytes } from 'node:crypto'
import { assertDisposableTestApi } from './test-environment.mjs'

const API_BASE = process.env.API_BASE || 'http://127.0.0.1:8080'
const fixturesPath = fileURLToPath(new URL('../../backend/tests/outbox-fixtures.php', import.meta.url))
const workerPath = fileURLToPath(new URL('../../backend/bin/send-email-outbox.php', import.meta.url))
const AUTH_KEY = process.env.AUTH_HMAC_KEY || 'test-hmac-key-minimum-32-characters-long'
const OUTBOX_KEY = 'outbox-worker-test-key-0123456789abcdef'

const results = { passed: 0, failed: 0, errors: [] }
function log(label, ok, detail = '') {
  console.log(`  ${ok ? '✓' : '✗'} ${label}${detail ? ' — ' + detail : ''}`)
  if (ok) results.passed++
  else { results.failed++; results.errors.push(`${label}${detail ? ': ' + detail : ''}`) }
}

function baseEnv(extra = {}) {
  return {
    ...process.env,
    APP_ENV: 'testing',
    ...(process.env.TEST_DB_NAME ? { DB_NAME: process.env.TEST_DB_NAME } : {}),
    AUTH_HMAC_KEY: AUTH_KEY,
    OUTBOX_ENCRYPTION_KEY: OUTBOX_KEY,
    ...extra,
  }
}

function runFixture(...args) {
  const result = spawnSync(process.env.PHP_BINARY || 'php', [fixturesPath, ...args.map(String)], {
    encoding: 'utf8',
    env: baseEnv(),
  })
  if (result.error) throw result.error
  if (result.status !== 0) throw new Error(result.stderr.trim() || `Outbox fixture failed (${args[0]}).`)
  return JSON.parse(result.stdout)
}

/** Run the worker without blocking: the SMTP server it talks to lives in this same process. */
function runWorker(env) {
  return new Promise((resolve, reject) => {
    const child = spawn(process.env.PHP_BINARY || 'php', [workerPath], { env, timeout: 60000 })
    let stdout = ''
    let stderr = ''
    child.stdout.on('data', (chunk) => { stdout += chunk })
    child.stderr.on('data', (chunk) => { stderr += chunk })
    child.on('error', reject)
    child.on('close', (status) => resolve({ status, stdout, stderr }))
  })
}

/** Minimal SMTP server that accepts AUTH PLAIN/LOGIN and stores each message body. */
function startSmtpServer() {
  const messages = []
  const server = net.createServer((socket) => {
    socket.setEncoding('utf8')
    let buffer = ''
    let inData = false
    let data = ''
    let authStep = 0
    const reply = (line) => socket.write(line + '\r\n')
    reply('220 outbox-test.local ESMTP ready')
    socket.on('data', (chunk) => {
      buffer += chunk
      let index
      while ((index = buffer.indexOf('\r\n')) !== -1) {
        const line = buffer.slice(0, index)
        buffer = buffer.slice(index + 2)
        if (inData) {
          if (line === '.') {
            inData = false
            messages.push(data)
            data = ''
            reply('250 2.0.0 OK queued')
          } else {
            data += line + '\r\n'
          }
          continue
        }
        const upper = line.toUpperCase()
        if (authStep === 1) { authStep = 2; reply('334 UGFzc3dvcmQ6'); continue }
        if (authStep === 2) { authStep = 0; reply('235 2.7.0 Authentication successful'); continue }
        if (upper.startsWith('EHLO') || upper.startsWith('HELO')) {
          socket.write('250-outbox-test.local\r\n250-AUTH PLAIN LOGIN\r\n250 SIZE 10485760\r\n')
        } else if (upper.startsWith('AUTH PLAIN')) reply('235 2.7.0 Authentication successful')
        else if (upper.startsWith('AUTH LOGIN')) { authStep = 1; reply('334 VXNlcm5hbWU6') }
        else if (upper.startsWith('MAIL FROM')) reply('250 2.1.0 OK')
        else if (upper.startsWith('RCPT TO')) reply('250 2.1.5 OK')
        else if (upper === 'DATA') { inData = true; data = ''; reply('354 End data with <CR><LF>.<CR><LF>') }
        else if (upper === 'QUIT') { reply('221 2.0.0 Bye'); socket.end() }
        else reply('250 OK')
      }
    })
    socket.on('error', () => {})
  })
  return new Promise((resolve) => {
    server.listen(0, '127.0.0.1', () => resolve({ server, port: server.address().port, messages }))
  })
}

/** Stand-in for Fast2SMS: the last digit of the number picks the answer. */
function startSmsServer() {
  const numbers = []
  const server = http.createServer((request, response) => {
    let body = ''
    request.on('data', (chunk) => { body += chunk })
    request.on('end', () => {
      const number = JSON.parse(body).numbers
      numbers.push(number)
      if (number.endsWith('1')) response.end(JSON.stringify({ return: false, message: 'a' + 'संदेश स्वीकृत नहीं है '.repeat(40) }))
      else if (number.endsWith('2')) response.destroy()
      else response.end(JSON.stringify({ return: true, request_id: 'x' }))
    })
  })
  return new Promise((resolve) => server.listen(0, '127.0.0.1', () => resolve({ server, numbers, url: `http://127.0.0.1:${server.address().port}/` })))
}

async function testSms() {
  const sms = await startSmsServer()
  try {
    const [refused, lost, accepted, stopped] = ['9000000001', '9000000002', '9000000003', '9000000004']
    const ids = runFixture('seed-sms', stopped, refused, lost, accepted)
    runFixture('mark-sending', ids[stopped])
    const env = baseEnv({ SMS_API_URL: sms.url })
    for (const run of [1, 2]) {
      const worker = await runWorker(env)
      log(`SMS run ${run} exits successfully`, worker.status === 0, (worker.stderr || '').trim())
    }
    const status = (number) => runFixture('row', ids[number])
    log('SMS refused with a long Hindi reason is FAILED', status(refused).status === 'FAILED' && status(refused).last_error.includes('संदेश'), JSON.stringify(status(refused)))
    log('the SMS behind it is SENT', status(accepted).status === 'SENT', JSON.stringify(status(accepted)))
    log('SMS whose answer was lost is UNCLEAR', status(lost).status === 'UNCLEAR', JSON.stringify(status(lost)))
    log('SMS left by a stopped worker is UNCLEAR', status(stopped).status === 'UNCLEAR', JSON.stringify(status(stopped)))
    log('no SMS went out twice', [refused, lost, accepted].every((number) => sms.numbers.filter((item) => item === number).length === 1) && !sms.numbers.includes(stopped), sms.numbers.join(' '))
  } finally {
    sms.server.close()
    runFixture('remove-sms-account')
  }
}

/** Joined text of one SMTP message with quoted-printable soft line breaks removed. */
function flattened(message) {
  return message.replace(/=\r\n/g, '').replace(/=3D/gi, '=')
}

async function run() {
  console.log('╔═══════════════════════════════════════════════════════════╗')
  console.log('║  ITI ERP — Outbox Worker End-to-End Test                  ║')
  console.log('╚═══════════════════════════════════════════════════════════╝')

  let smtp
  try {
    await assertDisposableTestApi(API_BASE)
    smtp = await startSmtpServer()
    const suffix = randomBytes(4).toString('hex')
    const email = (name) => `outbox_${name}_${suffix}@test.local`
    const username = (name) => `outbox_${name}_${suffix}`

    const valid = runFixture('seed', 'PASSWORD_RESET', email('valid'), username('valid'), 'valid', 'current')
    const legacy = runFixture('seed', 'PASSWORD_RESET', email('legacy'), username('legacy'), 'valid', 'legacy')
    const superseded = runFixture('seed', 'PASSWORD_RESET', email('superseded'), username('superseded'), 'superseded', 'current')
    const consumed = runFixture('seed', 'PRINCIPAL_INVITATION', email('consumed'), username('consumed'), 'consumed', 'legacy')

    log('valid row queued with v2 ciphertext', valid.cipher_version === 'v2', valid.cipher_version)
    log('legacy row queued with v1 ciphertext', legacy.cipher_version === 'v1', legacy.cipher_version)

    const worker = await runWorker(baseEnv({
      SMTP_HOST: '127.0.0.1',
      SMTP_PORT: String(smtp.port),
      SMTP_USERNAME: 'outbox-test',
      SMTP_PASSWORD: 'outbox-test-password',
      SMTP_ENCRYPTION: '',
      MAIL_FROM_ADDRESS: 'noreply@test.local',
      MAIL_FROM_NAME: 'ITI ERP',
      APP_URL: 'http://127.0.0.1:5173',
    }))
    log('worker exits successfully', worker.status === 0, (worker.stderr || '').trim())
    let report = null
    try { report = JSON.parse((worker.stdout || '').trim().split('\n').pop()) } catch { report = null }
    log('worker prints a JSON report', report !== null, worker.stdout)
    log('worker processed at least the four seeded rows', (report?.processed ?? 0) >= 4, JSON.stringify(report))

    const texts = smtp.messages.map(flattened)
    const containing = (token) => texts.filter((text) => text.includes(token))
    log('valid token was emailed', containing(valid.token).length === 1, `found ${containing(valid.token).length}`)
    log('legacy v1 token was emailed with a v2 key configured', containing(legacy.token).length === 1)
    log('superseded token was not emailed', containing(superseded.token).length === 0)
    log('consumed token was not emailed', containing(consumed.token).length === 0)

    const validRow = runFixture('row', valid.outbox_id)
    log('valid row is SENT', validRow.status === 'SENT', JSON.stringify(validRow))
    log('valid row token was erased after sending', validRow.token_stored === false)
    log('valid row has no stored error', validRow.last_error === null)

    const legacyRow = runFixture('row', legacy.outbox_id)
    log('legacy row is SENT', legacyRow.status === 'SENT', JSON.stringify(legacyRow))
    log('legacy row token was erased after sending', legacyRow.token_stored === false)

    const supersededRow = runFixture('row', superseded.outbox_id)
    log('superseded row is CANCELLED', supersededRow.status === 'CANCELLED', JSON.stringify(supersededRow))
    log('superseded row token was erased', supersededRow.token_stored === false)
    log('superseded row records the reason', supersededRow.last_error === 'Token is no longer valid', String(supersededRow.last_error))

    const consumedRow = runFixture('row', consumed.outbox_id)
    log('consumed row is CANCELLED', consumedRow.status === 'CANCELLED', JSON.stringify(consumedRow))
    log('consumed row token was erased', consumedRow.token_stored === false)

    await testSms()
  } catch (error) {
    results.failed++
    results.errors.push('FATAL: ' + error.message)
    console.error('\n✗ FATAL:', error.message)
  } finally {
    if (smtp) smtp.server.close()
  }

  console.log(`\nOutbox worker test: ${results.passed} passed, ${results.failed} failed.`)
  if (results.errors.length) results.errors.forEach((error) => console.log('  - ' + error))
  process.exit(results.failed > 0 ? 1 : 0)
}

run()
