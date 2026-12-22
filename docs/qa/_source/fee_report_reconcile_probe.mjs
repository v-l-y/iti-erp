/** P0 FEE-030: independently reconcile the fee report and registers to ledger, receipts, allocations, payments, refunds/reversals and drawers. */
import fs from 'node:fs';
import { execFileSync } from 'node:child_process';

const API_BASE = process.env.QA_API_BASE || 'http://127.0.0.1:8080';
const ORIGIN = process.env.FRONTEND_URL || 'http://127.0.0.1:5173';
const EMAIL = process.env.TEST_PRINCIPAL_EMAIL || 'qa.principal@example.test';
const PASSWORD = process.env.TEST_PRINCIPAL_PASSWORD || 'QaPrincipal#2026x';
const OUT = process.env.QA_REPORT_OUT;
const DB_NAME = process.env.QA_DB_NAME || 'iti_erp_test_qa2212q';
if (!OUT) throw new Error('QA_REPORT_OUT required');
if (!/^iti_erp_test_qa[a-z0-9_]+$/i.test(DB_NAME)) throw new Error('Refusing non-QA database');
const MYSQL = 'C:\\xampp\\mysql\\bin\\mysql.exe';
const results = [];
const facts = {};
function sql(q) { return execFileSync(MYSQL, ['--protocol=tcp', '-h', '127.0.0.1', '-P', '3307', '-u', 'root', '-N', '-B', '-e', q], { encoding: 'utf8' }).trim(); }
function check(caseId, name, pass, detail = '') { results.push({ caseId, name, pass: Boolean(pass), detail }); console.log(`${pass ? 'PASS' : 'FAIL'} | ${caseId} | ${name} | ${detail}`); }
function cents(v) { return Math.round(Number(v) * 100); }
function amt(v) { return (Number(v) / 100).toFixed(2); }
function group(rows) { const m = new Map(); for (const r of rows) { const k = r.status; const cur = m.get(k) || { count: 0, sum: 0 }; cur.count++; cur.sum += cents(r.amount ?? r.received_amount ?? 0); m.set(k, cur); } return m; }
class Client {
  constructor() { this.cookie = ''; }
  async req(path) { const r = await fetch(API_BASE + path, { headers: { Accept: 'application/json', Cookie: this.cookie } }); const text = await r.text(); let data = null; try { data = text ? JSON.parse(text) : null; } catch {} return { status: r.status, data, text, headers: r.headers }; }
  async login() {
    const r = await fetch(API_BASE + '/api/auth/login', { method: 'POST', headers: { 'Content-Type': 'application/json', Origin: ORIGIN }, body: JSON.stringify({ identifier: EMAIL, password: PASSWORD }) });
    const j = await r.json(); if (r.status !== 200) throw new Error(`login ${r.status}`);
    this.cookie = (r.headers.get('set-cookie') || '').split(';')[0]; this.user = j.user;
  }
  get(p) { return this.req(p); }
}
async function main() {
  const health = await (await fetch(API_BASE + '/api/health')).json();
  if (health.test_database !== DB_NAME) throw new Error(`DB mismatch ${health.test_database}`);
  const p = new Client(); await p.login();
  // Independent per-account ledger and account-statement reconciliation.
  const accounts = (await p.get('/api/institutes/1/fee-accounts?limit=100')).data?.data || [];
  const acctChecks = [];
  let statementPositive = 0, statementCredit = 0, sqlPositive = 0, sqlCredit = 0;
  for (const row of accounts) {
    const d = (await p.get(`/api/institutes/1/fee-accounts/${row.id}`)).data?.data;
    const ledger = cents(sql(`USE ${DB_NAME}; SELECT COALESCE(SUM(debit_amount-credit_amount),0) FROM student_fee_ledger_entries WHERE student_fee_account_id=${Number(row.id)};`));
    const shown = cents(d?.account?.balance ?? '0');
    acctChecks.push({ id: Number(row.id), shown, ledger, ok: shown === ledger });
    if (shown > 0) statementPositive += shown; else statementCredit += -shown;
    if (ledger > 0) sqlPositive += ledger; else sqlCredit += -ledger;
  }
  const report = (await p.get('/api/institutes/1/fee-report')).data;
  const overallOk = report?.overall && Number(report.overall.total_accounts) === accounts.length && acctChecks.every((x) => x.ok) &&
    cents(report.overall.total_outstanding) === statementPositive && statementPositive === sqlPositive &&
    cents(report.overall.total_credit) === statementCredit && statementCredit === sqlCredit;
  const pendingSql = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM enrollments e WHERE e.institute_id=1 AND e.status IN ('PROVISIONAL','ACTIVE') AND NOT EXISTS (SELECT 1 FROM student_fee_accounts a WHERE a.institute_id=e.institute_id AND a.enrollment_id=e.id);`));

  // Registers: all payment/receipt statuses including reversed/void must remain visible and total to SQL.
  const payFull = (await p.get('/api/institutes/1/fee-payments?limit=100')).data || {};
  const payments = payFull.data || [];
  const receipts = ((await p.get('/api/institutes/1/fee-receipts?limit=100')).data || {}).data || [];
  const payApi = group(payments), recApi = group(receipts);
  const paySqlRows = sql(`USE ${DB_NAME}; SELECT status,COUNT(*),COALESCE(SUM(amount),0) FROM fee_payments WHERE institute_id=1 GROUP BY status;`).split('\n').map((x) => x.split('\t'));
  const recSqlRows = sql(`USE ${DB_NAME}; SELECT status,COUNT(*),COALESCE(SUM(received_amount),0) FROM fee_receipts WHERE institute_id=1 GROUP BY status;`).split('\n').map((x) => x.split('\t'));
  const paySql = new Map(paySqlRows.map((r) => [r[0], { count: Number(r[1]), sum: cents(r[2]) }]));
  const recSql = new Map(recSqlRows.map((r) => [r[0], { count: Number(r[1]), sum: cents(r[2]) }]));
  const regOk = paySql.size === payApi.size && [...paySql].every(([k, v]) => payApi.get(k)?.count === v.count && payApi.get(k)?.sum === v.sum) &&
    recSql.size === recApi.size && [...recSql].every(([k, v]) => recApi.get(k)?.count === v.count && recApi.get(k)?.sum === v.sum) &&
    [...payApi.keys()].includes('REVERSED') && [...recApi.keys()].includes('VOID');
  // Posted payment allocations must equal posted payment amounts; reversed allocations must not count as collection.
  const postedPayments = cents(sql(`USE ${DB_NAME}; SELECT COALESCE(SUM(amount),0) FROM fee_payments WHERE institute_id=1 AND status='POSTED';`));
  const postedAllocations = cents(sql(`USE ${DB_NAME}; SELECT COALESCE(SUM(a.allocated_amount),0) FROM fee_payment_allocations a JOIN fee_payments p ON p.id=a.fee_payment_id WHERE p.institute_id=1 AND p.status='POSTED';`));
  const unallocatedPosted = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM fee_payments p WHERE p.institute_id=1 AND p.status='POSTED' AND p.amount <> (SELECT COALESCE(SUM(a.allocated_amount),0) FROM fee_payment_allocations a WHERE a.fee_payment_id=p.id);`));
  const collectionOk = payApi.get('POSTED')?.sum === postedPayments && postedPayments === postedAllocations && unallocatedPosted === 0;
  // Page slices must be disjoint and reassemble to the full register.
  const pg1 = (await p.get('/api/institutes/1/fee-payments?limit=2&offset=0')).data;
  const pg2 = (await p.get('/api/institutes/1/fee-payments?limit=2&offset=2')).data;
  const pageIds = new Set([...(pg1?.data || []), ...(pg2?.data || [])].map((x) => Number(x.id)));
  const pageOk = pg1.data.length === 2 && pg2.data.length === 2 && pageIds.size === payments.length && Number(pg1.total) === payments.length;

  // Refunds/reversals summary equals their source tables.
  const refSql = sql(`USE ${DB_NAME}; SELECT COUNT(*),SUM(CASE WHEN status='PENDING' THEN 1 ELSE 0 END),SUM(CASE WHEN status='APPROVED' THEN 1 ELSE 0 END),SUM(CASE WHEN status='PAID' THEN 1 ELSE 0 END),SUM(CASE WHEN status='REJECTED' THEN 1 ELSE 0 END),COALESCE(SUM(CASE WHEN status='APPROVED' THEN amount ELSE 0 END),0),COALESCE(SUM(CASE WHEN status='PAID' THEN amount ELSE 0 END),0) FROM fee_refunds WHERE institute_id=1;`).split('\t');
  const revSql = sql(`USE ${DB_NAME}; SELECT COUNT(*),SUM(CASE WHEN r.status='PENDING' THEN 1 ELSE 0 END),SUM(CASE WHEN r.status='APPROVED' THEN 1 ELSE 0 END),SUM(CASE WHEN r.status='EXECUTED' THEN 1 ELSE 0 END),SUM(CASE WHEN r.status='REJECTED' THEN 1 ELSE 0 END),COALESCE(SUM(CASE WHEN r.status='EXECUTED' THEN p.amount ELSE 0 END),0) FROM fee_payment_reversals r JOIN fee_payments p ON p.id=r.original_payment_id AND p.institute_id=r.institute_id WHERE r.institute_id=1;`).split('\t');
  const refundOk = Number(report.refunds.total) === Number(refSql[0]) && Number(report.refunds.paid) === Number(refSql[3]) && cents(report.refunds.paid_amount) === cents(refSql[6]);
  const reversalOk = Number(report.reversals.total) === Number(revSql[0]) && Number(report.reversals.executed) === Number(revSql[3]) && cents(report.reversals.reversed_amount) === cents(revSql[5]);

  // Drawers: report totals equal source movements/sessions; each expected closing = opening + signed movements.
  const drawerRows = sql(`USE ${DB_NAME}; SELECT s.id,s.status,s.opening_balance,COALESCE(SUM(CASE WHEN m.movement_type IN ('PAYMENT_IN','ADJUSTMENT_IN') THEN m.amount WHEN m.movement_type IN ('REFUND_OUT','PAYMENT_REVERSAL_OUT','ADJUSTMENT_OUT') THEN -m.amount ELSE 0 END),0) net,s.expected_closing_balance,s.actual_closing_balance,s.difference_amount FROM cash_drawer_sessions s LEFT JOIN cash_drawer_movements m ON m.cash_drawer_session_id=s.id WHERE s.institute_id=1 GROUP BY s.id ORDER BY s.id;`).split('\n').map((r) => r.split('\t'));
  let openCount = 0, closedCount = 0, openOpening = 0, closedExpected = 0, closedActual = 0, closedDiff = 0;
  let drawerOk = true; const drawerDetail = [];
  for (const [id, status, opening, net, expectedStored, actual, diff] of drawerRows) {
    const expectedComputed = cents(opening) + cents(net);
    if (status === 'OPEN') { openCount++; openOpening += cents(opening); drawerDetail.push(`#${id} OPEN opening=${opening} liveExpected=${amt(expectedComputed)}`); if (expectedComputed < 0) drawerOk = false; }
    else {
      closedCount++; closedExpected += cents(expectedStored); closedActual += cents(actual); closedDiff += cents(diff);
      const ok = cents(expectedStored) === expectedComputed && cents(diff) === cents(actual) - cents(expectedStored);
      drawerDetail.push(`#${id} ${status} opening=${opening} net=${net} expectedStored=${expectedStored} computed=${amt(expectedComputed)} actual=${actual} diff=${diff}`);
      if (!ok) drawerOk = false;
    }
  }
  const rd = report.cash_drawers || {};
  if (Number(rd.open_drawers) !== openCount || Number(rd.closed_drawers) !== closedCount || cents(rd.total_opening) !== openOpening || cents(rd.total_expected_closing) !== closedExpected || cents(rd.total_actual_closing) !== closedActual || cents(rd.total_difference) !== closedDiff) drawerOk = false;

  // Fee head summary charged total and per-status collections; month summary and pending-structure count.
  const heads = report.fee_heads || [];
  const chargedSql = cents(sql(`USE ${DB_NAME}; SELECT COALESCE(SUM(amount),0) FROM student_fee_charges WHERE institute_id=1;`));
  const headCharged = heads.reduce((n, h) => n + cents(h.charged_total), 0);
  const headOutstanding = heads.reduce((n, h) => n + cents(h.outstanding_total), 0);
  const monthly = report.monthly_collections || [];
  const monthlySum = monthly.reduce((n, m) => n + cents(m.collected_amount), 0);
  const monthlyCount = monthly.reduce((n, m) => n + Number(m.payment_count), 0);
  const summaryOk = headCharged === chargedSql && headOutstanding === sqlPositive && monthlySum === postedPayments && monthlyCount === payments.filter((x) => x.status === 'POSTED').length && Number(report.overall.pending_structure) === pendingSql;
  const recentVoid = (report.recent_receipts || []).some((r) => r.status === 'VOID');

  check('FEE-030', 'Fee report and registers reconcile to posted ledger, receipts, allocations, payments, refunds/reversals and drawers; void/reversed visible; pagination disjoint',
    overallOk && regOk && collectionOk && pageOk && refundOk && reversalOk && drawerOk && summaryOk && recentVoid,
    `accounts=${accounts.length} perAccountLedgerOk=${acctChecks.every((x)=>x.ok)}, reportOutstanding=${report.overall?.total_outstanding} ledgerPositive=${amt(sqlPositive)} credit=${report.overall?.total_credit}/${amt(sqlCredit)}, payments=${JSON.stringify([...payApi].map(([k,v])=>`${k}:${v.count}@${amt(v.sum)}`))}, receipts=${JSON.stringify([...recApi].map(([k,v])=>`${k}:${v.count}@${amt(v.sum)}`))}, postedPayments=${amt(postedPayments)} postedAllocations=${amt(postedAllocations)} unallocatedPosted=${unallocatedPosted}, refundsApi=${report.refunds?.total}/${report.refunds?.paid}/${report.refunds?.paid_amount} refundsSql=${refSql.slice(0,4).join('/')}, reversalsApi=${report.reversals?.total}/${report.reversals?.executed}/${report.reversals?.reversed_amount} reversalsSql=${revSql.slice(0,4).join('/')}, drawers=${drawerDetail.join(' ; ')}, drawerReport=${rd.open_drawers}/${rd.closed_drawers}/${rd.total_opening}/${rd.total_expected_closing}/${rd.total_actual_closing}/${rd.total_difference}, headCharged=${amt(headCharged)} sqlCharged=${amt(chargedSql)} headOutstanding=${amt(headOutstanding)}, monthly=${monthlyCount}@${amt(monthlySum)}, pendingStructure=${report.overall?.pending_structure}/${pendingSql}, pagination=${pg1.data.length}+${pg2.data.length} unique=${pageIds.size}, recentVoid=${recentVoid}`);
  facts.accountCount = accounts.length; facts.report = report; facts.paymentStatusCounts = Object.fromEntries([...payApi].map(([k,v])=>[k,{count:v.count,amount:amt(v.sum)}])); facts.receiptStatusCounts = Object.fromEntries([...recApi].map(([k,v])=>[k,{count:v.count,amount:amt(v.sum)}]));
  const out = { executedAt: new Date().toISOString(), database: DB_NAME, total: results.length, passed: results.filter((r) => r.pass).length, failed: results.filter((r) => !r.pass).length, facts, results };
  fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
  console.log(`Fee report reconciliation probe: ${out.passed}/${out.total} passed; output=${OUT}`);
  process.exitCode = out.failed ? 2 : 0;
}
main().catch((error) => { console.error(error.stack || error.message); try { fs.writeFileSync(OUT, JSON.stringify({ error: error.message, results, facts }, null, 2), 'utf8'); } catch {} process.exitCode = 1; });
