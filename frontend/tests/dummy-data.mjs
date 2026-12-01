// Loads a DUMMY institute with realistic, official-format test data for CTS sessions 2025 and 2026
// through the real API, so every regulatory validation applies (nothing is written to the database directly).
// The trade, shift and intake masters come from the verified seed (backend/README.md); everything created here
// - names, SRNs, PRNs, receipts, fee amounts - is invented test data and is labelled DUMMY. It is not official data.
//
//   API_BASE=http://127.0.0.1:8080 node frontend/tests/dummy-data.mjs
//
// Only for a development/test database. Prints the Principal login it created and a summary of what it checked.
import { execFileSync } from 'node:child_process'
import { existsSync, writeFileSync } from 'node:fs'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..')
const API = process.env.API_BASE || 'http://127.0.0.1:8000'
const ORIGIN = process.env.APP_ORIGIN || 'http://127.0.0.1:5173'
const PHP = process.env.PHP || (existsSync('C:/xampp/php/php.exe') ? 'C:/xampp/php/php.exe' : 'php')
const RUN = Date.now().toString().slice(-6)
const PASSWORD = `Dummy-pass-${RUN}-ok`
const checks = []
const counts = {}
const bump = key => { counts[key] = (counts[key] || 0) + 1 }

class Client {
  constructor() { this.cookie = ''; this.csrf = null }
  async call(method, path, body) {
    const headers = { Accept: 'application/json', Origin: ORIGIN }
    if (this.cookie) headers.Cookie = this.cookie
    if (body !== undefined) headers['Content-Type'] = 'application/json'
    if (method === 'POST' && this.cookie) {
      if (!this.csrf) this.csrf = (await this.call('GET', '/api/auth/csrf')).body.csrf_token
      headers['X-CSRF-Token'] = this.csrf
    }
    const response = await fetch(API + path, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) })
    for (const item of response.headers.getSetCookie?.() || []) {
      const pair = item.split(';')[0]
      if (/^(__Host-)?iti_session=/.test(pair)) { this.cookie = pair.endsWith('=') ? '' : pair; this.csrf = null }
    }
    const text = await response.text()
    let parsed = null
    try { parsed = text ? JSON.parse(text) : null } catch { parsed = { raw: text } }
    return { status: response.status, body: parsed }
  }
  get(path) { return this.call('GET', path) }
  post(path, body = {}) { return this.call('POST', path, body) }
}
const p = new Client()
async function ok(label, promise) {
  const res = await promise
  if (res.status >= 300) throw new Error(`${label}: HTTP ${res.status} ${JSON.stringify(res.body?.error || res.body)}`)
  return res.body
}
async function refused(label, promise, code) {
  const res = await promise
  const pass = res.body?.error?.code === code
  checks.push({ label, pass, got: res.body?.error?.code || res.status })
  console.log(`${pass ? 'PASS' : 'FAIL'}  ${label}${pass ? '' : ` -- got ${res.status} ${JSON.stringify(res.body?.error)}`}`)
}

// ---- Dummy people (common Bihar names; any match with a real person is coincidental) ----
const male = ['Aman', 'Rohit', 'Sunil', 'Vikash', 'Ankit', 'Rahul', 'Saurabh', 'Manish', 'Deepak', 'Nitish', 'Abhishek', 'Pankaj', 'Rajan', 'Sonu', 'Gaurav', 'Ravi', 'Prince', 'Shivam', 'Ajay', 'Sachin']
const female = ['Priya', 'Puja', 'Khushboo', 'Neha', 'Anjali', 'Rani', 'Sneha', 'Kajal', 'Nisha', 'Shweta', 'Ritika', 'Komal']
const surnames = ['Kumar', 'Yadav', 'Paswan', 'Singh', 'Mahto', 'Prasad', 'Ram', 'Sah', 'Mandal', 'Choudhary', 'Gupta', 'Thakur', 'Rajak', 'Manjhi', "D'Souza"]
const fathers = ['Ramesh', 'Suresh', 'Mahesh', 'Dinesh', 'Umesh', 'Shambhu', 'Rajendra', 'Bhola', 'Shiv Shankar', 'Arvind']
const mothers = ['Sunita Devi', 'Rinku Devi', 'Kanti Devi', 'Meena Devi', 'Savitri Devi', 'Usha Devi', 'Geeta Devi', 'Anita Devi']
const places = [['Ward 3, Danapur Cantt', 'Patna', '801503'], ['Mohalla Gola Road', 'Patna', '801503'], ['Village Bihta, PO Bihta', 'Patna', '801103'],
  ['Station Road, Hajipur', 'Vaishali', '844101'], ['Village Maner, PO Maner', 'Patna', '801108'], ['Ward 12, Arrah', 'Bhojpur', '802301']]
