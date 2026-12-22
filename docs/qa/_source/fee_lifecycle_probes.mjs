/**
 * P0 fee lifecycle probes: structure versioning/applicability, future scheduling
 * and withdrawal, no re-pricing, due-date controls and insufficient-drawer cash refund.
 * Only the disposable synthetic QA database is touched.
 */
import fs from 'node:fs';
import { execFileSync } from 'node:child_process';
import { randomBytes, randomUUID } from 'node:crypto';

const API_BASE = process.env.QA_API_BASE || 'http://127.0.0.1:8080';
const ORIGIN = process.env.FRONTEND_URL || 'http://127.0.0.1:5173';
const PRINCIPAL_EMAIL = process.env.TEST_PRINCIPAL_EMAIL || 'qa.principal@example.test';
const PRINCIPAL_PASSWORD = process.env.TEST_PRINCIPAL_PASSWORD || 'QaPrincipal#2026x';
const ADMIN_EMAIL = process.env.QA_ADMIN_EMAIL;
const ADMIN_PASSWORD = process.env.QA_ADMIN_PASSWORD || 'AdminPass456!';
const OUT = process.env.QA_FEELIFE_OUT;
const DB_NAME = process.env.QA_DB_NAME || 'iti_erp_test_qa2212l';
if (!OUT || !ADMIN_EMAIL) throw new Error('QA_FEELIFE_OUT and QA_ADMIN_EMAIL required');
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
  constructor(email, password, label) { this.email = email; this.password = password; this.label = label; this.cookie = ''; this.csrf = ''; this.stepUp = ''; this.user = null; }
  async req(path, { method = 'GET', body, auth = true } = {}) {
    const headers = { Accept: 'application/json', Origin: ORIGIN };
    if (body !== undefined) headers['Content-Type'] = 'application/json';
    if (auth && this.cookie) headers.Cookie = this.cookie;
    if (auth && this.csrf && method !== 'GET') headers['X-CSRF-Token'] = this.csrf;
    if (auth && this.stepUp) headers['X-Step-Up-Token'] = this.stepUp;
    const res = await fetch(API_BASE + path, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) });
    const text = await res.text(); let data = null; try { data = text ? JSON.parse(text) : null; } catch {}
    return { status: res.status, data, text, headers: res.headers };
  }
  async login() {
    const r = await this.req('/api/auth/login', { method: 'POST', auth: false, body: { identifier: this.email, password: this.password } });
    if (r.status !== 200) throw new Error(`${this.label} login failed ${r.status} ${r.data?.error?.code || ''}`);
    this.user = r.data.user; this.cookie = (r.headers.get('set-cookie') || '').split(';')[0];
    this.csrf = (await this.req('/api/auth/csrf')).data?.csrf_token || '';
    await this.refreshStepUp(); return r;
  }
  async refreshStepUp() { const r = await this.req('/api/auth/step-up', { method: 'POST', body: { password: this.password } }); if (r.status !== 200) throw new Error(`${this.label} step-up failed ${r.status} ${code(r)}`); this.stepUp = r.data?.step_up_token || ''; }
  get(p) { return this.req(p); } post(p, body) { return this.req(p, { method: 'POST', body }); }
}

