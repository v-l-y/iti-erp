// Browser end-to-end test of the institute workflow as a fresh Principal, through the real UI.
//
//   php -S 127.0.0.1:8080 -t backend/public backend/public/router.php   (Vite proxies /api to :8080)
//   npm run dev                                                          (http://127.0.0.1:5173)
//   node tests/e2e-ui.mjs                                                (from frontend/)
//
// Needs the shared masters seeded as in backend/README.md (Mechanic Diesel, shifts, ACTIVE 2025 REGULAR intake).
// Screenshots go to frontend/tests/screenshots (git-ignored). Env: UI_BASE, PHP, HEADED=1.
import { chromium } from 'playwright'
import { execFileSync } from 'node:child_process'
import { existsSync, mkdirSync } from 'node:fs'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'

const HERE = dirname(fileURLToPath(import.meta.url))
const ROOT = join(HERE, '..', '..')
const SHOTS = join(HERE, 'screenshots')
const BASE = process.env.UI_BASE || 'http://127.0.0.1:5173'
const PHP = process.env.PHP || (existsSync('C:/xampp/php/php.exe') ? 'C:/xampp/php/php.exe' : 'php')
const RUN = Date.now().toString().slice(-7)
const PASSWORD = `Ui-e2e-pass-${RUN}`
mkdirSync(SHOTS, { recursive: true })

const results = []
const consoleErrors = []
const serverErrors = []
let page

function record(name, ok, detail = '') {
  results.push({ name, ok, detail })
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${detail ? `  -- ${detail}` : ''}`)
}
async function shot(name) { await page.screenshot({ path: join(SHOTS, `${name}.png`), fullPage: true }) }
async function step(name, fn) {
  try { await fn(); record(name, true) }
  catch (error) {
    record(name, false, error.message.split('\n')[0])
    await shot(`FAIL-${name.replace(/[^a-z0-9]+/gi, '-')}`).catch(() => {})
    throw error
  }
}

async function open(path, tab) {
  await page.goto(`${BASE}/app/${path}${tab ? `?tab=${tab}` : ''}`)
  await page.waitForLoadState('networkidle')
}
async function openCreate(label) {
  await page.locator('.command-actions').getByRole('button', { name: label, exact: true }).first().click()
  await page.getByRole('dialog').waitFor()
}
const dialog = () => page.getByRole('dialog')
async function fill(sid, name, value) { await dialog().locator(`#${sid}-${name}`).fill(String(value)) }
const typeInPicker = async (text) => { const box = page.locator('.p-select-overlay:visible input.p-select-filter'); await page.waitForTimeout(250); if (await box.last().isVisible().catch(() => false)) { const term = typeof text === 'string' ? text : text.source.split('.*').join(' ').split('\\').join('').split('^').join('').split('$').join('').trim(); await box.last().fill(term); await page.waitForTimeout(1200) } }
async function choose(sid, name, text) {
  await dialog().locator(`#${sid}-${name}`).click()
  await typeInPicker(text)
  await page.locator('.p-select-overlay:visible').getByRole('option', { name: text }).first().click()
}
async function typeDate(sid, name, ddmmyyyy) {
  const input = dialog().locator(`#${sid}-${name}`)
  await input.fill(ddmmyyyy)
  await input.press('Escape')
}
async function saveRecord(expectText = null) {
  await dialog().locator('.form-actions button[type=submit]').click()
  // Saved when no dialog remains visible; failed when the dialog shows an error.
  const handle = await page.waitForFunction(() => {
    const visible = [...document.querySelectorAll('.p-dialog')].filter(node => node.offsetParent !== null)
    if (!visible.length) return 'saved'
    const error = visible.map(node => node.querySelector('.error-notice')).find(Boolean)
    return error ? `error:${error.textContent.trim()}` : false
  }, null, { timeout: 15000 })
  const outcome = await handle.jsonValue()
  if (outcome.startsWith('error:')) throw new Error(`Form did not save: ${outcome.slice(6)}`)
  if (expectText) await page.getByText(expectText).first().waitFor()
}
async function rowAction(rowText, label) {
  const row = page.locator('tr', { hasText: rowText }).first()
  await row.getByRole('button', { name: label }).click()
}
// Timestamps must render in India Standard Time ("YYYY-MM-DD HH:MM IST") and match the current IST date.
async function expectIst(locator, where) {
  const text = await locator.textContent()
  const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date())
  const match = text.match(/(\d{4}-\d{2}-\d{2}) \d{2}:\d{2} IST/)
  if (!match) throw new Error(`No IST timestamp in ${where}: ${text}`)
  if (match[1] !== today) throw new Error(`${where} shows ${match[0]}, expected today's IST date ${today}`)
  record(`Timestamp shown in IST on ${where}`, true, match[0])
}
async function noticeText() { return (await page.locator('.success-notice').first().textContent({ timeout: 15000 })).trim() }
async function expectNoError() {
  const err = page.locator('.error-notice')
  if (await err.count() && await err.first().isVisible()) throw new Error(await err.first().textContent())
}