const categories = ['GENERAL', 'EBC', 'EBC', 'BC', 'BC', 'SC', 'ST', 'GENERAL']
// Verhoeff check digit, so the optional Aadhaar numbers pass the UIDAI format check.
const vd = [[0,1,2,3,4,5,6,7,8,9],[1,2,3,4,0,6,7,8,9,5],[2,3,4,0,1,7,8,9,5,6],[3,4,0,1,2,8,9,5,6,7],[4,0,1,2,3,9,5,6,7,8],[5,9,8,7,6,0,4,3,2,1],[6,5,9,8,7,1,0,4,3,2],[7,6,5,9,8,2,1,0,4,3],[8,7,6,5,9,3,2,1,0,4],[9,8,7,6,5,4,3,2,1,0]]
const vp = [[0,1,2,3,4,5,6,7,8,9],[1,5,7,6,2,8,3,0,9,4],[5,8,0,3,7,9,6,1,4,2],[8,9,1,6,0,4,3,5,2,7],[9,4,5,3,1,2,6,8,7,0],[4,2,8,6,5,7,3,9,0,1],[2,7,9,3,8,0,6,4,1,5],[7,0,4,6,9,1,3,2,5,8]]
const vinv = [0,4,3,2,1,5,6,7,8,9]
function aadhaar(seed) {
  const body = `${2 + (seed % 8)}${String(seed * 7919 + 1234567).padStart(10, '0').slice(-10)}`
  let c = 0
  ;[...`${body}0`].reverse().forEach((d, i) => { c = vd[c][vp[i % 8][Number(d)]] })
  return body + vinv[c]
}
let seq = 0
function person(session, { qualification = '10TH', subjects = 'SCIENCE_MATHEMATICS', female: isFemale } = {}) {
  seq += 1
  const n = seq
  const f = isFemale ?? n % 4 === 0
  const first = f ? female[n % female.length] : male[n % male.length]
  const year = session === 2025 ? 2007 + (n % 4) : 2008 + (n % 4)
  const place = places[n % places.length]
  const category = categories[n % categories.length]
  const tenth = qualification !== '8TH'
  return {
    full_name: `${first} ${surnames[(n * 3) % surnames.length]}`,
    mobile_number: `${[6, 7, 8, 9][n % 4]}${RUN.slice(-3)}${String(n).padStart(6, '0')}`,
    uid_number: n % 3 === 0 ? null : aadhaar(Number(RUN) + n),
    gender: f ? 'FEMALE' : 'MALE', date_of_birth: `${year}-${String(1 + (n % 12)).padStart(2, '0')}-${String(1 + (n % 27)).padStart(2, '0')}`,
    father_guardian_name: `${fathers[n % fathers.length]} ${surnames[(n * 3) % surnames.length].replace("D'Souza", 'Kumar')}`,
    mother_name: mothers[n % mothers.length], email: `dummy.trainee.${RUN}.${n}@example.test`,
    category, highest_qualification: qualification,
    has_disability: n % 23 === 0, pwd_category: n % 23 === 0 ? 'MOTOR_DISABILITY' : null,
    economically_weaker_section: category === 'GENERAL' && n % 2 === 0,
    address_line: place[0], address_district: place[1], address_state: 'Bihar', address_pin_code: place[2],
    tenth_board: tenth ? 'BSEB Patna' : null, tenth_roll_number: tenth ? `DMY${RUN}${String(n).padStart(4, '0')}` : null,
    tenth_passing_year: tenth ? Math.min(session, year + 16) : null, tenth_marks_percentage: tenth ? 45 + (n * 7) % 50 : null,
    tenth_subject_basis: tenth ? (n % 11 === 0 && subjects === 'SCIENCE_MATHEMATICS' ? 'SAME_SECTOR_VOCATIONAL' : subjects) : null,
  }
}
const dayIn = (from, to, n) => { const a = Date.parse(from), b = Date.parse(to); return new Date(a + ((n * 86400000 * 3) % (b - a + 86400000))).toISOString().slice(0, 10) }
const marks = (fail = false) => [
  ['Trade Practical', 250, fail ? 120 : 190], ['Formative Assessment', 200, 150], ['Trade Theory', 100, 61],
  ['Employability Skills', 50, 31], ['Workshop Calculation and Science', 50, 28], ['Engineering Drawing', 50, 30],
].map(([subject_name, maximum_marks, marks_obtained]) => ({ subject_name, maximum_marks, marks_obtained,
  result_status: marks_obtained / maximum_marks >= (['Trade Practical', 'Formative Assessment'].includes(subject_name) ? 0.6 : 0.33) ? 'PASS' : 'FAIL' }))

