// End-to-end API test for the institute workflow:
// Institute -> Trade Unit -> ITSU -> Academic Intake -> Batch -> Admission -> Enrollment -> Fees -> Exam -> Certificate
//
// Run against a development database that has the shared masters seeded (CTS trades with entry rules,
// shifts 1,2,3,6,7,8, a 6-month trade, ACTIVE 2025 REGULAR and 2026 intakes - see backend/README.md). Every run creates its own institutes, users and
// trainees with unique values, so it is safe to rerun.
//
//   php -S 127.0.0.1:8000 -t backend/public backend/public/router.php
//   node frontend/tests/e2e-api.mjs
//
// Env: API_BASE (default http://127.0.0.1:8000), APP_ORIGIN (default http://127.0.0.1:5173), PHP (php binary).
import { execFileSync } from 'node:child_process'
import { existsSync } from 'node:fs'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..')
const API = process.env.API_BASE || 'http://127.0.0.1:8000'
const ORIGIN = process.env.APP_ORIGIN || 'http://127.0.0.1:5173'
const PHP = process.env.PHP || (existsSync('C:/xampp/php/php.exe') ? 'C:/xampp/php/php.exe' : 'php')
const RUN = Date.now().toString().slice(-7)
const PASSWORD = `E2e-pass-${RUN}-ok`
const results = []

function php(...args) { return execFileSync(PHP, args, { cwd: ROOT, encoding: 'utf8' }) }