async function main() {
  const executablePath = existsSync('/opt/pw-browsers/chromium') ? '/opt/pw-browsers/chromium' : undefined
  const headless = !process.env.HEADED
  // Use Playwright's own Chromium when installed, otherwise the machine's Chrome or Edge.
  let browser
  for (const options of [{ executablePath }, { channel: 'chrome' }, { channel: 'msedge' }]) {
    try { browser = await chromium.launch({ headless, ...options }); break } catch (error) { if (options.channel === 'msedge') throw error }
  }
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 } })
  page = await context.newPage()
  page.on('console', msg => { if (msg.type() === 'error') consoleErrors.push(`${msg.text()} [${msg.location()?.url || ''}]`) })
  page.on('pageerror', error => consoleErrors.push(error.message))
  page.on('response', response => {
    if (response.url().includes('/api/') && response.status() >= 500) serverErrors.push(`${response.status()} ${response.url()}`)
    if (response.status() === 404) consoleErrors.push(`404 ${response.url()}`)
  })

  const username = `uip${RUN}`
  const out = execFileSync(PHP, ['backend/bin/invite-principal.php', `ui.principal.${RUN}@example.test`, username], { cwd: ROOT, encoding: 'utf8' })
  const token = out.trim().split(/\r?\n/).pop().trim()

  try {
    await step('Activate invitation in the login screen', async () => {
      await page.goto(`${BASE}/login`)
      await page.getByRole('button', { name: 'Have an invitation? Activate account' }).click()
      await page.locator('#invite-token').fill(token)
      await page.locator('#auth-password').fill(PASSWORD)
      await page.locator('#auth-confirm-password').fill(PASSWORD)
      await page.getByRole('button', { name: 'Activate account' }).click()
      await page.getByText('Account activated').waitFor()
    })
    await step('Sign in as the new Principal', async () => {
      await page.locator('#auth-identifier').fill(username)
      await page.locator('#auth-password').fill(PASSWORD)
      await page.getByRole('button', { name: 'Sign in' }).click()
      await page.waitForURL(/\/app/)
      await shot('01-first-login')
    })
    await step('Overview leads a new Principal to institute setup', async () => {
      await page.getByText('Set up your institute.').waitFor()
      await page.getByRole('link', { name: 'Start institute setup' }).click()
      await page.waitForURL(/\/app\/institute/)
      await page.waitForLoadState('networkidle')
      if (!(await page.locator('nav').getByText('Institute', { exact: true }).count())) throw new Error('Institute is missing from the menu before setup')
    })
    await step('First institute setup', async () => {
      await open('institute', 'profile')
      await openCreate(await page.getByRole('button', { name: /New|Create|Set up/ }).first().textContent().then(t => t.trim()))
      await fill('profile', 'official_name', `UI Test ITI ${RUN}`)
      await fill('profile', 'mis_code', `UI${RUN}`)
      await fill('profile', 'address_line', 'Station Road')
      await fill('profile', 'village_city', 'Hajipur')
      await fill('profile', 'district', 'Vaishali')
      await fill('profile', 'pin_code', '844101')
      await saveRecord()
      await page.reload()
      await page.waitForLoadState('networkidle')
    })
    await step('Institute profile view and edit', async () => {
      await open('institute')
      await page.getByRole('button', { name: 'Edit profile' }).click()
      await page.locator('#institute-contact_number').fill('06224000000')
      await page.locator('#institute-block_locality').fill('Hajipur Sadar')
      await page.getByRole('button', { name: 'Save profile' }).click()
      await page.getByText('Institute profile updated.').waitFor()
      await page.getByText('Hajipur Sadar').first().waitFor()
      await shot('02-institute-profile')
    })
    await step('Academic Session Master shows the official code and is read-only', async () => {
      await open('batches', 'sessions')
      await page.locator('tr', { hasText: '82026' }).first().waitFor()
      if (await page.locator('.command-actions button').filter({ hasText: /Create|Save/ }).count()) throw new Error('Session Master offers a write action')
      await shot('academic-session-master')
      await open('batches', 'intakes')
      await page.getByRole('columnheader', { name: 'Session Code', exact: true }).waitFor()
      await page.locator('tr', { hasText: 'Six Months — Batch-II' }).first().waitFor()
      await shot('academic-intakes-linked-sessions')
    })
    await step('Create trade unit', async () => {
      await open('trade-units', 'units')
      await openCreate(await page.locator('.command-actions button').last().textContent().then(t => t.trim()))
      await choose('units', 'cts_trade_id', 'Mechanic Diesel')
      await page.locator('#units-unit_number').fill('1')
      await saveRecord()
      await page.locator('tr', { hasText: 'Mechanic Diesel' }).first().waitFor()
    })
    await step('Confirm affiliation with order number and reason', async () => {
      await rowAction('Mechanic Diesel', 'Confirm affiliation')
      await page.locator('#row-action-prompt').fill(`DGT-6/1/2016-TC/UI${RUN}`)
      await page.locator('#row-action-reason').fill('Affiliation order verified on NCVT MIS')
      await page.getByRole('button', { name: 'Continue' }).click()
      await page.locator('tr', { hasText: 'AFFILIATED' }).first().waitFor()
      await rowAction('Mechanic Diesel', 'Affiliation history')
      await page.getByText('Affiliation order verified on NCVT MIS').first().waitFor()
      await expectIst(page.locator('tr', { hasText: 'Affiliation order verified on NCVT MIS' }).first(), 'affiliation history')
      await shot('03-trade-unit-affiliation-history')
      await page.keyboard.press('Escape')
    })
    await step('Register ITSU on shift 1', async () => {
      await open('itsu', 'register')
      await openCreate(await page.locator('.command-actions button').last().textContent().then(t => t.trim()))
      await choose('register', 'trade_unit_id', 'Mechanic Diesel · Unit 1')
      await choose('register', 'shift_id', /^Shift 1 /)
      await choose('register', 'is_dst_affiliated', 'No')
      await saveRecord()
      await page.locator('tr', { hasText: 'Mechanic Diesel' }).first().waitFor()
    })
    await step('Create and activate batch on the 2025 REGULAR intake', async () => {
      await open('batches', 'batches')
      await openCreate('Create batch')
      const fields = await dialog().locator('[id^="batches-"]').evaluateAll(els => els.map(e => e.id))
      for (const id of fields) {
        if (id.endsWith('itsu_register_id')) await choose('batches', 'itsu_register_id', /Mechanic Diesel/)
        if (id.endsWith('academic_intake_id')) await choose('batches', 'academic_intake_id', /2025.*(One & Two Year Trades|Regular|REGULAR)/)
      }
      await saveRecord()
      await page.locator('tr', { hasText: '1006-U1-S1-2025' }).first().waitFor()
      await rowAction('1006-U1-S1-2025', 'Activate')
      await page.locator('tr', { hasText: '1006-U1-S1-2025' }).filter({ hasText: 'ACTIVE' }).first().waitFor()
      await page.locator('tr', { hasText: '1006-U1-S1-2025' }).filter({ hasText: '2025–2026' }).first().waitFor()
      await shot('04-batch-register')
    })
    await step('Seat availability shows the batch with its unit strength', async () => {
      await open('batches', 'availability')
      await page.waitForTimeout(500)
      const intakeSelect = page.locator('.p-select').first()
      if (await intakeSelect.isVisible()) {
        await intakeSelect.click()
        const option = page.getByRole('option', { name: /2025.*(One & Two Year Trades|Regular|REGULAR)/ }).first()
        if (await option.count()) await option.click(); else await page.keyboard.press('Escape')
      }
      await page.getByText('1006-U1-S1-2025').first().waitFor()
      await shot('05-seat-availability')
    })
    await step('Fee head, fee structure and activation', async () => {
      await open('fees', 'heads')
      await openCreate(await page.locator('.command-actions button').last().textContent().then(t => t.trim()))
      await fill('heads', 'head_code', `TUI${RUN}`)
      await fill('heads', 'head_name', 'Tuition fee')
      await saveRecord()
      await open('fees', 'structures')
      await openCreate(await page.locator('.command-actions button').last().textContent().then(t => t.trim()))
      await choose('structures', 'cts_trade_id', /Mechanic Diesel/)
      await fill('structures', 'structure_code', `EL${RUN}`)
      await fill('structures', 'structure_name', 'Mechanic Diesel 2025')
      await dialog().locator('#structures-version_no').fill('1')
      await typeDate('structures', 'effective_from', '01/08/2026')
      await dialog().getByLabel('Fee head 1').first().click()
      await page.getByRole('option', { name: 'Tuition fee' }).click()
      await dialog().getByLabel('Amount for fee head 1').fill('12000')
      await saveRecord()
      await rowAction(`EL${RUN}`, 'Activate')
      await page.locator('tr', { hasText: `EL${RUN}` }).filter({ hasText: 'ACTIVE' }).first().waitFor()
    })
    const mobile = `8${RUN}01`.slice(0, 10)
    await step('New admission through the admission form', async () => {
      await open('admissions', 'application')
      await openCreate('New admission')
      await choose('application', 'batch_id', /1006-U1-S1-2025/)
      await fill('application', 'state_registration_number', `UISRN${RUN}`)
      const session = dialog().locator('#application-dgt_session_code')
      if ((await session.inputValue()) !== '82025') throw new Error('DGT session code was not filled from the batch')
      await typeDate('application', 'admitted_on', '20/09/2025')
      await choose('application', 'trainee_type', 'TRAINEE')
      const undertaking = dialog().locator('#application-undertaking_received')
      if (await undertaking.count()) await choose('application', 'undertaking_received', /Yes/)
      await fill('application', 'full_name', 'Priya Kumari')
      await fill('application', 'mobile_number', mobile)
      await choose('application', 'gender', 'FEMALE')
      await typeDate('application', 'date_of_birth', '12/03/2009')
      await fill('application', 'father_guardian_name', 'Rajesh Prasad')
      await fill('application', 'mother_name', 'Kiran Devi')
      await fill('application', 'email', `priya${RUN}@example.test`)
      await choose('application', 'category', 'EBC')
      await choose('application', 'highest_qualification', '10TH')
      await choose('application', 'has_disability', 'No')
      await choose('application', 'economically_weaker_section', 'No')
      await fill('application', 'address_line', 'Ward 7, Hajipur')
      await fill('application', 'address_district', 'Vaishali')
      await fill('application', 'address_state', 'Bihar')
      await fill('application', 'address_pin_code', '844101')
      await fill('application', 'tenth_board', 'BSEB')
      await fill('application', 'tenth_roll_number', `UIR${RUN}`)
      await dialog().locator('#application-tenth_passing_year').fill('2025')
      await choose('application', 'tenth_subject_basis', 'Science and Mathematics')
      await saveRecord()
      await page.locator('tr', { hasText: 'Priya Kumari' }).first().waitFor()
      await shot('06-admission-created')
    })
    await step('Approve admission (creates enrollment and fee account)', async () => {
      await open('admissions', 'verification')
      await openCreate('Review admission')
      await choose('verification', 'admission_id', /Priya Kumari/)
      await choose('verification', 'admission_status', 'APPROVED')
      await saveRecord()
      await open('admissions', 'enrollment')
      await page.locator('tr', { hasText: 'Priya Kumari' }).filter({ hasText: 'ACTIVE' }).first().waitFor()
      await shot('07-enrollments')
      await open('admissions', 'enrollmentStatus')
      const row = page.locator('tr', { hasText: 'Priya Kumari' }).first()
      await row.waitFor()
      await expectIst(row, 'enrollment status (enrolled at)')
    })
    await step('Fee account shows the posted charge', async () => {
      await open('fees', 'accounts')
      await page.locator('tr', { hasText: 'Priya Kumari' }).filter({ hasText: '₹12,000.00' }).first().waitFor()
    })
    await step('Open cash drawer and post a partial payment with receipt', async () => {
      await open('fees', 'cash')
      await openCreate(await page.locator('.command-actions button').last().textContent().then(t => t.trim()))
      await choose('cash', 'action', 'OPEN')
      await dialog().locator('#cash-opening_balance').fill('0')
      await saveRecord()
      await open('fees', 'payments')
      await openCreate(await page.locator('.command-actions button').last().textContent().then(t => t.trim()))
      await choose('payments', 'student_fee_account_id', /Priya Kumari/)
      await fill('payments', 'payment_number', `UIPAY${RUN}`)
      await fill('payments', 'receipt_number', `UIRCPT${RUN}`)
      await dialog().locator('#payments-amount').fill('5000')
      await choose('payments', 'payment_method', 'CASH')
      await choose('payments', 'charge_id', /Tuition/)
      await dialog().locator('#payments-allocated_amount').fill('5000')
      const due = dialog().locator('#payments-next_due_date')
      if (await due.count()) await typeDate('payments', 'next_due_date', '15/01/2027')
      await saveRecord()
      await open('fees', 'receipts')
      await page.locator('tr', { hasText: `UIRCPT${RUN}` }).first().waitFor()
      await shot('08-payment-receipt')
    })
    await step('Record SIDH verification and PRN', async () => {
      for (const [status, ref] of [['MIGRATED', `UIMIG${RUN}`], ['SIDH_VERIFIED', `UIVER${RUN}`]]) {
        await open('admissions', 'portal')
        await openCreate('Update portal status')
        await choose('portal', 'admission_id', /Priya Kumari/)
        await choose('portal', 'portal_status', status)
        await fill('portal', 'portal_reference', ref)
        if (status === 'SIDH_VERIFIED') await fill('portal', 'prn', `UIPRN${RUN}`)
        await saveRecord()
      }
      await page.locator('tr', { hasText: `UIPRN${RUN}` }).first().waitFor()
    })
    for (const year of [1]) {
      await step(`Exam Course Year ${year} main attempt PASS`, async () => {
        await open('examinations', null)
        await page.getByRole('button', { name: 'Record attempt' }).click()
        await dialog().waitFor()
        await dialog().locator('#exam-enrollment').click()
        await page.locator('.p-select-overlay:visible').getByRole('option', { name: /Priya Kumari/ }).click()
        if (year === 2) { await dialog().locator('#course-year').click(); await page.locator('.p-select-overlay:visible').getByRole('option', { name: 'Year 2' }).click() }
        await dialog().locator('#exam-date').fill('2026-07-08')
        await dialog().locator('#exam-attendance').fill('88')
        const marks = [[100, 75], [100, 80], [100, 60], [50, 30]]
        for (let i = 0; i < 4; i += 1) {
          await dialog().locator(`#max-${i}`).fill(String(marks[i][0]))
          await dialog().locator(`#marks-${i}`).fill(String(marks[i][1]))
          await dialog().locator(`#result-${i}`).click()
          await page.locator('.p-select-overlay:visible').getByRole('option', { name: 'PASS', exact: true }).last().click()
        }
        await dialog().locator('#result-date').fill('2026-08-10')
        await dialog().getByRole('button', { name: 'Save attempt' }).click()
        await dialog().waitFor({ state: 'hidden', timeout: 15000 }).catch(async () => { throw new Error(await dialog().locator('.error-notice').first().textContent().catch(() => 'not saved')) })
        await page.getByText('Exam attempt recorded').waitFor()
      })
    }
    await shot('09-exam-attempts')
    await step('Complete enrollment (fee note shown)', async () => {
      await open('admissions', 'enrollmentStatus')
      await openCreate('Update enrollment status')
      await choose('enrollmentStatus', 'enrollment_id', /Priya Kumari/)
      await choose('enrollmentStatus', 'status', 'COMPLETED')
      await dialog().locator('#enrollmentStatus-reason').fill('Passed AITT 2026')
      await saveRecord()
      const text = await noticeText()
      if (!/Enrollment COMPLETED/.test(text)) throw new Error(`Unexpected notice: ${text}`)
      await shot('10-enrollment-completed')
    })
    await step('Issue NTC certificate', async () => {
      await page.goto(`${BASE}/app/examinations?tab=certificates`)
      await page.waitForLoadState('networkidle')
      await page.locator('tr', { hasText: 'Priya Kumari' }).getByRole('button', { name: 'Record issue details' }).click()
      await dialog().locator('#certificate-number').fill(`UINTC${RUN}`)
      await dialog().locator('#issued-on').fill('2026-08-20')
      await dialog().getByRole('button', { name: 'Record issue details' }).click()
      await page.getByText('Official certificate issue details recorded.').waitFor()
      await page.locator('tr', { hasText: 'Priya Kumari' }).filter({ hasText: 'ISSUED' }).first().waitFor()
      await shot('11-certificate-issued')
    })
  } catch {
    // The failing step is already recorded with a screenshot.
  } finally {
    await browser.close()
  }
}

main().finally(() => {
  if (consoleErrors.length) record('No browser console errors', false, consoleErrors.join(' | '))
  else record('No browser console errors', true)
  record('No API 5xx responses', serverErrors.length === 0, serverErrors.join(', '))
  const failed = results.filter(r => !r.ok)
  console.log(`\n${results.length - failed.length}/${results.length} UI checks passed. Screenshots: ${SHOTS}`)
  process.exitCode = failed.length ? 1 : 0
})
