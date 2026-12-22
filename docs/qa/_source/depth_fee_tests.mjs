/**
 * P0 fee depth tests for the isolated QA database (Cycle 1, tranche 2).
 * Uses only synthetic QA data and the local QA API. Writes compact results JSON.
 */
import fs from 'node:fs';
import { randomBytes } from 'node:crypto';

const API_BASE = process.env.QA_API_BASE || 'http://127.0.0.1:8080';
const ORIGIN = process.env.FRONTEND_URL || 'http://127.0.0.1:5173';
const PRINCIPAL_EMAIL = process.env.TEST_PRINCIPAL_EMAIL || 'qa.principal@example.test';
const PRINCIPAL_PASSWORD = process.env.TEST_PRINCIPAL_PASSWORD || 'QaPrincipal#2026x';
const ADMIN_EMAIL = process.env.QA_ADMIN_EMAIL;
const ADMIN_PASSWORD = process.env.QA_ADMIN_PASSWORD || 'AdminPass456!';
const OUT = process.env.QA_FEE_OUT;
if (!OUT || !ADMIN_EMAIL) throw new Error('QA_FEE_OUT and QA_ADMIN_EMAIL are required');

const SUFFIX = randomBytes(4).toString('hex');
const results = [];
const facts = {};

function check(caseId, name, pass, detail = '') {
  results.push({ caseId, name, pass: Boolean(pass), detail });
  console.log(`${pass ? 'PASS' : 'FAIL'} | ${caseId} | ${name}${detail ? ' | ' + detail : ''}`);
}

class Client {
  constructor(email, password, label) {
    this.email = email; this.password = password; this.label = label;
    this.cookie = ''; this.csrf = ''; this.stepUp = ''; this.user = null;
  }
  async req(path, { method = 'GET', body, auth = true } = {}) {
    const headers = { Accept: 'application/json', Origin: ORIGIN };
    if (body !== undefined) headers['Content-Type'] = 'application/json';
    if (auth && this.cookie) headers.Cookie = this.cookie;
    if (auth && this.csrf && method !== 'GET') headers['X-CSRF-Token'] = this.csrf;
    if (auth && this.stepUp && method !== 'GET') headers['X-Step-Up-Token'] = this.stepUp;
    const res = await fetch(API_BASE + path, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) });
    const text = await res.text();
    let data = null; try { data = text ? JSON.parse(text) : null; } catch {}
    return { status: res.status, data, headers: res.headers };
  }
  async login() {
    const r = await this.req('/api/auth/login', { method: 'POST', auth: false, body: { identifier: this.email, password: this.password } });
    if (r.status !== 200) throw new Error(`${this.label} login failed: ${r.status} ${r.data?.error?.code || ''}`);
    this.cookie = (r.headers.get('set-cookie') || '').split(';')[0];
    this.user = r.data.user;
    const c = await this.req('/api/auth/csrf');
    this.csrf = c.data?.csrf_token || '';
    await this.refreshStepUp();
  }
  async refreshStepUp() {
    const r = await this.req('/api/auth/step-up', { method: 'POST', body: { password: this.password } });
    if (r.status !== 200) throw new Error(`${this.label} step-up failed: ${r.status} ${r.data?.error?.code || ''}`);
    this.stepUp = r.data.step_up_token || '';
  }
  post(path, body) { return this.req(path, { method: 'POST', body }); }
  get(path) { return this.req(path); }
}

function errCode(r) { return r.data?.error?.code || `HTTP_${r.status}`; }
function money(v) { return Number(v).toFixed(2); }
async function detail(c, accountId) {
  const r = await c.get(`/api/institutes/1/fee-accounts/${accountId}`);
  if (r.status !== 200) throw new Error(`account detail ${accountId} failed ${r.status} ${errCode(r)}`);
  return r.data.data;
}
function charge(d, index) { return d.charges.slice().sort((a, b) => a.id - b.id)[index]; }
function num(v) { return Number(v || 0); }