async function main() {
  const health = await (await fetch(API_BASE + '/api/health')).json();
  if (health.test_database !== DB_NAME) throw new Error(`DB mismatch ${health.test_database}`);
  const p = new Client(PRINCIPAL_EMAIL, PRINCIPAL_PASSWORD, 'Principal');
  const a = new Client(ADMIN_EMAIL, ADMIN_PASSWORD, 'Admin');
  await p.login(); await a.login();
  const heads = ((await p.get('/api/institutes/1/fee-heads')).data?.data || []).filter((h) => h.status === 'ACTIVE').slice(0, 2);
  if (heads.length < 2) throw new Error('Need two active fee heads');
  const tradeId = Number(sql(`USE ${DB_NAME}; SELECT id FROM cts_trades WHERE trade_name='Data Entry Operator' LIMIT 1;`));
  const structureList = async () => (await p.get('/api/institutes/1/fee-structures')).data?.data || [];
  const initialStructures = await structureList();
  const initialActive = initialStructures.find((s) => Number(s.cts_trade_id) === tradeId && s.status === 'ACTIVE');
  if (!initialActive) throw new Error('No initial active fee structure');
  facts.initialActiveStructure = Number(initialActive.id);
  async function createStructure(label, from, to, amount) {
    const body = { cts_trade_id: tradeId, structure_code: `QA-${label}-${SUFFIX}`.slice(0,50), structure_name: `QA ${label} ${SUFFIX}`, effective_from: from, items: heads.map((h) => ({ fee_head_id: h.id, amount })) };
    if (to) body.effective_to = to;
    return a.post('/api/institutes/1/fee-structures', body);
  }
  const detail = async (id) => (await p.get(`/api/institutes/1/fee-accounts/${id}`)).data?.data;
  const account1Before = await detail(1);

  // FEE-004 + FEE-002: expired draft cannot activate; future can schedule then withdraw; only one active version.
  const expired = await createStructure('EXPIRED', '2025-01-01', '2025-12-31', '900.00');
  const future = await createStructure('FUTURE', '2027-01-01', null, '1200.00');
  if (expired.status !== 201 || future.status !== 201) throw new Error(`Could not create test structures: ${expired.status}/${code(expired)} future=${future.status}/${code(future)}`);
  await p.refreshStepUp();
  const expiredActivate = await p.post(`/api/institutes/1/fee-structures/${expired.data.id}/activate`, {});
  const futureActivate = await p.post(`/api/institutes/1/fee-structures/${future.data.id}/activate`, {});
  const afterFutureAct = await structureList();
  const futureRow = afterFutureAct.find((s) => Number(s.id) === Number(future.data.id));
  const oldRowAfterFuture = afterFutureAct.find((s) => Number(s.id) === Number(initialActive.id));
  const activeAfterFuture = afterFutureAct.filter((s) => Number(s.cts_trade_id) === tradeId && s.status === 'ACTIVE');
  const account1AfterFuture = await detail(1);
  check('FEE-002', 'Fee structure is scoped by institute+CTS trade and activation leaves a single active version',
    futureActivate.status === 200 && activeAfterFuture.length === 1 && Number(activeAfterFuture[0].id) === Number(future.data.id) && oldRowAfterFuture?.status === 'INACTIVE',
    `initialActive=${initialActive.id}, future=${future.data.id}, activateFuture=${futureActivate.status}/${code(futureActivate)}, activeForTrade=${activeAfterFuture.map((s)=>s.id).join(',')}, previous=${oldRowAfterFuture?.status}`);

  await p.refreshStepUp();
  const withdrawFuture = await p.post(`/api/institutes/1/fee-structures/${future.data.id}/withdraw`, {});
  const afterWithdraw = await structureList();
  const futureAfterWithdraw = afterWithdraw.find((s) => Number(s.id) === Number(future.data.id));
  check('FEE-004', 'Expired draft refused; future activation is scheduled and can be withdrawn before effective; expiry state gates hold',
    expiredActivate.status === 422 && code(expiredActivate) === 'FEE_STRUCTURE_NOT_EFFECTIVE' && futureActivate.status === 200 && futureRow?.not_yet_effective === true && withdrawFuture.status === 200 && futureAfterWithdraw?.status === 'DRAFT' && futureAfterWithdraw?.not_yet_effective === false,
    `expiredActivate=${expiredActivate.status}/${code(expiredActivate)}, futureActivate=${futureActivate.status}, notYetEffective=${futureRow?.not_yet_effective}, withdraw=${withdrawFuture.status}/${code(withdrawFuture)}, afterWithdraw=${futureAfterWithdraw?.status}`);

  const current = await createStructure('CURRENT', '2026-12-01', null, '1500.00');
  if (current.status !== 201) throw new Error(`Could not create current structure ${current.status}/${code(current)}`);
  await p.refreshStepUp();
  const currentActivate = await p.post(`/api/institutes/1/fee-structures/${current.data.id}/activate`, {});
  facts.currentStructure = Number(current.data.id);

  // FEE-005: existing account pinned to v1 unchanged; new approval uses current structure only.
  let seq = 0;
  function makeApplicant() {
    seq++;
    const mobile = '9' + String((Number.parseInt(SUFFIX, 16) + seq * 7919) % 1000000000).padStart(9, '0');
    return {
      batch_id: 1, dgt_session_code: '82026', admitted_on: todayIst(), trainee_type: 'TRAINEE', is_dual_mode: false,
      admission_source: 'MANAGEMENT', residential_certificate_number: 'RES/QA/FEE/1', residential_certificate_issue_date: '2020-01-01',
      residential_certificate_authority: 'Circle Officer, QA', previous_iti_training: false, medical_fitness_certified: true,
      anti_ragging_undertaking: true, admission_undertaking: true,
      student: { full_name: 'QA Fee Lifecycle Trainee', nationality: 'Indian', aadhaar_not_available: true, mobile_number: mobile, gender: 'MALE', date_of_birth: '2005-01-01', father_guardian_name: 'QA Father', mother_name: 'QA Mother', category: 'GENERAL', highest_qualification: '10TH', has_disability: false, economically_weaker_section: false, state_reservation_category: 'UR', bihar_domicile: true, perm_address_line: '123 QA Street', perm_village_city: 'Patna', perm_post_office: 'Patna GPO', perm_police_station: 'Kotwali', perm_district: 'Patna', perm_state: 'Bihar', perm_pin_code: '800001', corr_same_as_permanent: true, email: `qa.feelife.${SUFFIX}.${seq}@example.test` },
      qualifications: [{ qualification_level: '10TH', subject_basis: 'SCIENCE_MATHEMATICS', board_university: 'QA Board', institution_name: 'QA School', roll_number: `QL${SUFFIX}${seq}`, passing_year: 2020, total_marks: 500, obtained_marks: 300, mathematics_passed: true, science_passed: true }],
      eligibility_qualification: '10TH', declaration: { accepted: true, declared_by: 'APPLICANT', declared_by_name: 'QA Fee Lifecycle Trainee', place: 'Patna' },
    };
  }
  const saved = await a.post('/api/institutes/1/admissions', makeApplicant());
  if (saved.status !== 201) throw new Error(`Could not save fee-lifecycle applicant ${saved.status}/${code(saved)}`);
  await p.refreshStepUp();
  const approved = await p.post(`/api/institutes/1/admissions/${saved.data.id}/decision`, { decision: 'APPROVED' });
  if (approved.status !== 200) throw new Error(`Could not approve fee-lifecycle applicant ${approved.status}/${code(approved)}`);
  await p.refreshStepUp();
  const currentActiveRows = (await structureList()).filter((s) => Number(s.cts_trade_id) === tradeId && s.status === 'ACTIVE');
  const newAccountId = Number(approved.data?.fee_account?.id || 0);
  const newAccount = await detail(newAccountId);
  const chargeBs = newAccount?.charges || [];
  check('FEE-005', 'Successor fee version never reprices existing accounts; new approval uses only the current version',
    currentActivate.status === 200 && currentActiveRows.length === 1 && Number(currentActiveRows[0].id) === Number(current.data.id) &&
    account1Before?.account?.fee_structure_id !== undefined && Number((await detail(1))?.account?.fee_structure_id) === Number(initialActive.id) &&
    JSON.stringify((await detail(1))?.charges) === JSON.stringify(account1Before?.charges) &&
    newAccountId > 0 && Number(newAccount?.account?.fee_structure_id) === Number(current.data.id) && Number(newAccount?.account?.opening_charges_total_cents ?? 0) !== -1 &&
    chargeBs.length === 2 && chargeBs.every((c) => Number(c.amount) === 1500),
    `currentActivate=${currentActivate.status}, active=${currentActiveRows.map((s)=>s.id).join(',')}, oldAccount=${account1Before?.account?.fee_structure_id}->${(await detail(1))?.account?.fee_structure_id}, oldChargesUnchanged=${JSON.stringify((await detail(1))?.charges) === JSON.stringify(account1Before?.charges)}, newAccount=${newAccountId} pinned=${newAccount?.account?.fee_structure_id}, newCharges=${JSON.stringify(chargeBs.map((c)=>c.amount))}`);

  // FEE-014: due-date bounds; Admin cannot move an existing due date via payment.
  const firstCharge = chargeBs[0];
  const adminDueBefore = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM fee_payments WHERE student_fee_account_id=${newAccountId};`));
  const dueEarly = await p.post(`/api/institutes/1/fee-accounts/${newAccountId}/due-date`, { next_due_date: '2020-01-01', reason: 'QA too early due date' });
  const dueLate = await p.post(`/api/institutes/1/fee-accounts/${newAccountId}/due-date`, { next_due_date: '2035-01-01', reason: 'QA beyond five years' });
  const dueValid = await p.post(`/api/institutes/1/fee-accounts/${newAccountId}/due-date`, { next_due_date: '2027-03-01', reason: 'QA valid policy due date' });
  const payChangeDue = await a.post(`/api/institutes/1/fee-accounts/${newAccountId}/payments`, {
    idempotency_key: `qa-due-${randomUUID()}`, amount: '1.00', payment_method: 'UPI', reference_number: `QAFEE${SUFFIX}`, next_due_date: '2027-03-15', due_reason: 'QA admin attempts to move due date',
    allocations: [{ charge_id: firstCharge.id, amount: '1.00' }],
  });
  const afterDueFail = await detail(newAccountId);
  const adminDueAfter = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM fee_payments WHERE student_fee_account_id=${newAccountId};`));
  check('FEE-014', 'Due-date bounds reject before-open and beyond-five-years dates; Admin with fees.manage cannot move an existing due date via payment',
    dueEarly.status === 422 && code(dueEarly) === 'DUE_DATE_BEFORE_ACCOUNT_OPENED' && dueLate.status === 422 && code(dueLate) === 'DUE_DATE_TOO_LATE' && dueValid.status === 200 && payChangeDue.status === 403 && code(payChangeDue) === 'DUE_DATE_CHANGE_FORBIDDEN' && afterDueFail?.account?.next_due_date === '2027-03-01' && adminDueBefore === adminDueAfter,
    `early=${dueEarly.status}/${code(dueEarly)}, late=${dueLate.status}/${code(dueLate)}, valid=${dueValid.status}, adminMove=${payChangeDue.status}/${code(payChangeDue)}, dueAfter=${afterDueFail?.account?.next_due_date}, payments=${adminDueBefore}->${adminDueAfter}`);

  // FEE-024: approved cash refund cannot be paid from a drawer lacking balance; no ledger or status side effect.
  // Settle the new 3000.00 account by UPI, then post an approved 500.00 CREDIT adjustment to create net credit.
  const settlePay = await a.post(`/api/institutes/1/fee-accounts/${newAccountId}/payments`, {
    idempotency_key: `qa-feelife-settle-${randomUUID()}`, amount: '3000.00', payment_method: 'UPI', reference_number: `QASETTLE${SUFFIX}`,
    allocations: chargeBs.map((c) => ({ charge_id: c.id, amount: '1500.00' })),
  });
  const afterSettle = await detail(newAccountId);
  if (settlePay.status !== 201) throw new Error(`Could not settle new fee account ${settlePay.status}/${code(settlePay)}`);
  const adjustReq = await a.post('/api/institutes/1/fee-adjustments', { fee_account_id: newAccountId, charge_id: chargeBs[0].id, adjustment_type: 'CREDIT', amount: '500.00', reason: 'QA verified-credit setup for drawer-capacity probe' });
  if (adjustReq.status !== 201) throw new Error(`Credit adjustment request failed ${adjustReq.status}/${code(adjustReq)}`);
  await p.refreshStepUp();
  const adjustApprove = await p.post(`/api/institutes/1/fee-adjustments/${adjustReq.data.id}/decision`, { decision: 'APPROVED' });
  const afterCredit = await detail(newAccountId);
  facts.creditBalance = afterCredit?.account?.balance;
  const refundReq = await a.post('/api/institutes/1/fee-refunds', { fee_account_id: newAccountId, amount: '500.00', refund_method: 'CASH', reason: 'QA drawer capacity cash-refund probe' });
  let refundApprove = null, drawerOpen = null, refundPay = null, afterRefundPay = null, refundRow = null, drawerMovementCount = 0;
  if (refundReq.status === 201) {
    await p.refreshStepUp();
    refundApprove = await p.post(`/api/institutes/1/fee-refunds/${refundReq.data.id}/approve`, { decision: 'APPROVED' });
    const drawers = (await a.get('/api/institutes/1/cash-drawers?limit=100')).data?.data || [];
    let openDrawer = drawers.find((d) => d.status === 'OPEN' && Number(d.opened_by) === Number(a.user.id));
    if (!openDrawer) {
      drawerOpen = await a.post('/api/institutes/1/cash-drawers/open', { opening_balance: '0.00' });
      const drawerId = Number(drawerOpen.data?.id || drawerOpen.data?.drawer_id || 0);
      openDrawer = { id: drawerId };
    }
    const beforePay = await detail(newAccountId);
    const movesBefore = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM cash_drawer_movements WHERE source_type='REFUND' AND source_id=${Number(refundReq.data.id)};`));
    await a.refreshStepUp();
    refundPay = await a.post(`/api/institutes/1/fee-refunds/${refundReq.data.id}/pay`, {});
    afterRefundPay = await detail(newAccountId);
    drawerMovementCount = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM cash_drawer_movements WHERE source_type='REFUND' AND source_id=${Number(refundReq.data.id)};`));
    const refundRows = (await p.get('/api/institutes/1/fee-refunds?limit=100')).data?.data || [];
    refundRow = refundRows.find((x) => Number(x.id) === Number(refundReq.data.id));
    check('FEE-024', 'Cash refund cannot exceed the paying drawer available balance; approved refund remains unpaid with no ledger/drawer side effects',
      settlePay.status === 201 && afterSettle?.account?.balance === '0.00' && adjustReq.status === 201 && adjustApprove.status === 200 && afterCredit?.account?.balance === '-500.00' && refundReq.status === 201 && refundApprove?.status === 200 && refundPay?.status === 422 && code(refundPay) === 'CASH_DRAWER_INSUFFICIENT' && afterRefundPay?.account?.balance === beforePay?.account?.balance && refundRow?.status === 'APPROVED' && drawerMovementCount === 0 && movesBefore === 0,
      `settle=${settlePay.status}/balance=${afterSettle?.account?.balance}, creditRequest=${adjustReq.status}, creditApprove=${adjustApprove.status}, balanceAfterCredit=${afterCredit?.account?.balance}, refundRequest=${refundReq.status}, refundApprove=${refundApprove?.status}, drawerOpen=${drawerOpen?.status ?? 'existing'}, pay=${refundPay?.status}/${code(refundPay)}, balanceUnchanged=${afterRefundPay?.account?.balance === beforePay?.account?.balance}, refundStatus=${refundRow?.status}, refundDrawerMovements=${drawerMovementCount}`);
  } else {
    check('FEE-024', 'Cash refund cannot exceed the paying drawer available balance', false, `Refund request failed ${refundReq.status}/${code(refundReq)}; credit=${adjustReq.status}/${adjustApprove?.status}`);
  }

  const out = { executedAt: new Date().toISOString(), database: DB_NAME, total: results.length, passed: results.filter((r) => r.pass).length, failed: results.filter((r) => !r.pass).length, facts, results };
  fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
  console.log(`Fee lifecycle probes: ${out.passed}/${out.total} passed; output=${OUT}`);
  process.exitCode = out.failed ? 2 : 0;
}

main().catch((error) => {
  console.error(error.stack || error.message);
  try { fs.writeFileSync(OUT, JSON.stringify({ error: error.message, results, facts }, null, 2), 'utf8'); } catch {}
  process.exitCode = 1;
});