class Client {
  constructor(name) { this.name = name; this.cookie = ''; this.csrf = null }
  async call(method, path, body) {
    const headers = { Accept: 'application/json', Origin: ORIGIN }
    if (this.cookie) headers.Cookie = this.cookie
    if (body !== undefined) headers['Content-Type'] = 'application/json'
    if (method === 'POST' && this.cookie) {
      if (!this.csrf) this.csrf = (await this.call('GET', '/api/auth/csrf')).body.csrf_token
      headers['X-CSRF-Token'] = this.csrf
    }
    const response = await fetch(API + path, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) })
    const set = response.headers.getSetCookie?.() || []
    for (const item of set) {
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

function record(name, ok, detail = '') {
  results.push({ name, ok, detail })
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${detail ? `  -- ${detail}` : ''}`)
}
async function expectOk(name, promise, statuses = [200, 201]) {
  const res = await promise
  const ok = statuses.includes(res.status)
  record(name, ok, ok ? '' : `HTTP ${res.status} ${JSON.stringify(res.body?.error || res.body)}`)
  if (!ok) throw new Error(`Step failed: ${name}`)
  return res.body
}
async function expectError(name, promise, code, status = null) {
  const res = await promise
  const got = res.body?.error?.code
  const ok = got === code && (status === null || res.status === status)
  record(name, ok, ok ? `${res.status} ${code}` : `expected ${code}, got HTTP ${res.status} ${JSON.stringify(res.body?.error || res.body)}`)
  return res
}

async function principal(label) {
  const email = `principal.${label}.${RUN}@example.test`
  const username = `p${label}${RUN}`
  const out = php('backend/bin/invite-principal.php', email, username)
  const token = out.trim().split(/\r?\n/).pop().trim()
  const client = new Client(username)
  await expectOk(`${label}: activate Principal invitation`, client.post('/api/auth/activate', { token, password: PASSWORD }))
  await expectOk(`${label}: Principal login`, client.post('/api/auth/login', { identifier: username, password: PASSWORD }))
  return client
}

let seq = 0
function trainee(batchId, overrides = {}, studentOverrides = {}) {
  seq += 1
  const n = `${RUN}${String(seq).padStart(2, '0')}`.slice(-9)
  return {
    batch_id: batchId, state_registration_number: `SRN${n}`, dgt_session_code: '82026', admitted_on: '2026-08-05',
    trainee_type: 'TRAINEE', is_dual_mode: false, active_admission_undertaking_received: true,
    ...overrides,
    student: {
      full_name: 'Ravi Kumar', mobile_number: `9${n}`, gender: 'MALE', date_of_birth: '2008-05-10',
      father_guardian_name: 'Mohan Kumar', mother_name: 'Sita Devi', email: `trainee${n}@example.test`,
      category: 'GENERAL', highest_qualification: '10TH', has_disability: false, economically_weaker_section: false,
      address_line: 'Ward 4, Station Road', address_district: 'Patna', address_state: 'Bihar', address_pin_code: '800001',
      tenth_board: 'BSEB', tenth_roll_number: `R${n}`, tenth_passing_year: 2025, tenth_marks_percentage: 72.5,
      tenth_science_mathematics: true,
      ...studentOverrides,
    },
  }
}
const subjects = (status = 'PASS') => [
  { subject_name: 'Trade Practical', maximum_marks: 100, marks_obtained: status === 'PASS' ? 78 : 40, result_status: status },
  { subject_name: 'Formative Assessment', maximum_marks: 100, marks_obtained: 80, result_status: 'PASS' },
  { subject_name: 'Trade Theory', maximum_marks: 100, marks_obtained: 55, result_status: 'PASS' },
  { subject_name: 'Employability Skills', maximum_marks: 50, marks_obtained: 30, result_status: 'PASS' },
]

async function main() {
  console.log(`API e2e run ${RUN} against ${API}`)
  await expectOk('Health check', new Client('anon').get('/api/health'))

  // Institute
  const p1 = await principal('a')
  const before = (await expectOk('New Principal session before setup', p1.get('/api/me')))
  record('First-institute setup is offered before any membership', before.first_institute_setup_available === true && before.institutes.length === 0)
  await expectError('MIS code with a special character is refused (Annexure-II row 12)', p1.post('/api/institutes/initial', { official_name: 'Govt Test ITI', mis_code: 'PR-12/3', address_line: 'NH 30', village_city: 'Danapur', district: 'Patna', pin_code: '801503' }), 'VALIDATION_FAILED', 422)
  const inst = (await expectOk('Create first institute', p1.post('/api/institutes/initial', {
    official_name: `Govt Test ITI ${RUN}`, mis_code: `PR${RUN}`, address_line: 'NH 30', village_city: 'Danapur',
    district: 'Patna', pin_code: '801503', contact_number: '0612000000', email: `iti${RUN}@example.test`,
  }))).institute
  const I = `/api/institutes/${inst.id}`
  record('Setup is no longer offered once the institute exists', (await p1.get('/api/me')).body.first_institute_setup_available === false)
  await p1.get(`/api/me?institute_id=${inst.id}`)
  await expectOk('Read institute profile', p1.get(I))
  const updated = await expectOk('Update institute profile', p1.post(I, {
    official_name: `Govt Test ITI ${RUN} Danapur`, address_line: 'NH 30, Block Road', village_city: 'Danapur',
    block_locality: 'Danapur', district: 'Patna', pin_code: '801503', contact_number: '0612000001', email: null,
  }))
  record('Profile update persisted', updated.data?.official_name?.endsWith('Danapur') && updated.data?.mis_code === `PR${RUN}`)
  await expectError('MIS code is read-only', p1.post(I, { ...updated.data, mis_code: 'CHANGED', id: undefined, status: undefined, updated_at: undefined }), 'MIS_CODE_READ_ONLY', 422)

  // Masters
  const trades = (await expectOk('List CTS trades', p1.get(`/api/master/cts-trades?institute_id=${inst.id}`))).data
  const shifts = (await expectOk('List shifts', p1.get(`/api/master/shifts?institute_id=${inst.id}`))).data
  const electrician = trades.find(t => t.trade_name === 'Electrician')
  const shift = number => shifts.find(s => Number(s.shift_number) === number)
  const sessions = (await expectOk('List Academic Sessions', p1.get(`${I}/academic-sessions`))).data
  record('2026 official session code comes from master', sessions.some(s => Number(s.session_year) === 2026 && s.session_code === '82026'))
  await expectError('Academic Sessions require institute membership', p1.get('/api/institutes/999999/academic-sessions'), 'FORBIDDEN', 403)
  await expectError('Session Master is read-only over the API', p1.post(`${I}/academic-sessions`, {session_year: 2099, session_code: 'INVALID'}), 'METHOD_NOT_ALLOWED', 405)
  const intakes = (await expectOk('List Academic Intakes', p1.get(`${I}/academic-intakes`))).data
  const regular = intakes.find(x => Number(x.dgt_session) === 2026 && x.training_pattern === 'REGULAR' && x.status === 'ACTIVE')
  record('Seeded masters present (Electrician, shifts 1 and 6, 2026 REGULAR intake)', Boolean(electrician && shift(1) && shift(6) && regular))
  const sixMonth = trades.find(t => Number(t.duration_months) === 6)
  const batchTwo = intakes.find(x => Number(x.dgt_session) === 2026 && x.training_pattern === 'BATCH_II' && x.status === 'ACTIVE')
  record('Seeded 6-month trade and 2026 BATCH_II intake present', Boolean(sixMonth && batchTwo), sixMonth ? `${sixMonth.trade_name} ${sixMonth.dgt_trade_code}` : 'missing')

  // Trade units + affiliation
  const unit1 = (await expectOk('Create trade unit 1', p1.post(`${I}/trade-units`, { cts_trade_id: electrician.id, unit_number: 1 }))).id
  const unit2 = (await expectOk('Create trade unit 2', p1.post(`${I}/trade-units`, { cts_trade_id: electrician.id, unit_number: 2 }))).id
  const unit3 = (await expectOk('Create trade unit 3 (stays pending)', p1.post(`${I}/trade-units`, { cts_trade_id: electrician.id, unit_number: 3 }))).id
  await expectError('ITSU on a pending-affiliation unit is refused', p1.post(`${I}/itsu`, { trade_unit_id: unit3, shift_id: shift(1).id, is_dst_affiliated: false }), 'TRADE_UNIT_NOT_ELIGIBLE')
  await expectError('Affiliation change needs a reason', p1.post(`${I}/trade-units/${unit1}/affiliation`, { affiliation_status: 'AFFILIATED', affiliation_order_number: 'DGT/AFF/1' }), 'VALIDATION_FAILED', 422)
  for (const id of [unit1, unit2]) {
    await expectOk(`Confirm affiliation of unit #${id}`, p1.post(`${I}/trade-units/${id}/affiliation`, {
      affiliation_status: 'AFFILIATED', affiliation_order_number: `DGT-6/1/2016-TC/${id}`, reason: 'Affiliation order verified on NCVT MIS',
    }))
  }
  const history = (await expectOk('Read affiliation history', p1.get(`${I}/trade-units/${unit1}/affiliation-history`))).data
  record('Affiliation history recorded with reason', history.length === 1 && history[0].new_status === 'AFFILIATED' && history[0].reason.length > 0)

  // ITSU
  const itsu1 = (await expectOk('Create ITSU unit 1 / shift 1', p1.post(`${I}/itsu`, { trade_unit_id: unit1, shift_id: shift(1).id, is_dst_affiliated: false }))).id
  const itsu2 = (await expectOk('Create ITSU unit 2 / shift 1', p1.post(`${I}/itsu`, { trade_unit_id: unit2, shift_id: shift(1).id, is_dst_affiliated: false }))).id
  const itsu6 = (await expectOk('Create ITSU unit 1 / shift 6', p1.post(`${I}/itsu`, { trade_unit_id: unit1, shift_id: shift(6).id, is_dst_affiliated: false }))).id

  // Batch
  await expectError('Regular intake batch on shift 6 is refused', p1.post(`${I}/batches`, { itsu_register_id: itsu6, academic_intake_id: regular.id }), 'INVALID_INTAKE_SHIFT')
  const batch = await expectOk('Create batch on 2026 REGULAR intake', p1.post(`${I}/batches`, { itsu_register_id: itsu1, academic_intake_id: regular.id }))
  record('Batch code generated from DGT trade code', /^1001-U1-S1-2026$/.test(batch.batch_code), batch.batch_code)
  const boundary = php('-r', "require 'backend/src/Core/DateValue.php'; echo DateValue::admissionStatus('2026-10-15', '2026-10-15'), ' ', DateValue::admissionStatus('2026-10-15', '2026-10-16');")
  record('Admission status: Open on the closing date, Closed the day after', boundary === 'Open Closed', boundary)
  const listedBatch = (await expectOk('Read batch register', p1.get(`${I}/batches`))).data.find(row => Number(row.id) === batch.id)
  const todayIst = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date())
  record('Batch register admission status follows the effective closing date in IST', listedBatch?.admission_status === (todayIst <= listedBatch?.admission_end_date ? 'Open' : 'Closed'), `${listedBatch?.admission_end_date} vs ${todayIst}: ${listedBatch?.admission_status}`)
  await expectOk('Activate batch', p1.post(`${I}/batches/${batch.id}/status`, { status: 'ACTIVE' }))
  const years = (await expectOk('Read course years', p1.get(`${I}/course-years`))).data.filter(y => Number(y.batch_id) === batch.id)
  record('Two course years created for a 2-year trade', years.length === 2)
  const fullBatch = await expectOk('Create second batch (capacity test)', p1.post(`${I}/batches`, { itsu_register_id: itsu2, academic_intake_id: regular.id }))
  await expectOk('Activate second batch', p1.post(`${I}/batches/${fullBatch.id}/status`, { status: 'ACTIVE' }))
  // Pending affiliation -> batch: suspend unit 2's affiliation, then a new batch on its ITSU must be refused.
  await expectOk('Suspend unit 2 affiliation', p1.post(`${I}/trade-units/${unit2}/affiliation`, { affiliation_status: 'SUSPENDED', reason: 'Show-cause notice' }))
  const batchIntake2 = intakes.find(x => x.training_pattern === 'BATCH_I')
  await expectError('Batch on a suspended-affiliation unit is refused', p1.post(`${I}/batches`, { itsu_register_id: itsu2, academic_intake_id: batchIntake2.id }), 'ITSU_NOT_ELIGIBLE')

  // Fees setup
  const head = (await expectOk('Create fee head', p1.post(`${I}/fee-heads`, { head_code: `TUI${RUN}`.slice(0, 20), head_name: 'Tuition fee' }))).id
  const structure = (await expectOk('Create fee structure', p1.post(`${I}/fee-structures`, {
    cts_trade_id: electrician.id, structure_code: `EL${RUN}`, structure_name: 'Electrician 2026', version_no: 1,
    effective_from: '2026-08-01', items: [{ fee_head_id: head, amount: '12000.00' }],
  }))).id
  await expectOk('Activate fee structure', p1.post(`${I}/fee-structures/${structure}/activate`, {}))

  const future = (await expectOk('Create future fee draft', p1.post(`${I}/fee-structures`, { cts_trade_id: electrician.id, structure_code: `FUT${RUN}`, structure_name: 'Future fees', version_no: 2, effective_from: '2099-01-01', items: [{fee_head_id: head,amount:'15000.00'}] }))).id
  await expectError('Future fee activation retains current fees', p1.post(`${I}/fee-structures/${future}/activate`, {}), 'FEE_STRUCTURE_NOT_EFFECTIVE', 422)
  record('Current structure remains active', (await p1.get(`${I}/fee-structures`)).body.data.some(f=>Number(f.id)===structure&&f.status==='ACTIVE'))

  // Admission negatives
  await expectError('Admission rejects a code from another session', p1.post(`${I}/admissions`, trainee(batch.id, { dgt_session_code: '82025' })), 'DGT_SESSION_ELIGIBILITY_FAILED', 422)
  await expectError('Admission after the intake closing date', p1.post(`${I}/admissions`, trainee(batch.id, { admitted_on: '2026-10-20' })), 'INVALID_ADMISSION_DATE')
  await expectError('Underage trainee (session cut-off 2012-08-17)', p1.post(`${I}/admissions`, trainee(batch.id, {}, { date_of_birth: '2012-09-01', tenth_passing_year: 2026 })), 'DGT_SESSION_ELIGIBILITY_FAILED')
  await expectError('8th-pass trainee for a 10th-pass trade', p1.post(`${I}/admissions`, trainee(batch.id, {}, { highest_qualification: '8TH', tenth_board: null, tenth_roll_number: null, tenth_passing_year: null, tenth_marks_percentage: null, tenth_science_mathematics: null })), 'TRADE_QUALIFICATION_NOT_MET')
  await expectError('10th without Science and Mathematics', p1.post(`${I}/admissions`, trainee(batch.id, {}, { tenth_science_mathematics: false })), 'TRADE_SUBJECTS_NOT_MET')

  // Admission -> approval -> enrollment + fee account
  const main = trainee(batch.id)
  const admission = (await expectOk('Create admission', p1.post(`${I}/admissions`, main))).id
  await expectError('Duplicate mobile number', p1.post(`${I}/admissions`, trainee(batch.id, {}, { mobile_number: main.student.mobile_number })), 'MOBILE_IN_USE', 409)
  await expectError('Duplicate email', p1.post(`${I}/admissions`, trainee(batch.id, {}, { email: main.student.email })), 'EMAIL_IN_USE', 409)
  await expectOk('Approve admission', p1.post(`${I}/admissions/${admission}/decision`, { decision: 'APPROVED', decision_note: 'Documents verified' }))
  // Lists carry only what the registers show; personal details come from the single-record detail.
  const personal = ['uid_number', 'date_of_birth', 'father_guardian_name', 'mother_name', 'email', 'address_line', 'tenth_roll_number']
  const fullList = (await expectOk('Read admissions list', p1.get(`${I}/admissions`))).data
  record('Admissions list leaves out Aadhaar and other personal details', fullList.length > 0 && personal.every(k => !(k in fullList[0])))
  const detail = (await expectOk('Read one admission in full', p1.get(`${I}/admissions/${admission}`))).data
  record('Admission detail has the personal details for editing', detail.id === admission && 'uid_number' in detail && detail.date_of_birth === main.student.date_of_birth)
  const page = await expectOk('Read one page of admissions', p1.get(`${I}/admissions?limit=1&offset=0&q=`))
  record('A page has at most the limit and the total count', page.data.length === 1 && page.total >= 1 && page.limit === 1)
  const found = await expectOk('Server-side search by SRN', p1.get(`${I}/admissions?limit=25&offset=0&q=${main.state_registration_number}`))
  record('Search covers every record, not only the loaded page', found.total === 1 && found.data[0].id === admission)
  const pagedEnrollments = await expectOk('Read one page of enrollments', p1.get(`${I}/enrollments?limit=5&offset=0&q=`))
  record('Enrollment page reports its total', Array.isArray(pagedEnrollments.data) && Number.isInteger(pagedEnrollments.total))
  const pagedAccounts = await expectOk('Read one page of fee accounts', p1.get(`${I}/fee-accounts?limit=5&offset=0&q=`))
  record('Fee account page reports its total', Array.isArray(pagedAccounts.data) && Number.isInteger(pagedAccounts.total))
  await expectError('Paging limit above 100 is refused', p1.get(`${I}/admissions?limit=500`), 'VALIDATION_FAILED', 422)
  const approvedOnly = await expectOk('Filter admissions by status on the server', p1.get(`${I}/admissions?limit=20&offset=0&q=&admission_status=APPROVED`))
  record('Status filter keeps only that status', approvedOnly.data.length > 0 && approvedOnly.data.every(r => r.admission_status === 'APPROVED'))
  await expectError('Status filter accepts only status codes', p1.get(`${I}/admissions?admission_status=approved;drop`), 'VALIDATION_FAILED', 422)
  await expectError('Unknown admission detail', p1.get(`${I}/admissions/99999999`), 'ADMISSION_NOT_FOUND', 404)
  const enrollments = (await expectOk('List enrollments', p1.get(`${I}/enrollments`))).data
  const enrollment = enrollments.find(e => Number(e.admission_id) === admission)
  record('Enrollment created on approval', Boolean(enrollment && enrollment.status === 'ACTIVE'))
  const account = await expectOk('Fee account opened automatically', p1.get(`${I}/enrollments/${enrollment.id}/fee-account`))
  record('Fee charges posted from the active structure', account.charges?.length === 1 && Number(account.charges[0].amount) === 12000)

  // Payment
  const drawer = (await expectOk('Open cash drawer', p1.post(`${I}/cash-drawers/open`, { opening_balance: '0.00' }))).id
  const pay = await expectOk('Post partial cash payment with receipt', p1.post(`${I}/fee-accounts/${account.account.id}/payments`, {
    payment_number: `PAY${RUN}`, idempotency_key: `idem-${RUN}`, amount: '5000.00', payment_method: 'CASH',
    receipt_number: `RCPT${RUN}`, next_due_date: '2027-01-15', due_reason: 'Second installment',
    allocations: [{ charge_id: account.charges[0].id, amount: '5000.00' }],
  }))
  record('Balance after partial payment', Number(pay.balance) === 7000, `balance ${pay.balance}`)
  const receipts = (await expectOk('Read receipts', p1.get(`${I}/fee-accounts/${account.account.id}/receipts`))).data || []
  record('Receipt issued', receipts.some(r => r.receipt_number === `RCPT${RUN}`))
  await expectOk('Close cash drawer', p1.post(`${I}/cash-drawers/close`, { drawer_id: drawer, actual_closing_balance: '5000.00', closing_note: 'Counted' }))

  // Exam gate: PRN
  await expectError('Exam result without PRN', p1.post(`${I}/enrollments/${enrollment.id}/exams`, {
    course_year: 1, exam_date: '2026-11-20', result_status: 'PASS', result_declared_on: '2026-11-28', attendance_percentage: 90, subjects: subjects(),
  }), 'PRN_REQUIRED', 409)
  await expectOk('Portal status MIGRATED', p1.post(`${I}/admissions/${admission}/portal-status`, { portal_status: 'MIGRATED', portal_reference: `SIDH-UP-${RUN}` }))
  await expectOk('Portal status SIDH_VERIFIED with PRN', p1.post(`${I}/admissions/${admission}/portal-status`, { portal_status: 'SIDH_VERIFIED', portal_reference: `SIDH-VER-${RUN}`, prn: `PRN${RUN}` }))

  // AITT dates follow the official schedule: the 2026 session's AITT is June/July 2027, after training ends.
  await expectError('2026 session AITT result before training ends is refused', p1.post(`${I}/enrollments/${enrollment.id}/exams`, {
    course_year: 1, exam_date: '2026-11-20', result_status: 'PASS', result_declared_on: '2026-11-28', attendance_percentage: 90, subjects: subjects(),
  }), 'EXAM_BEFORE_TRAINING_END', 422)

  // Attendance gate for a non-Principal (checked on the 2025 session trainee below)
  const adminUser = `admin${RUN}`
  await expectOk('Create Administrator with exam permission', p1.post(`${I}/memberships`, {
    username: adminUser, email: `${adminUser}@example.test`, temporary_password: `Temp-${PASSWORD}`,
    permissions: ['institute.view', 'examination.view', 'examination.manage'],
  }))
  const admin = new Client(adminUser)
  await expectOk('Administrator login', admin.post('/api/auth/login', { identifier: adminUser, password: `Temp-${PASSWORD}` }))
  await expectOk('Administrator replaces temporary password', admin.post('/api/auth/change-temporary-password', { new_password: `New-${PASSWORD}` }))
  await expectOk('Administrator logs in again', admin.post('/api/auth/login', { identifier: adminUser, password: `New-${PASSWORD}` }))
  await expectError('Undeclared (PENDING) result is not recorded', p1.post(`${I}/enrollments/${enrollment.id}/exams`, {
    course_year: 1, exam_date: '2026-11-20', result_status: 'PENDING', attendance_percentage: 90, subjects: subjects(),
  }), 'RESULT_NOT_DECLARED', 422)

  // Completion and certificate gates before passing
  await expectError('Complete enrollment without passing results', p1.post(`${I}/enrollments/${enrollment.id}/status`, { status: 'COMPLETED', ended_reason: 'Course over' }), 'COURSE_RESULTS_INCOMPLETE', 409)
  await expectOk('Create NOT_ISSUED certificate record', p1.post(`${I}/enrollments/${enrollment.id}/certificate`, {}))
  await expectError('Issue certificate before completion', p1.post(`${I}/enrollments/${enrollment.id}/certificate/issue`, { certificate_number: `NTC${RUN}`, issued_on: '2026-11-30' }), 'ENROLLMENT_NOT_COMPLETED', 409)
  await expectError('Cancel batch with an active enrollment', p1.post(`${I}/batches/${batch.id}/status`, { status: 'CANCELLED' }), 'BATCH_HAS_OPEN_TRAINEES', 409)

  // Session 2025: training 01.09.2025-16.06.2026, AITT 2026 practicals 06-10.07.2026, result 10.08.2026.
  const regular2025 = intakes.find(x => Number(x.dgt_session) === 2025 && x.training_pattern === 'REGULAR' && x.status === 'ACTIVE')
  const diesel = trades.find(t => t.trade_name === 'Mechanic Diesel')
  record('Seeded 2025 REGULAR intake and Mechanic Diesel present', Boolean(regular2025 && diesel))
  const dieselUnit = (await expectOk('2025: create Mechanic Diesel unit', p1.post(`${I}/trade-units`, { cts_trade_id: diesel.id, unit_number: 1 }))).id
  await expectOk('2025: confirm affiliation', p1.post(`${I}/trade-units/${dieselUnit}/affiliation`, { affiliation_status: 'AFFILIATED', affiliation_order_number: `DGT-6/1/2016-TC/D${dieselUnit}`, reason: 'Affiliation order verified on NCVT MIS' }))
  const dieselItsu = (await expectOk('2025: ITSU on shift 1', p1.post(`${I}/itsu`, { trade_unit_id: dieselUnit, shift_id: shift(1).id, is_dst_affiliated: false }))).id
  const dieselBatch = await expectOk('2025: batch on the 2025 REGULAR intake', p1.post(`${I}/batches`, { itsu_register_id: dieselItsu, academic_intake_id: regular2025.id }))
  record('2025 batch code', dieselBatch.batch_code === '1006-U1-S1-2025', dieselBatch.batch_code)
  await expectOk('2025: activate batch', p1.post(`${I}/batches/${dieselBatch.id}/status`, { status: 'ACTIVE' }))
  const dieselYears = (await p1.get(`${I}/course-years`)).body.data.filter(y => Number(y.batch_id) === dieselBatch.id)
  record('One course year for a 1-year trade with the 2025 training dates', dieselYears.length === 1 && dieselYears[0].training_start_date === '2025-09-01' && dieselYears[0].expected_end_date === '2026-06-16')
  const in2025 = (overrides = {}, student = {}) => trainee(dieselBatch.id, { admitted_on: '2025-09-20', dgt_session_code: '82025', ...overrides }, student)
  await expectError('2025: admission after the 17.10.2025 last date', p1.post(`${I}/admissions`, in2025({ admitted_on: '2025-10-20' })), 'INVALID_ADMISSION_DATE')
  await expectError('Mobile number with a 0 prefix is refused', p1.post(`${I}/admissions`, in2025({}, { mobile_number: '0987654321' })), 'VALIDATION_FAILED', 422)
  await expectError('Name with a character outside the SIDH list is refused', p1.post(`${I}/admissions`, in2025({}, { full_name: 'Ravi_Kumar' })), 'VALIDATION_FAILED', 422)
  const passer = (await expectOk('2025: admission (apostrophe in name, SIDH allowed)', p1.post(`${I}/admissions`, in2025({}, { full_name: "Ankit D'Souza" })))).id
  const failer = (await expectOk('2025: second admission', p1.post(`${I}/admissions`, in2025()))).id
  const prn = {}
  for (const [id, label] of [[passer, 'P'], [failer, 'F']]) {
    await expectOk(`2025: approve admission ${label}`, p1.post(`${I}/admissions/${id}/decision`, { decision: 'APPROVED' }))
    await p1.post(`${I}/admissions/${id}/portal-status`, { portal_status: 'MIGRATED', portal_reference: `SIDH-UP-${label}${RUN}` })
    await expectOk(`2025: SIDH verified with PRN ${label}`, p1.post(`${I}/admissions/${id}/portal-status`, { portal_status: 'SIDH_VERIFIED', portal_reference: `SIDH-VER-${label}${RUN}`, prn: `PRN${label}${RUN}` }))
    prn[label] = (await p1.get(`${I}/enrollments`)).body.data.find(e => Number(e.admission_id) === id).id
  }
  const aitt = { course_year: 1, exam_date: '2026-07-06', result_declared_on: '2026-08-10' }
  await expectError('AITT dated before the 16.06.2026 training end is refused', p1.post(`${I}/enrollments/${prn.P}/exams`, { ...aitt, exam_date: '2026-06-10', result_status: 'PASS', attendance_percentage: 90, subjects: subjects() }), 'EXAM_BEFORE_TRAINING_END', 422)
  await expectError('Result declared before the exam date is refused', p1.post(`${I}/enrollments/${prn.P}/exams`, { ...aitt, result_declared_on: '2026-07-01', result_status: 'PASS', attendance_percentage: 90, subjects: subjects() }), 'RESULT_NOT_DECLARED', 422)
  await expectError('Attendance below 80% relaxed by a non-Principal', admin.post(`${I}/enrollments/${prn.P}/exams`, { ...aitt, result_status: 'PASS', attendance_percentage: 70, attendance_relaxation_reason: 'Medical leave', subjects: subjects() }), 'ATTENDANCE_BELOW_80', 409)
  await expectOk('2025: AITT 2026 main attempt PASS (practical 06.07.2026, result 10.08.2026)', p1.post(`${I}/enrollments/${prn.P}/exams`, { ...aitt, result_status: 'PASS', attendance_percentage: 90, subjects: subjects() }))
  await expectOk('2025: AITT 2026 main attempt FAIL for the second trainee', p1.post(`${I}/enrollments/${prn.F}/exams`, { ...aitt, result_status: 'FAIL', attendance_percentage: 86, subjects: subjects('FAIL') }))
  await expectError('Supplementary exam before the main result is refused', p1.post(`${I}/enrollments/${prn.F}/exams`, {
    course_year: 1, exam_date: '2026-08-05', result_status: 'PASS', result_declared_on: '2026-08-20',
    subjects: [{ subject_name: 'Trade Practical', maximum_marks: 100, marks_obtained: 70, result_status: 'PASS' }],
  }), 'SUPPLEMENTARY_BEFORE_RESULT', 422)
  // Three supplementary attempts are permitted (DGT-18011/4/2023, 14.11.2025). Dates below are test values after each result.
  const failedPaper = [{ subject_name: 'Trade Practical', maximum_marks: 100, marks_obtained: 40, result_status: 'FAIL' }]
  for (const [n, exam_date, result_declared_on] of [[1, '2026-08-20', '2026-09-01'], [2, '2026-09-10', '2026-09-20'], [3, '2026-10-01', '2026-10-10']]) {
    await expectOk(`2025: supplementary attempt ${n} FAIL`, p1.post(`${I}/enrollments/${prn.F}/exams`, { course_year: 1, exam_date, result_declared_on, result_status: 'FAIL', subjects: failedPaper }))
  }
  await expectError('A fourth supplementary attempt is refused', p1.post(`${I}/enrollments/${prn.F}/exams`, {
    course_year: 1, exam_date: '2026-10-20', result_declared_on: '2026-10-30', result_status: 'PASS',
    subjects: [{ subject_name: 'Trade Practical', maximum_marks: 100, marks_obtained: 70, result_status: 'PASS' }],
  }), 'SUPPLEMENTARY_LIMIT_REACHED', 409)
  await expectOk('2025: complete enrollment after passing', p1.post(`${I}/enrollments/${prn.P}/status`, { status: 'COMPLETED', ended_reason: 'Passed AITT 2026' }))
  await expectError('Certificate dated before the result is refused', p1.post(`${I}/enrollments/${prn.P}/certificate/issue`, { certificate_number: `NTC${RUN}`, issued_on: '2026-08-05' }), 'CERTIFICATE_DATE_INVALID', 422)
  await expectOk('2025: issue NTC certificate', p1.post(`${I}/enrollments/${prn.P}/certificate/issue`, { certificate_number: `NTC${RUN}`, issued_on: '2026-08-20' }))
  const certs = (await expectOk('Read certificate register', p1.get(`${I}/certificate-records`))).data
  record('Certificate ISSUED in register', certs.some(c => Number(c.enrollment_id) === Number(prn.P) && c.issue_status === 'ISSUED'))

  const finalizedPlan = (await p1.get(`${I}/course-years`)).body.data.find(y=>Number(y.batch_id)===Number(dieselBatch.id))
  await expectError('Issued certificate freezes course-year dates', p1.post(`${I}/course-years/${finalizedPlan.id}/dates`, { training_start_date: finalizedPlan.training_start_date, expected_end_date:'2027-12-31', planning_status:finalizedPlan.planning_status, change_reason:'Regression test' }), 'COURSE_YEAR_FINALIZED',409)

  // Two-year trade admitted in 2025: Course Year 2 runs 10.08.2026-29.05.2027 (2026 calendar rows 11-12).
  await expectError('Overlapping second course year cannot reuse the same ITSU', p1.post(`${I}/batches`, { itsu_register_id: itsu1, academic_intake_id: regular2025.id }), 'ITSU_OCCUPIED', 409)
  const alternateItsu = (await expectOk('Alternate shift for the overlapping 2025 batch', p1.post(`${I}/itsu`, { trade_unit_id: unit1, shift_id: shift(2).id, is_dst_affiliated: false }))).id
  const twoYearBatch = await expectOk('2025: Electrician batch on the 2025 intake', p1.post(`${I}/batches`, { itsu_register_id: alternateItsu, academic_intake_id: regular2025.id }))
  await expectOk('2025: activate Electrician batch', p1.post(`${I}/batches/${twoYearBatch.id}/status`, { status: 'ACTIVE' }))
  const twoYears = (await p1.get(`${I}/course-years`)).body.data.filter(y => Number(y.batch_id) === twoYearBatch.id).sort((a, b) => a.course_year - b.course_year)
  record('Course Year 2 takes the 2026 calendar dates', twoYears.length === 2 && twoYears[1].training_start_date === '2026-08-10' && twoYears[1].expected_end_date === '2027-05-29')
  const twoAdmission = (await expectOk('2025: Electrician admission', p1.post(`${I}/admissions`, trainee(twoYearBatch.id, { admitted_on: '2025-09-20', dgt_session_code: '82025' })))).id
  await expectOk('2025: approve Electrician admission', p1.post(`${I}/admissions/${twoAdmission}/decision`, { decision: 'APPROVED' }))
  await p1.post(`${I}/admissions/${twoAdmission}/portal-status`, { portal_status: 'MIGRATED', portal_reference: `SIDH-UP-E${RUN}` })
  await expectOk('2025: Electrician PRN', p1.post(`${I}/admissions/${twoAdmission}/portal-status`, { portal_status: 'SIDH_VERIFIED', portal_reference: `SIDH-VER-E${RUN}`, prn: `PRNE${RUN}` }))
  const twoEnrollment = (await p1.get(`${I}/enrollments`)).body.data.find(e => Number(e.admission_id) === twoAdmission).id
  await expectOk('2025: Course Year 1 AITT 2026 PASS', p1.post(`${I}/enrollments/${twoEnrollment}/exams`, { ...aitt, result_status: 'PASS', attendance_percentage: 91, subjects: subjects() }))
  await expectError('Course Year 2 AITT before 29.05.2027 is refused', p1.post(`${I}/enrollments/${twoEnrollment}/exams`, { ...aitt, course_year: 2, exam_date: '2026-11-20', result_declared_on: '2026-11-28', result_status: 'PASS', attendance_percentage: 91, subjects: subjects() }), 'EXAM_BEFORE_TRAINING_END', 422)
  await expectError('2-year trainee cannot complete after Course Year 1 only', p1.post(`${I}/enrollments/${twoEnrollment}/status`, { status: 'COMPLETED', ended_reason: 'Early' }), 'COURSE_RESULTS_INCOMPLETE', 409)

  // Withdrawal keeps the fee account open
  const second = (await expectOk('Create second admission', p1.post(`${I}/admissions`, trainee(batch.id)))).id
  await expectOk('Approve second admission', p1.post(`${I}/admissions/${second}/decision`, { decision: 'APPROVED' }))
  const enrollment2 = (await p1.get(`${I}/enrollments`)).body.data.find(e => Number(e.admission_id) === second)
  const withdrawn = await expectOk('Withdraw second enrollment', p1.post(`${I}/enrollments/${enrollment2.id}/status`, { status: 'WITHDRAWN', ended_reason: 'Trainee left' }))
  record('Withdrawal keeps the fee account open with its balance', withdrawn.fee_account?.account_status === 'OPEN' && Number(withdrawn.fee_account.balance) === 12000 && /stays open/.test(withdrawn.message))

  // Capacity: fill the second batch (unit strength 20).
  // Its unit was suspended above; restore the affiliation so admissions are allowed.
  await expectOk('Restore unit 2 affiliation', p1.post(`${I}/trade-units/${unit2}/affiliation`, { affiliation_status: 'AFFILIATED', affiliation_order_number: `DGT-6/1/2016-TC/${unit2}`, reason: 'Show-cause notice withdrawn' }))
  let filled = 0
  for (let i = 0; i < Number(electrician.unit_strength); i += 1) {
    const created = await p1.post(`${I}/admissions`, trainee(fullBatch.id))
    if (created.status !== 201) break
    const approved = await p1.post(`${I}/admissions/${created.body.id}/decision`, { decision: 'APPROVED' })
    if (approved.status === 200) filled += 1
  }
  record(`Fill batch to unit strength (${electrician.unit_strength})`, filled === Number(electrician.unit_strength), `${filled} approved`)
  await expectError('Admission beyond unit strength', p1.post(`${I}/admissions`, trainee(fullBatch.id)), 'SEAT_CAPACITY_REACHED', 409)

  // The retired admission-import feature has no API any more.
  const gone = await p1.get(`${I}/admissions/imports`)
  record('Removed admission-import endpoint is not served', gone.status === 404 || gone.status === 405, `HTTP ${gone.status}`)

  // Six-month trade on the Batch II intake (shifts 6, 7, 8)
  if (sixMonth && batchTwo) {
    const sixUnit = (await expectOk('6-month: create trade unit', p1.post(`${I}/trade-units`, { cts_trade_id: sixMonth.id, unit_number: 1 }))).id
    await expectOk('6-month: confirm affiliation', p1.post(`${I}/trade-units/${sixUnit}/affiliation`, {
      affiliation_status: 'AFFILIATED', affiliation_order_number: `DGT-6/1/2016-TC/S${sixUnit}`, reason: 'Affiliation order verified on NCVT MIS',
    }))
    const sixShift1 = (await expectOk('6-month: ITSU on shift 1', p1.post(`${I}/itsu`, { trade_unit_id: sixUnit, shift_id: shift(1).id, is_dst_affiliated: false }))).id
    const sixShift6 = (await expectOk('6-month: ITSU on shift 6', p1.post(`${I}/itsu`, { trade_unit_id: sixUnit, shift_id: shift(6).id, is_dst_affiliated: false }))).id
    await expectError('6-month trade refuses the REGULAR intake', p1.post(`${I}/batches`, { itsu_register_id: sixShift1, academic_intake_id: regular.id }), 'INVALID_TRAINING_PATTERN')
    await expectError('BATCH_II intake refuses shift 1', p1.post(`${I}/batches`, { itsu_register_id: sixShift1, academic_intake_id: batchTwo.id }), 'INVALID_INTAKE_SHIFT')
    const sixBatch = await expectOk('6-month: batch on the BATCH_II intake (shift 6)', p1.post(`${I}/batches`, { itsu_register_id: sixShift6, academic_intake_id: batchTwo.id }))
    record('6-month batch code marks Batch II', /-S6-2026-II$/.test(sixBatch.batch_code), sixBatch.batch_code)
    await expectOk('6-month: activate batch', p1.post(`${I}/batches/${sixBatch.id}/status`, { status: 'ACTIVE' }))
    const sixYears = (await p1.get(`${I}/course-years`)).body.data.filter(y => Number(y.batch_id) === sixBatch.id)
    record('One course year for the 6-month trade', sixYears.length === 1 && sixYears[0].training_start_date === batchTwo.training_start_date)
    const sixTrainee = trainee(sixBatch.id, { admitted_on: '2026-11-25' }, { tenth_science_mathematics: false })
    const sixAdmission = (await expectOk('6-month: admission inside the Batch II window (10th pass, any subjects)', p1.post(`${I}/admissions`, sixTrainee))).id
    await expectOk('6-month: approve admission', p1.post(`${I}/admissions/${sixAdmission}/decision`, { decision: 'APPROVED' }))
    const sixEnrollment = (await p1.get(`${I}/enrollments`)).body.data.find(e => Number(e.admission_id) === sixAdmission)
    await expectOk('6-month: portal MIGRATED', p1.post(`${I}/admissions/${sixAdmission}/portal-status`, { portal_status: 'MIGRATED', portal_reference: `SIDH-UP-S${RUN}` }))
    await expectOk('6-month: SIDH_VERIFIED with PRN', p1.post(`${I}/admissions/${sixAdmission}/portal-status`, { portal_status: 'SIDH_VERIFIED', portal_reference: `SIDH-VER-S${RUN}`, prn: `PRNS${RUN}` }))
    await expectError('6-month trade has no Course Year 2', p1.post(`${I}/enrollments/${sixEnrollment.id}/exams`, {
      course_year: 2, exam_date: '2026-11-26', result_status: 'PASS', result_declared_on: '2026-11-28', attendance_percentage: 90, subjects: subjects(),
    }), 'ENROLLMENT_OR_YEAR_INVALID', 422)
    // Batch II 2026 trains 25.01.2027-29.05.2027 with AITT June/July 2027, so no result can exist yet.
    await expectError('6-month: Batch II AITT before training ends is refused', p1.post(`${I}/enrollments/${sixEnrollment.id}/exams`, {
      course_year: 1, exam_date: '2026-11-26', result_status: 'PASS', result_declared_on: '2026-11-28', attendance_percentage: 92, subjects: subjects(),
    }), 'EXAM_BEFORE_TRAINING_END', 422)
  }

  // Cross-institute isolation
  const p2 = await principal('b')
  await expectOk('Create second institute', p2.post('/api/institutes/initial', {
    official_name: `Private Test ITI ${RUN}`, mis_code: `PV${RUN}`, address_line: 'Main Road', village_city: 'Gaya',
    district: 'Gaya', pin_code: '823001',
  }))
  await expectError('Other institute cannot read batches', p2.get(`${I}/batches`), 'FORBIDDEN', 403)
  await expectError('Other institute cannot read an admission in full', p2.get(`${I}/admissions/${admission}`), 'FORBIDDEN', 403)
  await expectError('Other institute cannot read the institute profile', p2.get(I), 'FORBIDDEN', 403)
  await expectError('Other institute cannot approve admissions', p2.post(`${I}/admissions/${second}/decision`, { decision: 'REJECTED' }), 'FORBIDDEN', 403)
}

main().catch(error => {
  record('Run aborted', false, error.message)
}).finally(() => {
  const failed = results.filter(r => !r.ok)
  console.log(`\n${results.length - failed.length}/${results.length} checks passed`)
  if (failed.length) { console.log('Failed:'); for (const f of failed) console.log(` - ${f.name}: ${f.detail}`) }
  process.exitCode = failed.length ? 1 : 0
})