async function main() {
  console.log(`Dummy data run ${RUN} against ${API}`)
  const out = execFileSync(PHP, ['backend/bin/invite-principal.php', `dummy.principal.${RUN}@example.test`, `dummy${RUN}`], { cwd: ROOT, encoding: 'utf8' })
  await ok('activate', p.post('/api/auth/activate', { token: out.trim().split(/\r?\n/).pop().trim(), password: PASSWORD }))
  await ok('login', p.post('/api/auth/login', { identifier: `dummy${RUN}`, password: PASSWORD }))
  const inst = (await ok('institute', p.post('/api/institutes/initial', {
    official_name: `DUMMY Govt ITI Danapur (test data ${RUN})`, mis_code: `DMY${RUN}`, address_line: 'DUMMY address, NH 30', village_city: 'Danapur',
    district: 'Patna', pin_code: '801503', contact_number: '0612000000', email: `dummy.iti.${RUN}@example.test`,
  }))).institute
  const I = `/api/institutes/${inst.id}`
  await p.get(`/api/me?institute_id=${inst.id}`)
  const trades = (await ok('trades', p.get(`/api/master/cts-trades?institute_id=${inst.id}`))).data
  const shifts = (await ok('shifts', p.get(`/api/master/shifts?institute_id=${inst.id}`))).data
  const intakes = (await ok('intakes', p.get(`${I}/academic-intakes`))).data
  const trade = code => trades.find(t => t.dgt_trade_code === code)
  const shift = n => shifts.find(s => Number(s.shift_number) === n)
  const intake = (session, pattern) => intakes.find(i => Number(i.dgt_session) === session && i.training_pattern === pattern)

  // Trade units and ITSU (DUMMY affiliation order numbers)
  const units = {}
  for (const [key, code, unit] of [['el1', 'DGT/1001', 1], ['el2', 'DGT/1001', 2], ['fit1', 'DGT/1002', 1], ['md1', 'DGT/1006', 1], ['deo1', 'DGT/2015', 1]]) {
    units[key] = (await ok(`unit ${key}`, p.post(`${I}/trade-units`, { cts_trade_id: trade(code).id, unit_number: unit }))).id
    await ok(`affiliate ${key}`, p.post(`${I}/trade-units/${units[key]}/affiliation`, { affiliation_status: 'AFFILIATED', affiliation_order_number: `DUMMY/AFF/${RUN}/${key}`, reason: 'DUMMY test affiliation' }))
    bump('trade units')
  }
  const itsu = {}
  for (const [key, unit, s] of [['el1s1', 'el1', 1], ['el1s2', 'el1', 2], ['el2s1', 'el2', 1], ['fit1s2', 'fit1', 2], ['md1s1', 'md1', 1], ['deo1s1', 'deo1', 1], ['deo1s6', 'deo1', 6]]) {
    itsu[key] = (await ok(`itsu ${key}`, p.post(`${I}/itsu`, { trade_unit_id: units[unit], shift_id: shift(s).id, is_dst_affiliated: false }))).id
    bump('ITSU')
  }
  // Batches across sessions 2025 and 2026 (Regular, 6-month Batch I and Batch II)
  const batches = {}
  for (const [key, it, session, pattern] of [['md25', 'md1s1', 2025, 'REGULAR'], ['el25', 'el1s1', 2025, 'REGULAR'], ['el26', 'el1s2', 2026, 'REGULAR'],
    ['el26u2', 'el2s1', 2026, 'REGULAR'], ['fit26', 'fit1s2', 2026, 'REGULAR'], ['deo26b1', 'deo1s1', 2026, 'BATCH_I'], ['deo26b2', 'deo1s6', 2026, 'BATCH_II']]) {
    const b = await ok(`batch ${key}`, p.post(`${I}/batches`, { itsu_register_id: itsu[it], academic_intake_id: intake(session, pattern).id }))
    await ok(`activate ${key}`, p.post(`${I}/batches/${b.id}/status`, { status: 'ACTIVE' }))
    batches[key] = { id: b.id, session, code: b.batch_code }
    bump('batches')
  }
  // A two-year 2025 batch still occupies its unit and shift during 2026 (DGT NIMS FAQ v4, 01.04.2026, Q25: only ITSUs
  // "not consumed previous session (in case of two-year trades)" appear in the 2026 seat matrix; Q26: no admission beyond it).
  await refused('2026 Electrician batch on the unit/shift still used by the 2025 two-year batch', p.post(`${I}/batches`, { itsu_register_id: itsu.el1s1, academic_intake_id: intake(2026, 'REGULAR').id }), 'ITSU_OCCUPIED')

  // Fees (DUMMY amounts, not an official fee schedule)
  const tuition = (await ok('head', p.post(`${I}/fee-heads`, { head_code: `DTUI${RUN}`, head_name: 'Tuition fee (DUMMY)' }))).id
  const exam = (await ok('head', p.post(`${I}/fee-heads`, { head_code: `DEXM${RUN}`, head_name: 'Examination fee (DUMMY)' }))).id
  for (const [code, amount] of [['DGT/1001', 9600], ['DGT/1002', 9600], ['DGT/1006', 4800], ['DGT/2015', 2400]]) {
    const s = (await ok('structure', p.post(`${I}/fee-structures`, { cts_trade_id: trade(code).id, structure_code: `D${code.slice(4)}${RUN}`, structure_name: `${trade(code).trade_name} DUMMY fee`, version_no: 1,
      effective_from: '2025-08-01', items: [{ fee_head_id: tuition, amount: `${amount}.00` }, { fee_head_id: exam, amount: '500.00' }] }))).id
    await ok('activate structure', p.post(`${I}/fee-structures/${s}/activate`, {}))
    bump('fee structures')
  }

  // Admissions
  const windows = { 2025: ['2025-08-20', '2025-10-15'], 2026: ['2026-08-05', '2026-10-14'] }
  const admit = async (key, studentOptions = {}, overrides = {}) => {
    const b = batches[key]
    const student = person(b.session, studentOptions)
    const res = await p.post(`${I}/admissions`, {
      batch_id: b.id, state_registration_number: `DMYSRN${RUN}${String(seq).padStart(4, '0')}`, dgt_session_code: `8${b.session}`,
      admitted_on: dayIn(...windows[b.session], seq), trainee_type: seq % 9 === 0 ? 'PRIVATE' : 'TRAINEE', is_dual_mode: false,
      active_admission_undertaking_received: true, ...overrides, student,
    })
    if (res.status >= 300) throw new Error(`admission ${key}: ${JSON.stringify(res.body?.error)}`)
    bump('admissions')
    return { id: res.body.id, name: student.full_name }
  }
  const approve = async a => { await ok('approve', p.post(`${I}/admissions/${a.id}/decision`, { decision: 'APPROVED', decision_note: 'DUMMY documents checked' })); bump('approved') }
  const prn = async (a, tag) => {
    await ok('migrated', p.post(`${I}/admissions/${a.id}/portal-status`, { portal_status: 'MIGRATED', portal_reference: `DMY-SIDH-UP-${tag}${RUN}` }))
    await ok('verified', p.post(`${I}/admissions/${a.id}/portal-status`, { portal_status: 'SIDH_VERIFIED', portal_reference: `DMY-SIDH-VER-${tag}${RUN}`, prn: `DMYPRN${tag}${RUN}` }))
    bump('PRN recorded')
  }
  const enrollmentOf = async a => (await p.get(`${I}/enrollments`)).body.data.find(e => Number(e.admission_id) === a.id)
  const account = async e => (await ok('account', p.get(`${I}/enrollments/${e.id}/fee-account`)))
  let payNo = 0
  const pay = async (e, amountRupees, method = 'UPI', due = '2027-01-15') => {
    const acc = await account(e)
    const history = (await ok('history', p.get(`${I}/fee-accounts/${acc.account.id}`))).data
    let left = Math.round(amountRupees * 100)
    const allocations = []
    for (const c of history.charges) {
      const open = Math.round((Number(c.amount) - Number(c.paid_amount || 0) - Number(c.waived_amount || 0) + Number(c.adjusted_amount || 0)) * 100)
      const part = Math.min(open, left)
      if (part > 0) { allocations.push({ charge_id: c.id, amount: (part / 100).toFixed(2) }); left -= part }
    }
    payNo += 1
    const total = allocations.reduce((s, a) => s + Number(a.amount), 0)
    const res = await ok('payment', p.post(`${I}/fee-accounts/${acc.account.id}/payments`, {
      payment_number: `DMYPAY${RUN}${payNo}`, idempotency_key: `dmy-${RUN}-${payNo}`, amount: total.toFixed(2), payment_method: method,
      reference_number: method === 'CASH' ? null : `DMYUTR${RUN}${payNo}`, receipt_number: `DMYRCPT${RUN}${payNo}`,
      next_due_date: Number(acc.account.balance) - total > 0 ? due : null, due_reason: 'DUMMY next installment', allocations,
    }))
    bump('payments')
    return res
  }

  // Session 2025, Mechanic Diesel (1 year, 24 seats): full lifecycle to certificate.
  const md = []
  for (let i = 0; i < 24; i++) md.push(await admit('md25'))
  await refused('Mechanic Diesel 2025: 25th admission once 24 seats are approved', (async () => { for (const a of md) await approve(a); return p.post(`${I}/admissions`, { batch_id: batches.md25.id, state_registration_number: `DMYSRNX${RUN}`, dgt_session_code: '82025', admitted_on: '2025-09-10', trainee_type: 'TRAINEE', is_dual_mode: false, active_admission_undertaking_received: true, student: person(2025) }) })(), 'SEAT_CAPACITY_REACHED')
  const drawer = (await ok('drawer', p.post(`${I}/cash-drawers/open`, { opening_balance: '0.00' }))).id
  let cash = 0
  for (const [i, a] of md.entries()) {
    a.e = await enrollmentOf(a)
    if (i === 23) continue // withdrawn below before PRN
    await prn(a, `M${i}`)
    const full = i % 5 !== 4
    await pay(a.e, full ? 5300 : 3000, i % 2 ? 'UPI' : 'CASH', '2026-03-31'); if (i % 2 === 0) cash += full ? 5300 : 3000
  }
  await ok('close drawer', p.post(`${I}/cash-drawers/close`, { drawer_id: drawer, actual_closing_balance: cash.toFixed(2), closing_note: 'DUMMY counted' }))
  // Withdrawal: fee account stays open; the balance is settled by an approved waiver.
  const w = md[23]
  await ok('withdraw', p.post(`${I}/enrollments/${w.e.id}/status`, { status: 'WITHDRAWN', ended_reason: 'DUMMY: trainee left for employment' }))
  bump('withdrawn')
  const wAcc = await account(w.e)
  const waiver = (await ok('waiver', p.post(`${I}/fee-waivers`, { fee_account_id: wAcc.account.id, waiver_number: `DMYWV${RUN}`, amount: wAcc.account.balance, reason: 'DUMMY: settle dues of withdrawn trainee' }))).id
  await ok('approve waiver', p.post(`${I}/fee-waivers/${waiver}/decision`, { decision: 'APPROVED', allocations: wAcc.charges.map(c => ({ charge_id: c.id, amount: Number(c.amount).toFixed(2) })) }))
  checks.push({ label: 'Withdrawn trainee dues settled by waiver', pass: Number((await account(w.e)).account.balance) === 0 })
  bump('waivers')
  // AITT 2026 (2025-session practicals 06.07.2026, result 10.08.2026 - DGT CTS Mains 2026 schedule Rev 2.0): 20 pass, 3 fail.
  const aitt = { course_year: 1, exam_date: '2026-07-06', result_declared_on: '2026-08-10' }
  for (const [i, a] of md.slice(0, 23).entries()) {
    const fail = i >= 20
    await ok('exam', p.post(`${I}/enrollments/${a.e.id}/exams`, { ...aitt, result_status: fail ? 'FAIL' : 'PASS', attendance_percentage: 82 + (i % 15), subjects: marks(fail) }))
    bump(fail ? 'AITT fail' : 'AITT pass')
  }
  await refused('Completion while the AITT result is FAIL', p.post(`${I}/enrollments/${md[20].e.id}/status`, { status: 'COMPLETED', ended_reason: 'DUMMY' }), 'COURSE_RESULTS_INCOMPLETE')
  for (const [i, a] of md.slice(0, 20).entries()) {
    const acc = await account(a.e)
    if (Number(acc.account.balance) > 0) await pay(a.e, Number(acc.account.balance), 'UPI')
    await ok('complete', p.post(`${I}/enrollments/${a.e.id}/status`, { status: 'COMPLETED', ended_reason: 'DUMMY: passed AITT 2026' }))
    bump('completed')
    if (i < 18) { await ok('certificate', p.post(`${I}/enrollments/${a.e.id}/certificate/issue`, { certificate_number: `DMYNTC${RUN}${i}`, issued_on: '2026-08-20' })); bump('certificates issued') }
  }

  // Session 2025, Electrician (2 years, 20 seats): Course Year 1 AITT 2026, now in Year 2.
  const el25 = []
  for (let i = 0; i < 20; i++) { const a = await admit('el25'); await approve(a); a.e = await enrollmentOf(a); await prn(a, `E${i}`); el25.push(a) }
  for (const [i, a] of el25.entries()) {
    await pay(a.e, i % 3 ? 10100 : 6000)
    await ok('exam', p.post(`${I}/enrollments/${a.e.id}/exams`, { ...aitt, result_status: i === 19 ? 'FAIL' : 'PASS', attendance_percentage: 85, subjects: marks(i === 19) }))
  }
  await refused('Electrician 2025: Course Year 2 AITT before training ends (29.05.2027)', p.post(`${I}/enrollments/${el25[0].e.id}/exams`, { course_year: 2, exam_date: '2026-11-20', result_declared_on: '2026-11-28', result_status: 'PASS', attendance_percentage: 90, subjects: marks() }), 'EXAM_BEFORE_TRAINING_END')

  // Session 2026 Regular: Electrician unit 1 filled to 20 (21st refused), unit 2 and Fitter partly filled with mixed review states.
  const el26 = []
  for (let i = 0; i < 20; i++) { const a = await admit('el26'); if (i < 19) await approve(a); el26.push(a) }
  const extra = await admit('el26') // a 21st application while one seat is still free
  await approve(el26[19])
  await refused('Electrician 2026 unit 1: new application once all 20 seats are approved', p.post(`${I}/admissions`, { batch_id: batches.el26.id, state_registration_number: `DMYSRNO${RUN}`, dgt_session_code: '82026', admitted_on: '2026-09-03', trainee_type: 'TRAINEE', is_dual_mode: false, active_admission_undertaking_received: true, student: person(2026) }), 'SEAT_CAPACITY_REACHED')
  await refused('Electrician 2026 unit 1: approving a 21st admission (unit strength 20)', p.post(`${I}/admissions/${extra.id}/decision`, { decision: 'APPROVED' }), 'SEAT_CAPACITY_REACHED')
  await refused('Electrician 2026: admission after the 15.10.2026 closing date', p.post(`${I}/admissions`, { batch_id: batches.el26u2.id, state_registration_number: `DMYSRNL${RUN}`, dgt_session_code: '82026', admitted_on: '2026-10-20', trainee_type: 'TRAINEE', is_dual_mode: false, active_admission_undertaking_received: true, student: person(2026) }), 'INVALID_ADMISSION_DATE')
  await refused('Fitter 2026: 10th pass without Science and Mathematics', p.post(`${I}/admissions`, { batch_id: batches.fit26.id, state_registration_number: `DMYSRNF${RUN}`, dgt_session_code: '82026', admitted_on: '2026-09-01', trainee_type: 'TRAINEE', is_dual_mode: false, active_admission_undertaking_received: true, student: person(2026, { subjects: 'NEITHER' }) }), 'TRADE_SUBJECTS_NOT_MET')
  for (const [i, a] of el26.entries()) {
    a.e = await enrollmentOf(a)
    if (i < 15) await prn(a, `N${i}`)
    if (i % 4 !== 3) await pay(a.e, i % 2 ? 5050 : 2500)
  }
  // Cancelled after paying in full: a DUMMY credit adjustment creates refundable credit, then the refund is paid.
  const c = el26[19]
  await pay(c.e, 10100 - (19 % 4 !== 3 ? 5050 : 0))
  await ok('cancel', p.post(`${I}/enrollments/${c.e.id}/status`, { status: 'CANCELLED', ended_reason: 'DUMMY: admission cancelled on request' }))
  bump('cancelled')
  const cAcc = await account(c.e)
  const adj = (await ok('credit', p.post(`${I}/fee-adjustments`, { fee_account_id: cAcc.account.id, charge_id: cAcc.charges[0].id, adjustment_number: `DMYADJ${RUN}`, adjustment_type: 'CREDIT', amount: '9600.00', reason: 'DUMMY: tuition credited after cancellation' }))).id
  await ok('approve credit', p.post(`${I}/fee-adjustments/${adj}/decision`, { decision: 'APPROVED' }))
  const refund = (await ok('refund', p.post(`${I}/fee-refunds`, { fee_account_id: cAcc.account.id, refund_number: `DMYRF${RUN}`, amount: '9600.00', refund_method: 'BANK_TRANSFER', reference_number: `DMYNEFT${RUN}`, reason: 'DUMMY: refund after cancellation' }))).id
  await ok('approve refund', p.post(`${I}/fee-refunds/${refund}/approve`, { decision: 'APPROVED' }))
  await ok('pay refund', p.post(`${I}/fee-refunds/${refund}/pay`, { reference_number: `DMYNEFT${RUN}` }))
  checks.push({ label: 'Cancelled trainee refunded to a zero balance', pass: Number((await account(c.e)).account.balance) === 0 })
  bump('refunds paid')
  for (let i = 0; i < 12; i++) { const a = await admit('el26u2'); if (i < 9) await approve(a); else if (i === 9) await ok('correction', p.post(`${I}/admissions/${a.id}/decision`, { decision: 'CORRECTION_REQUIRED', decision_note: 'DUMMY: 10th roll number unclear' })); else if (i === 10) await ok('reject', p.post(`${I}/admissions/${a.id}/decision`, { decision: 'REJECTED', decision_note: 'DUMMY: not eligible' })) }
  for (let i = 0; i < 16; i++) { const a = await admit('fit26'); if (i < 14) await approve(a) }
  // 6-month DEO Batch I (training 10.08.2026 to 19.12.2026): 10th pass with any subjects; AITT not due yet.
  for (let i = 0; i < 24; i++) { const a = await admit('deo26b1', { subjects: i % 2 ? 'NEITHER' : 'SCIENCE_MATHEMATICS' }); await approve(a) }
  await refused('DEO Batch I: 25th admission (unit strength 24)', p.post(`${I}/admissions`, { batch_id: batches.deo26b1.id, state_registration_number: `DMYSRNB${RUN}`, dgt_session_code: '82026', admitted_on: '2026-09-02', trainee_type: 'TRAINEE', is_dual_mode: false, active_admission_undertaking_received: true, student: person(2026, { subjects: 'NEITHER' }) }), 'SEAT_CAPACITY_REACHED')
  for (let i = 0; i < 3; i++) await admit('deo26b2', { subjects: 'NEITHER' }, { admitted_on: '2026-11-2' + (5 + i) })
  await refused('DEO Batch II: admission dated after today', p.post(`${I}/admissions`, { batch_id: batches.deo26b2.id, state_registration_number: `DMYSRNC${RUN}`, dgt_session_code: '82026', admitted_on: '2027-01-15', trainee_type: 'TRAINEE', is_dual_mode: false, active_admission_undertaking_received: true, student: person(2026, { subjects: 'NEITHER' }) }), 'INVALID_ADMISSION_DATE')

  const summary = { run: RUN, institute: inst.official_name || `DUMMY Govt ITI Danapur (test data ${RUN})`, principal: `dummy${RUN}`, password_file: 'frontend/tests/.dummy-login.json', counts, checks }
  writeFileSync(join(ROOT, 'frontend/tests/.dummy-login.json'), JSON.stringify({ username: `dummy${RUN}`, password: PASSWORD, institute_id: inst.id, batches }, null, 1))
  console.log(JSON.stringify(summary, null, 1))
  if (checks.some(c => !c.pass)) process.exitCode = 1
}
main().catch(error => { console.error(error.message); console.log(JSON.stringify({ counts, checks }, null, 1)); process.exitCode = 1 })
