/** P0 FEE-021: a posted payment can still be reversed after a refund from resulting credit was already paid. */
import fs from 'node:fs';
import { execFileSync } from 'node:child_process';
import { randomBytes, randomUUID } from 'node:crypto';

const API_BASE = process.env.QA_API_BASE || 'http://127.0.0.1:8080';
const ORIGIN = process.env.FRONTEND_URL || 'http://127.0.0.1:5173';
const PRINCIPAL_EMAIL = process.env.TEST_PRINCIPAL_EMAIL || 'qa.principal@example.test';
const PRINCIPAL_PASSWORD = process.env.TEST_PRINCIPAL_PASSWORD || 'QaPrincipal#2026x';
const ADMIN_EMAIL = process.env.QA_ADMIN_EMAIL;
const ADMIN_PASSWORD = process.env.QA_ADMIN_PASSWORD || 'AdminPass456!';
const OUT = process.env.QA_REVREF_OUT;
const DB_NAME = process.env.QA_DB_NAME || 'iti_erp_test_qa2212q';
if (!OUT || !ADMIN_EMAIL) throw new Error('QA_REVREF_OUT and QA_ADMIN_EMAIL required');
if (!/^iti_erp_test_qa[a-z0-9_]+$/i.test(DB_NAME)) throw new Error('Refusing non-QA database');
const MYSQL = 'C:\\xampp\\mysql\\bin\\mysql.exe';
const SUFFIX = randomBytes(4).toString('hex');
const results = [];
const facts = {};
function sql(q) { return execFileSync(MYSQL, ['--protocol=tcp', '-h', '127.0.0.1', '-P', '3307', '-u', 'root', '-N', '-B', '-e', q], { encoding: 'utf8' }).trim(); }
function check(caseId, name, pass, detail = '') { results.push({ caseId, name, pass: Boolean(pass), detail }); console.log(`${pass ? 'PASS' : 'FAIL'} | ${caseId} | ${name} | ${detail}`); }
function code(r) { return r.data?.error?.code || `HTTP_${r.status}`; }
function todayIst() { return new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Kolkata' }); }
class Client {
  constructor(email, password) { this.email = email; this.password = password; this.cookie = ''; this.csrf = ''; this.stepUp = ''; this.user = null; }
  async req(path, { method = 'GET', body } = {}) {
    const headers = { Accept: 'application/json', Origin: ORIGIN };
    if (body !== undefined) headers['Content-Type'] = 'application/json';
    if (this.cookie) headers.Cookie = this.cookie;
    if (this.csrf && method !== 'GET') headers['X-CSRF-Token'] = this.csrf;
    if (this.stepUp) headers['X-Step-Up-Token'] = this.stepUp;
    const res = await fetch(API_BASE + path, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) });
    const text = await res.text(); let data = null; try { data = text ? JSON.parse(text) : null; } catch {}
    return { status: res.status, data, text, headers: res.headers };
  }
  async login() {
    const r = await this.req('/api/auth/login', { method: 'POST', body: { identifier: this.email, password: this.password } });
    if (r.status !== 200) throw new Error(`login failed ${r.status}`);
    this.user = r.data.user; this.cookie = (r.headers.get('set-cookie') || '').split(';')[0];
    this.csrf = (await this.req('/api/auth/csrf')).data?.csrf_token || '';
    await this.refreshStepUp();
  }
  async refreshStepUp() { const s = await this.req('/api/auth/step-up', { method: 'POST', body: { password: this.password } }); if (s.status !== 200) throw new Error(`step-up failed ${s.status}`); this.stepUp = s.data?.step_up_token || ''; }
  get(p) { return this.req(p); } post(p, body) { return this.req(p, { method: 'POST', body }); }
}
async function main() {
  const health = await (await fetch(API_BASE + '/api/health')).json();
  if (health.test_database !== DB_NAME) throw new Error(`DB mismatch ${health.test_database}`);
  const p = new Client(PRINCIPAL_EMAIL, PRINCIPAL_PASSWORD);
  const a = new Client(ADMIN_EMAIL, ADMIN_PASSWORD);
  await p.login(); await a.login();

  // Fresh DEO applicant/admission/account with the active structure (two 1000.00 charges).
  const mobile = '9' + String(Number.parseInt(SUFFIX, 16) % 1000000000).padStart(9, '0');
  const body = {
    batch_id: 1, dgt_session_code: '82026', admitted_on: todayIst(), trainee_type: 'TRAINEE', is_dual_mode: false,
    admission_source: 'MANAGEMENT', residential_certificate_number: 'RES/QA/REV/1', residential_certificate_issue_date: '2020-01-01',
    residential_certificate_authority: 'Circle Officer, QA', previous_iti_training: false, medical_fitness_certified: true,
    anti_ragging_undertaking: true, admission_undertaking: true,
    student: { full_name: 'QA Refund Reversal Trainee', nationality: 'Indian', aadhaar_not_available: true, mobile_number: mobile, gender: 'MALE', date_of_birth: '2005-01-01', father_guardian_name: 'QA Father', mother_name: 'QA Mother', category: 'GENERAL', highest_qualification: '10TH', has_disability: false, economically_weaker_section: false, state_reservation_category: 'UR', bihar_domicile: true, perm_address_line: '123 QA Street', perm_village_city: 'Patna', perm_post_office: 'Patna GPO', perm_police_station: 'Kotwali', perm_district: 'Patna', perm_state: 'Bihar', perm_pin_code: '800001', corr_same_as_permanent: true, email: `qa.revref.${SUFFIX}@example.test` },
    qualifications: [{ qualification_level: '10TH', subject_basis: 'SCIENCE_MATHEMATICS', board_university: 'QA Board', institution_name: 'QA School', roll_number: `QRF${SUFFIX}`, passing_year: 2020, total_marks: 500, obtained_marks: 300, mathematics_passed: true, science_passed: true }],
    eligibility_qualification: '10TH', declaration: { accepted: true, declared_by: 'APPLICANT', declared_by_name: 'QA Refund Reversal Trainee', place: 'Patna' },
  };
  const saved = await a.post('/api/institutes/1/admissions', body);
  if (saved.status !== 201) throw new Error(`admission save ${saved.status}/${code(saved)}`);
  await p.refreshStepUp();
  const approved = await p.post(`/api/institutes/1/admissions/${saved.data.id}/decision`, { decision: 'APPROVED' });
  if (approved.status !== 200) throw new Error(`approval ${approved.status}/${code(approved)}`);
  const accountId = Number(approved.data?.fee_account?.id || 0);
  const detail = async () => (await p.get(`/api/institutes/1/fee-accounts/${accountId}`)).data?.data;
  const initial = await detail();
  const charges = initial?.charges || [];
  if (!accountId || charges.length !== 2) throw new Error(`account/charges missing ${accountId}/${charges.length}`);
  facts.accountId = accountId;
  facts.charges = charges.map((c) => ({ id: Number(c.id), amount: c.amount }));

  // P: settle both charges by UPI.
  const settle = await a.post(`/api/institutes/1/fee-accounts/${accountId}/payments`, {
    idempotency_key: `qa-revref-settle-${randomUUID()}`, amount: '2000.00', payment_method: 'UPI', reference_number: `QAREVREF${SUFFIX}`,
    allocations: charges.map((c) => ({ charge_id: c.id, amount: '1000.00' })),
  });
  if (settle.status !== 201) throw new Error(`settle payment ${settle.status}/${code(settle)}`);
  const paymentId = Number(settle.data.id);
  facts.paymentId = paymentId;
  const settled = await detail();

  // Create 500.00 verified credit by approved adjustment; request/approve/pay a CASH refund from it.
  const adjReq = await a.post('/api/institutes/1/fee-adjustments', { fee_account_id: accountId, charge_id: charges[0].id, adjustment_type: 'CREDIT', amount: '500.00', reason: 'QA refundable credit from settled payment' });
  if (adjReq.status !== 201) throw new Error(`adjustment request ${adjReq.status}/${code(adjReq)}`);
  await p.refreshStepUp();
  const adjApprove = await p.post(`/api/institutes/1/fee-adjustments/${adjReq.data.id}/decision`, { decision: 'APPROVED' });
  const credit = await detail();
  const refundReq = await a.post('/api/institutes/1/fee-refunds', { fee_account_id: accountId, amount: '500.00', refund_method: 'CASH', reason: 'QA paid refund before original payment bounces' });
  if (refundReq.status !== 201) throw new Error(`refund request ${refundReq.status}/${code(refundReq)}`);
  await p.refreshStepUp();
  const refundApprove = await p.post(`/api/institutes/1/fee-refunds/${refundReq.data.id}/approve`, { decision: 'APPROVED' });
  await a.refreshStepUp();
  const drawerOpen = await a.post('/api/institutes/1/cash-drawers/open', { opening_balance: '1000.00' });
  const refundPay = await a.post(`/api/institutes/1/fee-refunds/${refundReq.data.id}/pay`, {});
  const afterRefund = await detail();
  const refundPaidStatus = sql(`USE ${DB_NAME}; SELECT status FROM fee_refunds WHERE id=${Number(refundReq.data.id)};`);

  // Reverse the original payment after the refund is paid.
  const revReq = await a.post('/api/institutes/1/payment-reversals', { payment_id: paymentId, reason: 'QA cheque/UPI originally posted then bounced after refund was already paid' });
  if (revReq.status !== 201) throw new Error(`reversal request ${revReq.status}/${code(revReq)}`);
  const revId = Number(revReq.data.id);
  await p.refreshStepUp();
  const revApprove = await p.post(`/api/institutes/1/payment-reversals/${revId}/decision`, { decision: 'APPROVED', decision_reason: 'QA Principal approves reversal of the refunded payment' });
  await a.refreshStepUp();
  const revNoDue = await a.post(`/api/institutes/1/payment-reversals/${revId}/execute`, {});
  const afterNoDue = await detail();
  const stateAfterNoDue = sql(`USE ${DB_NAME}; SELECT r.status,p.status,rc.status FROM fee_payment_reversals r JOIN fee_payments p ON p.id=r.original_payment_id LEFT JOIN fee_receipts rc ON rc.payment_id=p.id WHERE r.id=${revId};`);
  await a.refreshStepUp();
  const revWithDue = await a.post(`/api/institutes/1/payment-reversals/${revId}/execute`, { next_due_date: '2027-03-01' });
  const afterRev = await detail();
  const stateAfterRev = sql(`USE ${DB_NAME}; SELECT r.status,p.status,rc.status FROM fee_payment_reversals r JOIN fee_payments p ON p.id=r.original_payment_id LEFT JOIN fee_receipts rc ON rc.payment_id=p.id WHERE r.id=${revId};`);
  const ledgerRows = sql(`USE ${DB_NAME}; SELECT entry_type,debit_amount,credit_amount FROM student_fee_ledger_entries WHERE student_fee_account_id=${accountId} AND entry_type IN ('REFUND','REVERSAL','ADJUSTMENT','PAYMENT') ORDER BY id;`).split('\n').map((l) => l.split('\t'));
  const hasRefundDebit = ledgerRows.some((x) => x[0] === 'REFUND' && x[1] === '500.00');
  const hasReversalDebit = ledgerRows.some((x) => x[0] === 'REVERSAL' && x[1] === '2000.00');
  const refundRowsBefore = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM fee_refunds WHERE student_fee_account_id=${accountId};`));
  const invalidRefund = await a.post('/api/institutes/1/fee-refunds', { fee_account_id: accountId, amount: '1.00', refund_method: 'CASH', reason: 'QA attempt to refund now invalidated credit' });
  const refundRowsAfter = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM fee_refunds WHERE student_fee_account_id=${accountId};`));
  const refundHistory = sql(`USE ${DB_NAME}; SELECT status,amount FROM fee_refunds WHERE id=${Number(refundReq.data.id)};`);
  const adjHistory = sql(`USE ${DB_NAME}; SELECT status,adjustment_type,amount FROM student_fee_charge_adjustments WHERE id=${Number(adjReq.data.id)};`);
  check('FEE-021', 'Reversal remains possible after refund paid; missing new due date blocks atomically, then reversal restores due; invalid credit cannot be refunded and history stays',
    settle.status === 201 && settled?.account?.balance === '0.00' && adjReq.status === 201 && adjApprove.status === 200 && credit?.account?.balance === '-500.00' &&
    refundReq.status === 201 && refundApprove.status === 200 && drawerOpen.status === 201 && refundPay.status === 200 && refundPaidStatus === 'PAID' && afterRefund?.account?.balance === '0.00' &&
    revReq.status === 201 && revApprove.status === 200 && revNoDue.status === 422 && code(revNoDue) === 'NEXT_DUE_DATE_REQUIRED' && afterNoDue?.account?.balance === '0.00' && stateAfterNoDue === 'APPROVED\tPOSTED\tISSUED' &&
    revWithDue.status === 200 && stateAfterRev === 'EXECUTED\tREVERSED\tVOID' && afterRev?.account?.balance === '2000.00' && afterRev?.account?.next_due_date === '2027-03-01' &&
    hasRefundDebit && hasReversalDebit && refundHistory === 'PAID\t500.00' && adjHistory === 'APPROVED\tCREDIT\t500.00' &&
    invalidRefund.status >= 400 && code(invalidRefund) === 'REFUND_CREDIT_EXCEEDED' && refundRowsAfter === refundRowsBefore,
    `settle=${settle.status}/balance=${settled?.account?.balance}, adjustment=${adjReq.status}/${adjApprove.status}/balance=${credit?.account?.balance}, refund=${refundReq.status}/${refundApprove.status}/${refundPay.status} status=${refundPaidStatus}, balanceAfterRefund=${afterRefund?.account?.balance}, reversalReq=${revReq.status}, approval=${revApprove.status}, noDue=${revNoDue.status}/${code(revNoDue)} balance=${afterNoDue?.account?.balance} state=${stateAfterNoDue.replace(/\t/g,'/')}, withDue=${revWithDue.status}, afterState=${stateAfterRev.replace(/\t/g,'/')}, finalBalance=${afterRev?.account?.balance}, due=${afterRev?.account?.next_due_date}, refundHistory=${refundHistory.replace(/\t/g,'/')}, newRefund=${invalidRefund.status}/${code(invalidRefund)}, refundRows=${refundRowsBefore}->${refundRowsAfter}`);
  facts.reversalId = revId; facts.refundId = Number(refundReq.data.id); facts.adjustmentId = Number(adjReq.data.id);
  const out = { executedAt: new Date().toISOString(), database: DB_NAME, total: results.length, passed: results.filter((r) => r.pass).length, failed: results.filter((r) => !r.pass).length, facts, results };
  fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
  console.log(`Refund-then-reversal probe: ${out.passed}/${out.total} passed; output=${OUT}`);
  process.exitCode = out.failed ? 2 : 0;
}
main().catch((error) => { console.error(error.stack || error.message); try { fs.writeFileSync(OUT, JSON.stringify({ error: error.message, results, facts }, null, 2), 'utf8'); } catch {} process.exitCode = 1; });