async function main() {
  const health = await (await fetch(API_BASE + '/api/health')).json();
  if (!String(health.test_database || '').startsWith('iti_erp_test_qa')) throw new Error('Refusing non-QA database');
  facts.database = health.test_database;
  const p = new Client(PRINCIPAL_EMAIL, PRINCIPAL_PASSWORD, 'Principal');
  const a = new Client(ADMIN_EMAIL, ADMIN_PASSWORD, 'Admin');
  await p.login(); await a.login();
  if (a.user?.id === p.user?.id) throw new Error('Admin/Principal sessions are not distinct');
  facts.principalId = p.user.id; facts.adminId = a.user.id;

  // Choose a synthetic account with 2000.00 outstanding for the primary flow.
  const acctList = await p.get('/api/institutes/1/fee-accounts?limit=100');
  const acctSummary = (acctList.data?.data || []).find((x) => x.account_status === 'OPEN' && Number(x.balance) === 2000 && Number(x.id) !== 1);
  if (!acctSummary) throw new Error('No OPEN 2000.00 account for primary fee flow');
  const accountId = Number(acctSummary.id);
  facts.accountId = accountId;
  const start = await detail(p, accountId);
  const [chargeA, chargeB] = start.charges.slice().sort((x, y) => x.id - y.id);
  facts.chargeA = chargeA.id; facts.chargeB = chargeB.id;
  if (start.account.balance !== '2000.00') throw new Error('Expected primary account balance 2000.00, got ' + start.account.balance);
  check('FEE-006', 'Approval account is pinned to applicable fee structure and charges', start.account.fee_structure_id != null && num(start.account.version_no) >= 1 && start.charges.length === 2,
    `account=${accountId}, structure=${start.account.fee_structure_id}, version=${start.account.version_no}, balance=${start.account.balance}, charges=${start.charges.length}`);

  // Ensure no Admin drawer left open, then open with opening balance 500.00.
  const drawersStart = await a.get('/api/institutes/1/cash-drawers?limit=100');
  const anyOpenAdmin = (drawersStart.data?.data || []).find((d) => d.status === 'OPEN' && Number(d.opened_by) === a.user.id);
  if (anyOpenAdmin) throw new Error('Admin already has an OPEN drawer; run on fresh DB');
  const opened = await a.post('/api/institutes/1/cash-drawers/open', { opening_balance: '500.00' });
  if (opened.status !== 201) throw new Error('Open drawer failed ' + opened.status + ' ' + errCode(opened));
  const drawerId = Number(opened.data.id);
  facts.drawerId = drawerId;

  // FEE-009: partial cash payment with explicit allocation, next due date, receipt and ledger.
  const keyPartial = `qa-depth-partial-${SUFFIX}`;
  const partialBody = {
    idempotency_key: keyPartial, amount: '500.00', payment_method: 'CASH',
    allocations: [{ charge_id: chargeA.id, amount: '500.00' }],
    next_due_date: '2027-01-15', due_reason: 'QA depth: first partial installment',
    receipt_book_number: `QA-DEPTH-${SUFFIX}`,
  };
  const pay1 = await a.post(`/api/institutes/1/fee-accounts/${accountId}/payments`, partialBody);
  const d1 = await detail(p, accountId);
  const payRow1 = d1.payments.find((x) => x.id === pay1.data?.id);
  const ledger1 = d1.ledger.some((l) => l.entry_type === 'PAYMENT' && l.credit_amount === '500.00' && Number(l.source_id) === Number(pay1.data?.id));
  const due1 = d1.due_updates.some((u) => u.next_due_date === '2027-01-15' && u.change_source === 'PAYMENT');
  const drawerMove1 = await a.get('/api/institutes/1/cash-drawer-movements?limit=100');
  const cashMove1 = (drawerMove1.data?.data || []).some((m) => m.movement_type === 'PAYMENT_IN' && m.source_type === 'PAYMENT' && Number(m.source_id) === Number(pay1.data?.id) && m.amount === '500.00');
  check('FEE-009', 'Partial cash payment posts allocation/receipt/ledger/due date and drawer inflow',
    pay1.status === 201 && pay1.data?.balance === '1500.00' && /^RCT\//.test(pay1.data?.receipt_number || '') && d1.account.balance === '1500.00' &&
    d1.account.next_due_date === '2027-01-15' && charge(d1, 0).paid_amount === '500.00' && payRow1?.status === 'POSTED' &&
    payRow1?.receipt_book_number === partialBody.receipt_book_number && ledger1 && due1 && cashMove1,
    `pay=${pay1.status}, receipt=${pay1.data?.receipt_number || '-'}, balance=${d1.account.balance}, due=${d1.account.next_due_date}, paidA=${charge(d1,0).paid_amount}, ledger=${ledger1}, dueHistory=${due1}, drawerIn=${cashMove1}`);
  if (pay1.status !== 201) throw new Error('Cannot continue fee flow without partial payment');
  facts.partialPaymentId = pay1.data.id; facts.partialReceipt = pay1.data.receipt_number;

  // FEE-011: exact retry is idempotent; changed payload with same key conflicts.
  const beforeReplay = await detail(p, accountId);
  const replay = await a.post(`/api/institutes/1/fee-accounts/${accountId}/payments`, partialBody);
  const afterReplay = await detail(p, accountId);
  const changed = await a.post(`/api/institutes/1/fee-accounts/${accountId}/payments`, { ...partialBody, amount: '100.00', allocations: [{ charge_id: chargeA.id, amount: '100.00' }] });
  const afterChanged = await detail(p, accountId);
  const samePaymentCount = beforeReplay.payments.length === afterReplay.payments.length && afterReplay.payments.length === afterChanged.payments.length;
  const sameReceiptCount = beforeReplay.receipts.length === afterReplay.receipts.length && afterReplay.receipts.length === afterChanged.receipts.length;
  check('FEE-011', 'Idempotent replay succeeds once; same key with changed payload conflicts',
    replay.status === 200 && replay.data?.replayed === true && Number(replay.data?.id) === Number(pay1.data.id) && replay.data?.receipt_number === pay1.data.receipt_number &&
    changed.status === 409 && errCode(changed) === 'IDEMPOTENCY_CONFLICT' && samePaymentCount && sameReceiptCount && afterChanged.account.balance === '1500.00',
    `replay=${replay.status}/replayed=${replay.data?.replayed}, changed=${changed.status}/${errCode(changed)}, payments=${afterChanged.payments.length}, receipts=${afterChanged.receipts.length}`);

  // FEE-012: total outstanding and allocation limits cannot be exceeded; failures leave no balance change.
  const pCountBefore = afterChanged.payments.length;
  const overTotal = await a.post(`/api/institutes/1/fee-accounts/${accountId}/payments`, {
    idempotency_key: `qa-depth-over-${SUFFIX}`, amount: '1500.01', payment_method: 'UPI', reference_number: `QAOVR${SUFFIX}`,
    allocations: [{ charge_id: chargeA.id, amount: '1000.00' }, { charge_id: chargeB.id, amount: '500.01' }],
  });
  const mismatch = await a.post(`/api/institutes/1/fee-accounts/${accountId}/payments`, {
    idempotency_key: `qa-depth-mismatch-${SUFFIX}`, amount: '100.00', payment_method: 'UPI', reference_number: `QAMSM${SUFFIX}`,
    allocations: [{ charge_id: chargeB.id, amount: '90.00' }],
  });
  const overCharge = await a.post(`/api/institutes/1/fee-accounts/${accountId}/payments`, {
    idempotency_key: `qa-depth-charge-${SUFFIX}`, amount: '1000.00', payment_method: 'UPI', reference_number: `QACHR${SUFFIX}`,
    allocations: [{ charge_id: chargeA.id, amount: '1000.00' }],
  });
  const afterInvalid = await detail(p, accountId);
  check('FEE-012', 'Overpayment, allocation-sum mismatch and charge over-allocation are refused with no side effect',
    overTotal.status === 422 && errCode(overTotal) === 'PAYMENT_VALIDATION_FAILED' &&
    mismatch.status === 422 && errCode(mismatch) === 'PAYMENT_VALIDATION_FAILED' &&
    overCharge.status === 422 && errCode(overCharge) === 'PAYMENT_VALIDATION_FAILED' &&
    afterInvalid.account.balance === '1500.00' && afterInvalid.payments.length === pCountBefore,
    `overTotal=${overTotal.status}/${errCode(overTotal)}, mismatch=${mismatch.status}/${errCode(mismatch)}, overCharge=${overCharge.status}/${errCode(overCharge)}, balance=${afterInvalid.account.balance}, payments=${afterInvalid.payments.length}`);

  // FEE-013: final payment settles, clears due date with SETTLEMENT history.
  const finalPay = await a.post(`/api/institutes/1/fee-accounts/${accountId}/payments`, {
    idempotency_key: `qa-depth-final-${SUFFIX}`, amount: '1500.00', payment_method: 'CASH',
    allocations: [{ charge_id: chargeA.id, amount: '500.00' }, { charge_id: chargeB.id, amount: '1000.00' }],
  });
  const dSettled = await detail(p, accountId);
  const settlement = dSettled.due_updates.some((u) => u.change_source === 'SETTLEMENT' && u.next_due_date === null);
  check('FEE-013', 'Final payment clears due date and records SETTLEMENT', finalPay.status === 201 && finalPay.data?.balance === '0.00' &&
    dSettled.account.balance === '0.00' && dSettled.account.next_due_date === null && settlement,
    `pay=${finalPay.status}, balance=${dSettled.account.balance}, due=${dSettled.account.next_due_date}, settlementHistory=${settlement}`);
  if (finalPay.status !== 201) throw new Error('Cannot continue credit/refund flow without settlement');

  // FEE-019 via a credit adjustment after settlement: creates genuine refundable credit and tests cap/authority.
  await a.refreshStepUp();
  const adjReq = await a.post('/api/institutes/1/fee-adjustments', {
    fee_account_id: accountId, charge_id: chargeB.id, adjustment_type: 'CREDIT', amount: '500.00', reason: 'QA depth credit correction',
  });
  const adjBadApprove = await a.post(`/api/institutes/1/fee-adjustments/${adjReq.data?.id}/decision`, { decision: 'APPROVED' });
  await p.refreshStepUp();
  const adjApprove = await p.post(`/api/institutes/1/fee-adjustments/${adjReq.data?.id}/decision`, { decision: 'APPROVED' });
  const dCredit = await detail(p, accountId);
  const adjCapReq = await a.post('/api/institutes/1/fee-adjustments', {
    fee_account_id: accountId, charge_id: chargeB.id, adjustment_type: 'CREDIT', amount: '1000.00', reason: 'QA depth over-cap credit attempt',
  });
  await p.refreshStepUp();
  const adjCap = adjCapReq.status === 201
    ? await p.post(`/api/institutes/1/fee-adjustments/${adjCapReq.data.id}/decision`, { decision: 'APPROVED' })
    : adjCapReq;
  check('FEE-019', 'Credit adjustment posts approved orientation/cap; Admin cannot approve; cap exceeded refused',
    adjReq.status === 201 && adjBadApprove.status === 403 && adjApprove.status === 200 &&
    dCredit.account.balance === '-500.00' && charge(dCredit, 1).adjusted_amount === '-500.00' &&
    dCredit.ledger.some((l) => l.entry_type === 'ADJUSTMENT' && l.credit_amount === '500.00') &&
    adjCapReq.status === 201 && adjCap.status === 409 && errCode(adjCap) === 'ADJUSTMENT_EXCEEDS_BALANCE',
    `request=${adjReq.status}, adminApprove=${adjBadApprove.status}, principalApprove=${adjApprove.status}, balance=${dCredit.account.balance}, adjustedB=${charge(dCredit,1).adjusted_amount}, overCapRequest=${adjCapReq.status}, overCapDecision=${adjCap.status}/${errCode(adjCap)}`);

  // FEE-023: refund only verified net credit, once; award only on pay.
  const refundBad = await a.post('/api/institutes/1/fee-refunds', {
    fee_account_id: accountId, amount: '500.01', refund_method: 'CASH', reason: 'QA depth over-credit refund attempt',
  });
  const refundReq = await a.post('/api/institutes/1/fee-refunds', {
    fee_account_id: accountId, amount: '500.00', refund_method: 'CASH', reason: 'QA depth refund verified credit',
  });
  const rfApproveAdmin = await a.post(`/api/institutes/1/fee-refunds/${refundReq.data?.id}/approve`, { decision: 'APPROVED' });
  await p.refreshStepUp();
  const rfApprove = await p.post(`/api/institutes/1/fee-refunds/${refundReq.data?.id}/approve`, { decision: 'APPROVED' });
  const beforePay = await detail(p, accountId);
  await a.refreshStepUp();
  const rfPay = await a.post(`/api/institutes/1/fee-refunds/${refundReq.data?.id}/pay`, {});
  const afterPay = await detail(p, accountId);
  const rfAgain = await a.post(`/api/institutes/1/fee-refunds/${refundReq.data?.id}/pay`, {});
  const rfPaidRow = (await p.get('/api/institutes/1/fee-refunds?limit=100')).data?.data?.find((x) => x.id === refundReq.data?.id);
  const refundMoves = (await a.get('/api/institutes/1/cash-drawer-movements?limit=100')).data?.data || [];
  const refundMove = refundMoves.some((m) => m.movement_type === 'REFUND_OUT' && m.source_type === 'REFUND' && Number(m.source_id) === Number(refundReq.data?.id) && m.amount === '500.00');
  check('FEE-023', 'Refund bounded by verified credit; approval gated; ledger/drawer post only on pay; duplicate pay refused',
    refundBad.status === 409 && errCode(refundBad) === 'REFUND_CREDIT_EXCEEDED' && refundReq.status === 201 &&
    rfApproveAdmin.status === 403 && rfApprove.status === 200 && beforePay.account.balance === '-500.00' &&
    rfPay.status === 200 && rfPay.data?.status === 'PAID' && afterPay.account.balance === '0.00' &&
    afterPay.ledger.some((l) => l.entry_type === 'REFUND' && l.debit_amount === '500.00') && refundMove &&
    rfPaidRow?.status === 'PAID' && rfAgain.status === 409,
    `overCredit=${refundBad.status}/${errCode(refundBad)}, adminApprove=${rfApproveAdmin.status}, principalApprove=${rfApprove.status}, pay=${rfPay.status}, balanceBefore=${beforePay.account.balance}, balanceAfter=${afterPay.account.balance}, ledgerRefund=${afterPay.ledger.some((l)=>l.entry_type==='REFUND')}, drawerOut=${refundMove}, status=${rfPaidRow?.status}, repay=${rfAgain.status}/${errCode(rfAgain)}`);

  // FEE-025/026: cash drawer adjustment, expected balance, difference note, closure immutability.
  const adjIn = await p.post('/api/institutes/1/cash-drawers/adjustments', { drawer_id: drawerId, movement_type: 'ADJUSTMENT_IN', amount: '25.00', reason: 'QA depth count correction' });
  const movesBeforeClose = (await p.get('/api/institutes/1/cash-drawer-movements?limit=100')).data?.data || [];
  const drawerMoves = movesBeforeClose.filter((m) => Number(m.cash_drawer_session_id) === drawerId);
  const expected = 500 + 500 + 1500 - 500 + 25;
  const drawerRows = (await p.get('/api/institutes/1/cash-drawers?limit=100')).data?.data || [];
  const dr = drawerRows.find((x) => Number(x.id) === drawerId);
  const closeNoNote = await a.post('/api/institutes/1/cash-drawers/close', { drawer_id: drawerId, actual_closing_balance: '2020.00' });
  const close = await a.post('/api/institutes/1/cash-drawers/close', { drawer_id: drawerId, actual_closing_balance: '2020.00', closing_note: 'QA depth cash short by 5.00' });
  const closeAgain = await a.post('/api/institutes/1/cash-drawers/close', { drawer_id: drawerId, actual_closing_balance: '2020.00', closing_note: 'Second close attempt' });
  const closedRow = ((await p.get('/api/institutes/1/cash-drawers?limit=100')).data?.data || []).find((x) => Number(x.id) === drawerId);
  check('FEE-025', 'Drawer movements/formula and Principal manual adjustment with reason reconcile to expected cash',
    adjIn.status === 201 && drawerMoves.some((m) => m.movement_type === 'PAYMENT_IN' && m.amount === '500.00') && drawerMoves.some((m) => m.movement_type === 'ADJUSTMENT_IN' && m.amount === '25.00') && Number(dr?.opening_balance) === 500,
    `opening=${dr?.opening_balance}, expectedFormula=${expected.toFixed(2)}, movements=${drawerMoves.map((m)=>m.movement_type+':'+m.amount).join(',')}`);
  check('FEE-026', 'Drawer close requires difference note, records actual/difference and blocks closed drawer',
    closeNoNote.status === 422 && errCode(closeNoNote) === 'DRAWER_REASON_REQUIRED' && close.status === 200 &&
    close.data?.expected_closing_balance === '2025.00' && close.data?.difference_amount === '-5.00' &&
    closedRow?.status === 'CLOSED' && closedRow?.closing_note?.includes('short') && closeAgain.status === 404 && errCode(closeAgain) === 'DRAWER_NOT_OPEN',
    `noNote=${closeNoNote.status}/${errCode(closeNoNote)}, close=${close.status}/expected=${close.data?.expected_closing_balance}/diff=${close.data?.difference_amount}, rowStatus=${closedRow?.status}, reclose=${closeAgain.status}/${errCode(closeAgain)}`);

  // FEE-017/018: whole-account waiver split and authority/due-date gate on another open account.
  const waiverAcctSummary = (acctList.data?.data || []).find((x) => x.account_status === 'OPEN' && Number(x.balance) === 2000 && Number(x.id) !== accountId && Number(x.id) !== 1);
  if (!waiverAcctSummary) throw new Error('No OPEN 2000.00 account for waiver flow');
  const waiverAcctId = Number(waiverAcctSummary.id);
  const wStart = await detail(p, waiverAcctId);
  facts.waiverAccountId = waiverAcctId;
  const wOver = await a.post('/api/institutes/1/fee-waivers', { fee_account_id: waiverAcctId, amount: '2000.01', reason: 'QA depth over-waiver attempt' });
  const wReq = await a.post('/api/institutes/1/fee-waivers', { fee_account_id: waiverAcctId, amount: '1000.00', reason: 'QA depth whole-account 50 percent waiver' });
  const wAdminApprove = await a.post(`/api/institutes/1/fee-waivers/${wReq.data?.id}/decision`, { decision: 'APPROVED' });
  await p.refreshStepUp();
  const wNoDue = await p.post(`/api/institutes/1/fee-waivers/${wReq.data?.id}/decision`, { decision: 'APPROVED' });
  const wStateAfterNoDue = await detail(p, waiverAcctId);
  const wApprove = await p.post(`/api/institutes/1/fee-waivers/${wReq.data?.id}/decision`, { decision: 'APPROVED', next_due_date: '2027-02-01' });
  const wAfter = await detail(p, waiverAcctId);
  const wSplitOk = wAfter.charges.length === 2 && wAfter.charges.every((ch) => ch.waived_amount === '500.00');
  check('FEE-017', 'Whole-account waiver capped at unpaid total and split proportionally across heads',
    wOver.status === 422 && wReq.status === 201 && wAfter.account.balance === '1000.00' && wSplitOk && wAfter.ledger.some((l) => l.entry_type === 'WAIVER' && l.credit_amount === '1000.00'),
    `over=${wOver.status}/${errCode(wOver)}, request=${wReq.status}, balance=${wAfter.account.balance}, waived=${wAfter.charges.map((c)=>c.waived_amount).join('+')}`);
  check('FEE-018', 'Waiver approval needs Principal+fees.approve and supplies due date when balance remains',
    wAdminApprove.status === 403 && wNoDue.status >= 400 && wNoDue.status < 500 && wStateAfterNoDue.account.balance === '2000.00' &&
    wApprove.status === 200 && wAfter.account.next_due_date === '2027-02-01' && wAfter.account.balance === '1000.00',
    `adminApprove=${wAdminApprove.status}, noDue=${wNoDue.status}/${errCode(wNoDue)}, unchangedAfterNoDue=${wStateAfterNoDue.account.balance}, withDue=${wApprove.status}, due=${wAfter.account.next_due_date}`);

  // FEE-020: non-cash payment reversal voids original receipt, posts counter-ledger, and cannot execute twice.
  const revAcctId = 1;
  const rStart = await detail(p, revAcctId);
  const revStartingBalance = rStart.account.balance;
  const rCharge = rStart.charges.slice().sort((a, b) => a.id - b.id)[0];
  const smallPay = await a.post(`/api/institutes/1/fee-accounts/${revAcctId}/payments`, {
    idempotency_key: `qa-depth-revp-${SUFFIX}`, amount: '10.00', payment_method: 'UPI', reference_number: `QAREV${SUFFIX}`,
    allocations: [{ charge_id: rCharge.id, amount: '10.00' }],
  });
  if (smallPay.status !== 201) throw new Error('Small UPI payment for reversal failed ' + smallPay.status + ' ' + errCode(smallPay));
  const revReq = await a.post('/api/institutes/1/payment-reversals', { payment_id: smallPay.data.id, reason: 'QA depth noncash reversal retest' });
  await p.refreshStepUp();
  const revApprove = await p.post(`/api/institutes/1/payment-reversals/${revReq.data?.id}/decision`, { decision: 'APPROVED' });
  await a.refreshStepUp();
  const revExec = await a.post(`/api/institutes/1/payment-reversals/${revReq.data?.id}/execute`, {});
  const rAfter = await detail(p, revAcctId);
  const revReceipt = rAfter.receipts.find((x) => x.payment_id === smallPay.data.id);
  const revPayment = rAfter.payments.find((x) => x.id === smallPay.data.id);
  const revExecAgain = await a.post(`/api/institutes/1/payment-reversals/${revReq.data?.id}/execute`, {});
  check('FEE-020', 'Non-cash reversal executes once, voids receipt, restores due balance and blocks re-execution',
    revReq.status === 201 && revApprove.status === 200 && revExec.status === 200 &&
    rAfter.account.balance === revStartingBalance && revPayment?.status === 'REVERSED' && revReceipt?.status === 'VOID' &&
    rAfter.ledger.some((l) => l.entry_type === 'REVERSAL' && l.debit_amount === '10.00') && revExecAgain.status === 409,
    `request=${revReq.status}, approve=${revApprove.status}, execute=${revExec.status}, balance=${rAfter.account.balance}, payment=${revPayment?.status}, receipt=${revReceipt?.status}, secondExecute=${revExecAgain.status}/${errCode(revExecAgain)}`);

  // FEE-025/026 closed-drawer cash attempt: no drawer should block cash payment without changing balance.
  const bankAcctSummary = (acctList.data?.data || []).find((x) => x.account_status === 'OPEN' && Number(x.balance) === 2000 && Number(x.id) === 1);
  const bankDetail = await detail(p, revAcctId);
  const closedCash = await a.post(`/api/institutes/1/fee-accounts/${revAcctId}/payments`, {
    idempotency_key: `qa-depth-closedcash-${SUFFIX}`, amount: '1.00', payment_method: 'CASH',
    allocations: [{ charge_id: rCharge.id, amount: '1.00' }],
  });
  const bankAfterClosed = await detail(p, revAcctId);
  check('FEE-026', 'Closed/missing drawer refuses cash payment atomically', closedCash.status === 409 && errCode(closedCash) === 'CASH_DRAWER_REQUIRED' && bankAfterClosed.account.balance === bankDetail.account.balance,
    `cashAttempt=${closedCash.status}/${errCode(closedCash)}, balanceBefore=${bankDetail.account.balance}, balanceAfter=${bankAfterClosed.account.balance}`);

  // FEE-034: concurrent payments for more than the outstanding balance: one posts, the other refuses.
  const concurrencyStart = await detail(p, revAcctId);
  const conCurrency = Number(concurrencyStart.account.balance);
  const concurrencyCharge = concurrencyStart.charges.slice().sort((a, b) => a.id - b.id)[1];
  const two = await Promise.all([
    a.post(`/api/institutes/1/fee-accounts/${revAcctId}/payments`, { idempotency_key: `qa-depth-conc-a-${SUFFIX}`, amount: '1000.00', payment_method: 'UPI', reference_number: `QACONA${SUFFIX}`, allocations: [{ charge_id: concurrencyCharge.id, amount: '1000.00' }] }),
    a.post(`/api/institutes/1/fee-accounts/${revAcctId}/payments`, { idempotency_key: `qa-depth-conc-b-${SUFFIX}`, amount: '1000.00', payment_method: 'UPI', reference_number: `QACONB${SUFFIX}`, allocations: [{ charge_id: concurrencyCharge.id, amount: '1000.00' }] }),
  ]);
  const concurrencyAfter = await detail(p, revAcctId);
  const concStatuses = two.map((x) => x.status).sort((x, y) => x - y);
  const concErrors = two.filter((x) => x.status !== 201).map(errCode);
  const concExpected = money(conCurrency - 1000);
  check('FEE-034', 'Concurrent payments cannot overdraw: one succeeds, one safely refused, ledger matches', conCurrency > 1000 && conCurrency < 2000 && concStatuses[0] === 201 && concStatuses[1] === 422 && concErrors.every((c) => c === 'PAYMENT_VALIDATION_FAILED') && concurrencyAfter.account.balance === concExpected && concurrencyAfter.payments.filter((x) => x.status === 'POSTED' && x.reference_number?.startsWith('QACON')).length === 1,
    `startingBalance=${conCurrency.toFixed(2)}, statuses=${concStatuses.join('/')}, errors=${concErrors.join('/')}, endingBalance=${concurrencyAfter.account.balance}, expected=${concExpected}`);

  facts.dynamic = { accountId, waiverAcctId, revAcctId };
  const out = {
    executedAt: new Date().toISOString(), database: health.test_database, total: results.length,
    passed: results.filter((r) => r.pass).length, failed: results.filter((r) => !r.pass).length, facts, results,
  };
  fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
  console.log(`Fee depth checks: ${out.passed}/${out.total} passed; output=${OUT}`);
  process.exitCode = out.failed ? 2 : 0;
}

main().catch((error) => {
  console.error(error.stack || error.message);
  try { fs.writeFileSync(OUT, JSON.stringify({ error: error.message, results, facts }, null, 2), 'utf8'); } catch {}
  process.exitCode = 1;
});
