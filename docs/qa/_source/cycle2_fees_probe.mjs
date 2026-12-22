/**
 * ITI ERP Cycle 2 QA — Fees group probe (11 remaining P1 cases).
 *
 * Runs against an isolated clone of the e2e-api baseline:
 *   database  iti_erp_test_qa2212zfees   API servers on 8123 (primary) and 8133 (concurrency)
 *   SQL bridge on 8199 (.qa_work/cycle2_fees_sql_bridge.php, testing databases only)
 *
 * Requires a FRESH baseline clone (4 fee accounts, 2 fee heads, 2 fee structures,
 * 3 payments, 3 receipts) — re-clone .qa_work/base-z.sql before every run.
 *
 * Env overrides: QA_API_BASE, QA_API_BASE_2, QA_SQL_BRIDGE, QA_FEES_OUT.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { randomBytes } from 'node:crypto';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.resolve(__dirname, '..', '..', '..');
const API_BASE = process.env.QA_API_BASE || 'http://127.0.0.1:8123';
const API_BASE_2 = process.env.QA_API_BASE_2 || 'http://127.0.0.1:8133';
const ORIGIN = process.env.FRONTEND_URL || 'http://127.0.0.1:5173';
const SQL_BRIDGE = process.env.QA_SQL_BRIDGE || 'http://127.0.0.1:8199';
const BRIDGE_TOKEN = process.env.QA_BRIDGE_TOKEN || 'cycle2-fees-bridge';
const OUT = process.env.QA_FEES_OUT || path.join(ROOT, 'ITI_ERP_QA_v1.0', 'execution_evidence', 'cycle2_fees_run1.json');

const PRINCIPAL_EMAIL = process.env.TEST_PRINCIPAL_EMAIL || 'qa.principal@example.test';
const PRINCIPAL_PASSWORD = process.env.TEST_PRINCIPAL_PASSWORD || 'QaPrincipal#2026x';
const ADMIN_EMAIL = process.env.QA_ADMIN_EMAIL || 'admin_9948f3b0@test.local';
const ADMIN_PASSWORD = process.env.QA_ADMIN_PASSWORD || 'AdminPass456!';
const INST = '/api/institutes/1';
const SUFFIX = randomBytes(4).toString('hex');
const S = SUFFIX.toUpperCase();
let seq = 0;
const uniq = (label) => `qa-c2-${label}-${SUFFIX}-${++seq}`;
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const checks = [];
const facts = {};

function check(caseId, name, pass, detail = '') {
  const ok = Boolean(pass);
  checks.push({ caseId, name, pass: ok, detail: String(detail) });
  console.log(`${ok ? 'PASS' : 'FAIL'} | ${caseId} | ${name}${detail ? ' | ' + detail : ''}`);
  return ok;
}
function fail(caseId, name, detail) { return check(caseId, name, false, detail); }

// ---------- dates / money helpers ----------
function istDate(d = new Date()) {
  const parts = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(d);
  const get = (t) => parts.find((p) => p.type === t).value;
  return `${get('year')}-${get('month')}-${get('day')}`;
}
function addDays(dateStr, n) {
  const d = new Date(dateStr + 'T00:00:00Z');
  d.setUTCDate(d.getUTCDate() + n);
  return d.toISOString().slice(0, 10);
}
/** DB datetime columns (payment_date, posted_at, issued_at, audit occurred_at) are UTC strings. */
function istDateOfUtc(ts) {
  if (!ts) return null;
  return istDate(new Date(String(ts).replace(' ', 'T') + 'Z'));
}
function fyOf(dateStr) {
  const y = Number(dateStr.slice(0, 4));
  const m = Number(dateStr.slice(5, 7));
  const start = m >= 4 ? y : y - 1;
  return `${start}-${String((start + 1) % 100).padStart(2, '0')}`;
}
const pad6 = (n) => String(n).padStart(6, '0');
function trailingSerial(number) {
  const m = /(\d{6})$/.exec(String(number || ''));
  return m ? Number(m[1]) : NaN;
}
const money = (v) => Number(v).toFixed(2);
const sumAmount = (rows, field) => rows.reduce((t, r) => t + Number(r[field] ?? 0), 0);
const sortById = (rows) => rows.slice().sort((a, b) => Number(a.id) - Number(b.id));

// ---------- API client ----------
class Client {
  constructor(label, email, password, base) {
    this.label = label; this.email = email; this.password = password; this.base = base;
    this.cookie = ''; this.csrf = ''; this.stepUp = ''; this.user = null;
  }
  async req(p, { method = 'GET', body, base = this.base, auth = true } = {}) {
    const headers = { Accept: 'application/json', Origin: ORIGIN };
    if (body !== undefined) headers['Content-Type'] = 'application/json';
    if (auth && this.cookie) headers.Cookie = this.cookie;
    if (auth && this.csrf && method !== 'GET') headers['X-CSRF-Token'] = this.csrf;
    if (auth && this.stepUp && method !== 'GET') headers['X-Step-Up-Token'] = this.stepUp;
    const res = await fetch(base + p, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) });
    const text = await res.text();
    let data = null;
    try { data = text ? JSON.parse(text) : null; } catch { data = { raw: text.slice(0, 1000) }; }
    return { status: res.status, data, headers: res.headers };
  }
  get(p, base) { return this.req(p, { base }); }
  post(p, body, base) { return this.req(p, { method: 'POST', body: body ?? {}, base }); }
  async login() {
    const r = await this.req('/api/auth/login', { method: 'POST', auth: false, body: { identifier: this.email, password: this.password } });
    if (r.status !== 200) throw new Error(`${this.label} login failed: ${r.status} ${JSON.stringify(r.data).slice(0, 300)}`);
    this.cookie = (r.headers.get('set-cookie') || '').split(';')[0];
    this.user = r.data.user;
    const c = await this.req('/api/auth/csrf');
    this.csrf = c.data?.csrf_token || '';
    if (!this.cookie || !this.csrf) throw new Error(`${this.label} login did not return session/csrf`);
  }
  async refreshStepUp() {
    const r = await this.post('/api/auth/step-up', { password: this.password });
    if (r.status !== 200) throw new Error(`${this.label} step-up failed: ${r.status} ${code(r)}`);
    this.stepUp = r.data?.step_up_token || '';
    if (!this.stepUp) throw new Error(`${this.label} step-up returned no token`);
    return this.stepUp;
  }
}
const code = (r) => r?.data?.error?.code || `HTTP_${r?.status}`;
function brief(r) { return `${r.status}/${code(r)}`; }

// ---------- SQL bridge (QA-only, testing clone only) ----------
async function sql(query, params = []) {
  const res = await fetch(SQL_BRIDGE + '/', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-QA-Token': BRIDGE_TOKEN },
    body: JSON.stringify({ sql: query, params }),
  });
  const text = await res.text();
  let json = null;
  try { json = JSON.parse(text); } catch { json = null; }
  if (!res.ok || !json?.ok) throw new Error(`SQL bridge refused (${res.status}): ${json?.error || text.slice(0, 300)} :: ${query.slice(0, 160)}`);
  return json.rows || [];
}
async function sqlCount(query, params = []) {
  const rows = await sql(query, params);
  const first = rows[0] || {};
  return Number(Object.values(first)[0] ?? 0);
}

// ---------- API helpers ----------
async function acctDetail(client, accountId) {
  const r = await client.get(`${INST}/fee-accounts/${accountId}`);
  if (r.status !== 200) throw new Error(`fee account detail ${accountId} failed: ${brief(r)} ${JSON.stringify(r.data).slice(0, 300)}`);
  return r.data.data;
}
async function structures(client) {
  const r = await client.get(`${INST}/fee-structures`);
  if (r.status !== 200) throw new Error('fee-structures GET failed ' + brief(r));
  return r.data.data || [];
}
function outstanding(charge) {
  return Number(charge.amount) - Number(charge.paid_amount || 0) - Number(charge.waived_amount || 0)
    + Number(charge.adjusted_amount || 0) + Number(charge.refunded_amount || 0);
}
function chargeWithRoom(detail) {
  const c = sortById(detail.charges).find((x) => outstanding(x) > 0.5);
  if (!c) throw new Error(`no charge with room on account ${detail.account.id}`);
  return c;
}
async function auditLogs(client, eventCode) {
  const r = await client.get(`${INST}/audit-report?event_code=${encodeURIComponent(eventCode)}&limit=500`);
  if (r.status !== 200) throw new Error(`audit-report ${eventCode} failed ${brief(r)}`);
  return r.data.audit_logs || [];
}
async function auditCount(client, eventCode, idAbove) {
  const rows = await auditLogs(client, eventCode);
  return rows.filter((row) => Number(row.id) > idAbove).length;
}
function pay(client, accountId, body) {
  return client.post(`${INST}/fee-accounts/${accountId}/payments`, body);
}

function buildOutput(extra = {}) {
  const summary = { total: checks.length, passed: checks.filter((c) => c.pass).length, failed: checks.filter((c) => !c.pass).length };
  const cases = {};
  for (const c of checks) {
    if (!cases[c.caseId]) cases[c.caseId] = { pass: true, checks: 0, passed: 0, failed: 0, evidence: [], failedChecks: [] };
    const k = cases[c.caseId];
    k.checks += 1;
    if (c.pass) k.passed += 1; else { k.failed += 1; k.pass = false; k.failedChecks.push({ name: c.name, detail: c.detail }); }
    if (k.evidence.length < 12) k.evidence.push(`${c.pass ? 'PASS' : 'FAIL'} ${c.name}${c.detail ? ' — ' + c.detail : ''}`);
  }
  return {
    group: 'fees',
    database: facts.database,
    apiBase: API_BASE,
    apiBase2: API_BASE_2,
    sqlBridge: SQL_BRIDGE,
    generatedAt: new Date().toISOString(),
    suffix: SUFFIX,
    casesRun: Object.keys(cases),
    checks,
    summary,
    cases,
    facts,
    ...extra,
  };
}

async function main() {
  // ---------- baseline / environment sanity (not a QA-case check) ----------
  const health = await (await fetch(API_BASE + '/api/health')).json();
  const health2 = await (await fetch(API_BASE_2 + '/api/health')).json();
  if (!String(health.test_database || '').startsWith('iti_erp_test_qa')) throw new Error('Refusing non-QA database: ' + health.test_database);
  if (health.test_database !== health2.test_database) throw new Error('The two API servers do not share one QA database');
  facts.database = health.test_database;
  const base = (await sql(`SELECT
      (SELECT COUNT(*) FROM student_fee_accounts) AS accounts,
      (SELECT COUNT(*) FROM fee_heads) AS heads,
      (SELECT COUNT(*) FROM fee_structures) AS structures,
      (SELECT COUNT(*) FROM fee_payments) AS payments,
      (SELECT COUNT(*) FROM fee_receipts) AS receipts,
      (SELECT COUNT(*) FROM fee_refunds) AS refunds,
      (SELECT COALESCE(MAX(id),0) FROM auth_audit_logs) AS maxAudit,
      (SELECT COUNT(*) FROM institutes) AS institutes,
      (SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()) AS triggers`))[0];
  facts.baseline = base;
  if (Number(base.accounts) !== 4 || Number(base.heads) !== 2 || Number(base.structures) !== 2
      || Number(base.payments) !== 3 || Number(base.receipts) !== 3 || Number(base.refunds) !== 0
      || Number(base.institutes) !== 1 || Number(base.triggers) !== 0) {
    throw new Error('Probe needs a FRESH baseline clone (accounts=4, heads=2, structures=2, payments=3, receipts=3, refunds=0, institutes=1, triggers=0); got ' + JSON.stringify(base));
  }
  const auditBase = Number(base.maxAudit);
  facts.auditBase = auditBase;
  facts.todayIst = istDate();

  // ---------- sessions ----------
  const P = new Client('Principal', PRINCIPAL_EMAIL, PRINCIPAL_PASSWORD, API_BASE);
  const P2 = new Client('Principal#2', PRINCIPAL_EMAIL, PRINCIPAL_PASSWORD, API_BASE_2);
  const A = new Client('Admin', ADMIN_EMAIL, ADMIN_PASSWORD, API_BASE);
  const A2 = new Client('Admin#2', ADMIN_EMAIL, ADMIN_PASSWORD, API_BASE_2);
  await P.login(); await P2.login(); await A.login(); await A2.login();
  facts.principalId = P.user.id; facts.adminId = A.user.id;
  if (P.user.id === A.user.id) throw new Error('Principal and Admin sessions are not distinct accounts');
  const me = await P.get('/api/me');
  const misCode = me.data?.active_institute?.mis_code;
  if (!misCode) throw new Error('Could not read institute MIS code');
  facts.misCode = misCode;

  // =====================================================================
  // Shared setup: a date-test account (enrollment 1) opened on the baseline
  // FS-FLOW structure, then back-dated so 2025-26 / 2026-27 payments can be tested.
  // =====================================================================
  const openDateAcct = await P.post(`${INST}/enrollments/1/fee-account`, {});
  if (openDateAcct.status !== 201) throw new Error('setup: opening date-test account failed ' + brief(openDateAcct) + ' ' + JSON.stringify(openDateAcct.data).slice(0, 300));
  const dateAcct = Number(openDateAcct.data.id);
  facts.dateAcct = dateAcct;
  await sql('UPDATE student_fee_accounts SET created_at = ? WHERE id = ? AND institute_id = 1', ['2025-04-01 04:00:00', dateAcct]);
  const setDue = await P.post(`${INST}/fee-accounts/${dateAcct}/due-date`, { next_due_date: '2027-06-30', reason: 'QA Cycle 2 setup: standing due date for date/numbering tests' });
  if (setDue.status !== 200) throw new Error('setup: due date on date-test account failed ' + brief(setDue) + ' ' + JSON.stringify(setDue.data).slice(0, 300));
  const dateDetail0 = await acctDetail(P, dateAcct);
  facts.dateAcctOpening = { created_at: dateDetail0.account.created_at, next_due_date: dateDetail0.account.next_due_date, balance: dateDetail0.account.balance };
  if (istDateOfUtc(dateDetail0.account.created_at) !== '2025-04-01') throw new Error('setup: date account back-date did not persist');

  // =====================================================================
  // FEE-001 — Only Principal-authorised staff define and deactivate fee heads
  // =====================================================================
  const headCodeA = `QAC2A${S}`;
  const headCodeB = `QAC2B${S}`;
  let headA = null; let headB = null; let headState = {};
  {
    const c1 = await P.post(`${INST}/fee-heads`, { head_code: headCodeA, head_name: `QA C2 Fee Head A ${SUFFIX}`, description: 'Cycle 2 QA head A description' });
    const c2 = await P.post(`${INST}/fee-heads`, { head_code: headCodeB, head_name: `QA C2 Fee Head B ${SUFFIX}`, description: 'Cycle 2 QA head B description' });
    let list = (await P.get(`${INST}/fee-heads`)).data.data || [];
    headA = list.find((h) => h.head_code === headCodeA); headB = list.find((h) => h.head_code === headCodeB);
    facts.headA = headA; facts.headB = headB;
    check('FEE-001', 'Principal creates ACTIVE fee heads with distinct codes', c1.status === 201 && c2.status === 201 && headA && headB && headA.id !== headB.id && headA.status === 'ACTIVE' && headB.status === 'ACTIVE',
      `createA=${brief(c1)} id=${c1.data?.id}, createB=${brief(c2)} id=${c2.data?.id}, readBack A=${headA?.status}/${headA?.head_code} B=${headB?.status}/${headB?.head_code}`);
    check('FEE-001', 'Created head fields persist (code/name/description/status)', headA?.head_name === `QA C2 Fee Head A ${SUFFIX}` && headA?.description === 'Cycle 2 QA head A description' && headB?.head_name === `QA C2 Fee Head B ${SUFFIX}` && headB?.description === 'Cycle 2 QA head B description',
      `A=${JSON.stringify(headA)}, B.code=${headB?.head_code}`);

    const countBefore = list.length;
    const adminCreate = await A.post(`${INST}/fee-heads`, { head_code: `QAC2X${S}`, head_name: 'Admin attempted head' });
    list = (await P.get(`${INST}/fee-heads`)).data.data || [];
    check('FEE-001', 'Administrator with fees.manage cannot create a head', adminCreate.status === 403 && code(adminCreate) === 'INSTITUTE_ACCESS_DENIED' && list.length === countBefore && !list.some((h) => h.head_code === `QAC2X${S}`),
      `adminCreate=${brief(adminCreate)}, heads before/after=${countBefore}/${list.length}`);

    const dup = await P.post(`${INST}/fee-heads`, { head_code: headCodeA.toLowerCase(), head_name: 'Duplicate code attempt' });
    list = (await P.get(`${INST}/fee-heads`)).data.data || [];
    check('FEE-001', 'Duplicate head code (case-insensitive) is rejected', dup.status === 409 && code(dup) === 'FEE_HEAD_EXISTS' && list.length === countBefore,
      `duplicate=${brief(dup)}, heads=${list.length}`);

    const invalid = [];
    invalid.push(['blank code', await P.post(`${INST}/fee-heads`, { head_code: '   ', head_name: 'Blank code' })]);
    invalid.push(['blank name', await P.post(`${INST}/fee-heads`, { head_code: `QAC2BLANK${S}`, head_name: '   ' })]);
    invalid.push(['41-char code', await P.post(`${INST}/fee-heads`, { head_code: 'C'.repeat(41), head_name: 'Long code' })]);
    invalid.push(['151-char name', await P.post(`${INST}/fee-heads`, { head_code: `QAC2LONG${S}`, head_name: 'N'.repeat(151) })]);
    invalid.push(['501-char description', await P.post(`${INST}/fee-heads`, { head_code: `QAC2DESC${S}`, head_name: 'Long description', description: 'D'.repeat(501) })]);
    list = (await P.get(`${INST}/fee-heads`)).data.data || [];
    check('FEE-001', 'Blank/malformed head code or name and over-long fields are rejected with no head created', invalid.every(([, r]) => r.status === 422 && code(r) === 'VALIDATION_FAILED') && list.length === countBefore,
      invalid.map(([n, r]) => `${n}=${brief(r)}`).join(', ') + `, heads=${list.length}`);

    // Admin edit / deactivate attempts
    const adminEdit = await A.post(`${INST}/fee-heads/${headA.id}/update`, { head_code: headA.head_code, head_name: 'Admin hijack', description: 'x', status: 'ACTIVE' });
    const adminDeactivate = await A.post(`${INST}/fee-heads/${headA.id}/update`, { head_code: headA.head_code, head_name: headA.head_name, description: headA.description, status: 'INACTIVE' });
    list = (await P.get(`${INST}/fee-heads`)).data.data || [];
    const stillA = list.find((h) => Number(h.id) === Number(headA.id));
    check('FEE-001', 'Administrator cannot edit or deactivate a head', adminEdit.status === 403 && adminDeactivate.status === 403 && code(adminEdit) === 'INSTITUTE_ACCESS_DENIED' && stillA?.status === 'ACTIVE' && stillA?.head_name === headA.head_name,
      `adminEdit=${brief(adminEdit)}, adminDeactivate=${brief(adminDeactivate)}, stored=${stillA?.head_name}/${stillA?.status}`);

    const auditBeforeEdit = await auditCount(P, 'FEE_HEAD_UPDATED', auditBase);
    const renamed = `QA C2 Fee Head A renamed ${SUFFIX}`;
    const edited = await P.post(`${INST}/fee-heads/${headA.id}/update`, { head_code: headA.head_code, head_name: renamed, description: 'Cycle 2 QA head A edited', status: 'ACTIVE' });
    list = (await P.get(`${INST}/fee-heads`)).data.data || [];
    const editedA = list.find((h) => Number(h.id) === Number(headA.id));
    const auditAfterEdit = await auditCount(P, 'FEE_HEAD_UPDATED', auditBase);
    check('FEE-001', 'Principal edit of name/description persists and is audited', edited.status === 200 && editedA?.head_name === renamed && editedA?.description === 'Cycle 2 QA head A edited' && editedA?.status === 'ACTIVE' && auditAfterEdit === auditBeforeEdit + 1,
      `edit=${brief(edited)}, name=${editedA?.head_name}, desc=${editedA?.description}, FEE_HEAD_UPDATED count(+)=${auditAfterEdit - auditBeforeEdit}`);

    const deact = await P.post(`${INST}/fee-heads/${headA.id}/update`, { head_code: editedA.head_code, head_name: editedA.head_name, description: editedA.description, status: 'INACTIVE' });
    list = (await P.get(`${INST}/fee-heads`)).data.data || [];
    const inactiveA = list.find((h) => Number(h.id) === Number(headA.id));
    const react = await P.post(`${INST}/fee-heads/${headA.id}/update`, { head_code: editedA.head_code, head_name: editedA.head_name, description: editedA.description, status: 'ACTIVE' });
    list = (await P.get(`${INST}/fee-heads`)).data.data || [];
    const activeA = list.find((h) => Number(h.id) === Number(headA.id));
    const auditAfterDeact = await auditCount(P, 'FEE_HEAD_UPDATED', auditBase);
    check('FEE-001', 'Principal deactivates then reactivates a head; each state change is audited', deact.status === 200 && inactiveA?.status === 'INACTIVE' && react.status === 200 && activeA?.status === 'ACTIVE' && auditAfterDeact === auditBeforeEdit + 3,
      `deactivate=${brief(deact)} seen=${inactiveA?.status}, reactivate=${brief(react)} seen=${activeA?.status}, FEE_HEAD_UPDATED total this run=${auditAfterDeact}`);

    const createdAudit = await auditLogs(P, 'FEE_HEAD_CREATED');
    const newCreated = createdAudit.filter((row) => Number(row.id) > auditBase);
    check('FEE-001', 'Fee-head creation and updates are attributed to the Principal in the audit report', newCreated.length >= 2 && newCreated.every((row) => row.actor_username === 'qaprincipal' && row.outcome === 'SUCCESS')
      && (await auditLogs(P, 'FEE_HEAD_UPDATED')).filter((row) => Number(row.id) > auditBase).every((row) => row.actor_username === 'qaprincipal' && row.outcome === 'SUCCESS'),
      `FEE_HEAD_CREATED this run=${newCreated.length} actors=${[...new Set(newCreated.map((r) => r.actor_username))].join(',')}`);

    // no hard delete of used heads (no delete API surface)
    const del1 = await P.req(`${INST}/fee-heads/${headB.id}`, { method: 'DELETE' });
    const del2 = await P.post(`${INST}/fee-heads/${headB.id}/delete`, {});
    const del3 = await P.post(`${INST}/fee-heads/${headB.id}/update/delete`, {});
    list = (await P.get(`${INST}/fee-heads`)).data.data || [];
    check('FEE-001', 'No hard delete of a used head is exposed; attempts are refused and the head remains', [del1, del2, del3].every((r) => r.status >= 400 && r.status < 500) && list.some((h) => Number(h.id) === Number(headB.id)),
      `DELETE=${brief(del1)}, POST delete=${brief(del2)}, nested=${brief(del3)}, head still listed=${list.some((h) => Number(h.id) === Number(headB.id))}`);

    headState = Object.fromEntries(list.map((h) => [h.head_code, { ...h }]));
    facts.headsAfter001 = list;
  }

  // Common heads (baseline TUITION / CAUTION ids are data-driven)
  let allHeads = (await P.get(`${INST}/fee-heads`)).data.data || [];
  const tuitionHead = allHeads.find((h) => h.head_code === 'TUITION');
  const cautionHead = allHeads.find((h) => h.head_code === 'CAUTION');
  if (!tuitionHead || !cautionHead) throw new Error('baseline TUITION/CAUTION heads missing');
  facts.headTuitionId = tuitionHead.id; facts.headCautionId = cautionHead.id;
  let D0 = null; let D1 = null; let D2 = null; let zeroAcct = null;

  // =====================================================================
  // FEE-003 — Draft structure validation (heads, amounts, version, trade immutability, delete bounds)
  // =====================================================================
  {
    const before = await structures(P);
    const trade3 = before.filter((s) => Number(s.cts_trade_id) === 3);
    const maxV = Math.max(...trade3.map((s) => Number(s.version_no)));
    const d0Code = `QAC2D0${S}`;
    const d0Body = {
      cts_trade_id: 3, structure_code: d0Code, structure_name: `QA C2 Zero-item draft ${SUFFIX}`,
      effective_from: '2026-01-01',
      items: [{ fee_head_id: tuitionHead.id, amount: '120.50' }, { fee_head_id: cautionHead.id, amount: '0.00' }],
    };
    const d0 = await A.post(`${INST}/fee-structures`, d0Body);
    D0 = d0.data?.id;
    let list = await structures(P);
    const d0row = list.find((s) => Number(s.id) === Number(D0));
    check('FEE-003', 'Draft saves with auto version; nonnegative decimal and zero amounts are preserved', d0.status === 201 && d0.data?.status === 'DRAFT' && Number(d0.data?.version_no) === maxV + 1 && d0row?.status === 'DRAFT' && d0row?.version_no === maxV + 1
      && d0row?.total_amount === '120.50' && d0row?.fee_items?.length === 2
      && d0row.fee_items.some((i) => Number(i.fee_head_id) === Number(tuitionHead.id) && i.amount === '120.50')
      && d0row.fee_items.some((i) => Number(i.fee_head_id) === Number(cautionHead.id) && i.amount === '0.00'),
      `create=${brief(d0)} id=${D0} version=${d0.data?.version_no} (max was ${maxV}), total=${d0row?.total_amount}, items=${JSON.stringify(d0row?.fee_items)}`);
    facts.D0 = D0;

    // foreign institute + head via QA bridge (a head that exists but belongs to another institute)
    await sql("INSERT INTO institutes (id, official_name, mis_code, address_line, village_city, district, pin_code, status) VALUES (2, 'QA Foreign Institute', 'QAFOREIGN01', 'QA Road', 'QA City', 'QA District', '800001', 'ACTIVE')");
    await sql("INSERT INTO fee_heads (institute_id, head_code, head_name) VALUES (2, 'QAFOREIGNHEAD', 'QA Foreign Head')");
    const foreignHeadId = await sqlCount("SELECT id FROM fee_heads WHERE institute_id = 2 AND head_code = 'QAFOREIGNHEAD'");
    facts.foreignHeadId = foreignHeadId;

    // inactive head (head B) for this validation
    const hb = (await P.get(`${INST}/fee-heads`)).data.data.find((h) => Number(h.id) === Number(headB.id));
    const offB = await P.post(`${INST}/fee-heads/${headB.id}/update`, { head_code: hb.head_code, head_name: hb.head_name, description: hb.description, status: 'INACTIVE' });
    const mkBody = (tag, items, extra = {}) => ({ cts_trade_id: 3, structure_code: `QAC2BAD${tag}${S}`, structure_name: `QA C2 invalid ${tag} ${SUFFIX}`, effective_from: '2026-01-01', items, ...extra });
    const neg = await A.post(`${INST}/fee-structures`, mkBody('NEG', [{ fee_head_id: tuitionHead.id, amount: '-1.00' }]));
    const alpha = await A.post(`${INST}/fee-structures`, mkBody('ALPHA', [{ fee_head_id: tuitionHead.id, amount: 'abc' }]));
    const threeDec = await A.post(`${INST}/fee-structures`, mkBody('DEC3', [{ fee_head_id: tuitionHead.id, amount: '1.234' }]));
    const foreign = await A.post(`${INST}/fee-structures`, mkBody('FOR', [{ fee_head_id: foreignHeadId, amount: '10.00' }]));
    const inactive = await A.post(`${INST}/fee-structures`, mkBody('INACT', [{ fee_head_id: headB.id, amount: '10.00' }]));
    const dupHead = await A.post(`${INST}/fee-structures`, mkBody('DUP', [{ fee_head_id: tuitionHead.id, amount: '10.00' }, { fee_head_id: tuitionHead.id, amount: '20.00' }]));
    const offAgain = await P.post(`${INST}/fee-heads/${headB.id}/update`, { head_code: hb.head_code, head_name: hb.head_name, description: hb.description, status: 'ACTIVE' });
    const afterBad = await structures(P);
    check('FEE-003', 'Negative/non-numeric/3-decimal, foreign-head, inactive-head and duplicate-head drafts are refused', [neg, alpha, threeDec, foreign, inactive, dupHead].every((r) => r.status === 422 && code(r) === 'VALIDATION_FAILED') && afterBad.length === before.length + 1 && offB.status === 200 && offAgain.status === 200,
      `neg=${brief(neg)}, alpha=${brief(alpha)}, 3dp=${brief(threeDec)}, foreignHead#${foreignHeadId}=${brief(foreign)}, inactiveHead#${headB.id}=${brief(inactive)}, dupHead=${brief(dupHead)}, structures=${before.length}->${afterBad.length}`);

    // manually supplied version_no: collides with trade 3's existing v2 -> conflict, no row
    const manual = await A.post(`${INST}/fee-structures`, mkBody('MANUAL', [{ fee_head_id: tuitionHead.id, amount: '10.00' }], { version_no: 2 }));
    const afterManual = await structures(P);
    check('FEE-003', 'A manually supplied version_no cannot duplicate an existing trade version', manual.status === 409 && code(manual) === 'FEE_STRUCTURE_EXISTS' && afterManual.length === afterBad.length && !afterManual.some((s) => s.structure_code === `QAC2BADMANUAL${S}`),
      `supplied version=2 -> ${brief(manual)}, structures still ${afterManual.length}`);

    // trade immutability on update
    const immutable = await A.post(`${INST}/fee-structures/${D0}/update`, { ...d0Body, cts_trade_id: 1 });
    let d0now = (await structures(P)).find((s) => Number(s.id) === Number(D0));
    check('FEE-003', 'Changing the CTS trade of a saved draft is refused (FEE_STRUCTURE_TRADE_IMMUTABLE)', immutable.status === 422 && code(immutable) === 'FEE_STRUCTURE_TRADE_IMMUTABLE' && d0now?.cts_trade_id === 3 && d0now?.structure_name === d0Body.structure_name,
      `update trade 3->1: ${brief(immutable)}, stored trade=${d0now?.cts_trade_id}, name unchanged=${d0now?.structure_name === d0Body.structure_name}`);

    // valid same-trade update
    const upd = await A.post(`${INST}/fee-structures/${D0}/update`, { ...d0Body, structure_name: `QA C2 Zero-item draft edited ${SUFFIX}`, items: [{ fee_head_id: tuitionHead.id, amount: '150.25' }, { fee_head_id: cautionHead.id, amount: '0.00' }] });
    d0now = (await structures(P)).find((s) => Number(s.id) === Number(D0));
    check('FEE-003', 'A same-trade draft update persists (lines replaced, version kept)', upd.status === 200 && d0now?.structure_name === `QA C2 Zero-item draft edited ${SUFFIX}` && d0now?.version_no === maxV + 1 && d0now?.total_amount === '150.25'
      && d0now?.fee_items?.length === 2 && d0now.fee_items.some((i) => i.amount === '150.25' && Number(i.fee_head_id) === Number(tuitionHead.id)) && d0now.fee_items.some((i) => i.amount === '0.00'),
      `update=${brief(upd)}, name=${d0now?.structure_name}, total=${d0now?.total_amount}, lines=${d0now?.fee_items?.length}`);

    // DRAFT delete
    const dDel = await A.post(`${INST}/fee-structures`, { cts_trade_id: 3, structure_code: `QAC2DEL${S}`, structure_name: 'QA C2 draft to delete', effective_from: '2026-01-01', items: [{ fee_head_id: tuitionHead.id, amount: '1.00' }] });
    const dDelId = dDel.data?.id;
    const delRes = await A.post(`${INST}/fee-structures/${dDelId}/delete`, {});
    const afterDel = await structures(P);
    check('FEE-003', 'A DRAFT can be deleted by fees.manage and is gone afterwards', dDel.status === 201 && delRes.status === 200 && !afterDel.some((s) => Number(s.id) === Number(dDelId)) && !afterDel.some((s) => s.structure_code === `QAC2DEL${S}`),
      `create=${brief(dDel)} id=${dDelId}, delete=${brief(delRes)}, still listed=${afterDel.some((s) => Number(s.id) === Number(dDelId))}`);

    // activate D0 (zero item): then zero line is skipped by posting rules when an account uses it
    await P.refreshStepUp();
    const act0 = await P.post(`${INST}/fee-structures/${D0}/activate`, {});
    const listAfterAct = await structures(P);
    const d0act = listAfterAct.find((s) => Number(s.id) === Number(D0));
    const fsflow = listAfterAct.find((s) => s.structure_code === 'FS-FLOW');
    const openZero = await P.post(`${INST}/enrollments/2/fee-account`, {});
    zeroAcct = Number(openZero.data?.id);
    facts.zeroAcct = zeroAcct;
    const zd = await acctDetail(P, zeroAcct);
    const zeroLedger = zd.ledger.filter((l) => l.entry_type === 'CHARGE');
    check('FEE-003', 'Activating the draft with a zero item: zero line is skipped in posted charges and ledger', act0.status === 200 && d0act?.status === 'ACTIVE' && fsflow?.status === 'INACTIVE' && openZero.status === 201
      && Number(zd.account.fee_structure_id) === Number(D0) && zd.account.balance === '150.25' && zd.charges.length === 1
      && zd.charges[0].amount === '150.25' && Number(zd.charges[0].fee_head_id) === Number(tuitionHead.id)
      && zeroLedger.length === 1 && zeroLedger[0].debit_amount === '150.25',
      `activate=${brief(act0)}, D0=${d0act?.status}, FS-FLOW=${fsflow?.status}, openAcct#${zeroAcct}=${brief(openZero)}, charges=${zd.charges.map((c) => c.head_name + ':' + c.amount).join(',')}, ledgerCHARGE=${zeroLedger.length}, balance=${zd.account.balance}`);

    // activated structures cannot be edited/deleted/withdrawn
    const editAct = await A.post(`${INST}/fee-structures/${D0}/update`, { ...d0Body, items: [{ fee_head_id: tuitionHead.id, amount: '1.00' }] });
    const delAct = await A.post(`${INST}/fee-structures/${D0}/delete`, {});
    const wdAct = await P.post(`${INST}/fee-structures/${D0}/withdraw`, {});
    const listAfterAttempts = await structures(P);
    check('FEE-003', 'Only a DRAFT may be deleted/edited: an activated structure refuses update/delete/withdraw', editAct.status === 409 && delAct.status === 409 && wdAct.status === 409 && code(editAct) === 'INVALID_FEE_STRUCTURE_STATE' && code(delAct) === 'INVALID_FEE_STRUCTURE_STATE'
      && listAfterAttempts.some((s) => Number(s.id) === Number(D0) && s.status === 'ACTIVE'),
      `update=${brief(editAct)}, delete=${brief(delAct)}, withdraw=${brief(wdAct)}, D0 still ACTIVE=${listAfterAttempts.some((s) => Number(s.id) === Number(D0) && s.status === 'ACTIVE')}`);

    // a positive two-line structure (v4) becomes the single ACTIVE one for later posting tests
    const d1 = await A.post(`${INST}/fee-structures`, { cts_trade_id: 3, structure_code: `QAC2D1${S}`, structure_name: `QA C2 Positive structure ${SUFFIX}`, effective_from: '2026-01-01', items: [{ fee_head_id: tuitionHead.id, amount: '300.00' }, { fee_head_id: cautionHead.id, amount: '200.00' }] });
    D1 = d1.data?.id;
    await P.refreshStepUp();
    const act1 = await P.post(`${INST}/fee-structures/${D1}/activate`, {});
    const finalList = await structures(P);
    const actives = finalList.filter((s) => s.status === 'ACTIVE' && Number(s.cts_trade_id) === 3);
    check('FEE-003', 'A second valid draft auto-versions after the first and activates, retiring the previous ACTIVE structure', d1.status === 201 && Number(d1.data?.version_no) === maxV + 2 && act1.status === 200 && actives.length === 1 && Number(actives[0].id) === Number(D1) && finalList.find((s) => Number(s.id) === Number(D0))?.status === 'INACTIVE',
      `D1=${D1} v=${d1.data?.version_no}, activate=${brief(act1)}, ACTIVE(trade3)=${actives.map((s) => s.id + ':v' + s.version_no).join(',')}, D0=${finalList.find((s) => Number(s.id) === Number(D0))?.status}`);
    facts.D1 = D1;
  }

  // =====================================================================
  // FEE-035 — Deactivating a fee head does not change already-posted structures/charges
  // =====================================================================
  {
    const listBefore = await structures(P);
    D1 = D1 || listBefore.find((s) => s.structure_code === `QAC2D1${S}`)?.id;
    const structBefore = JSON.parse(JSON.stringify(listBefore.find((s) => Number(s.id) === Number(D1))));
    const fsFlowBefore = JSON.parse(JSON.stringify(listBefore.find((s) => s.structure_code === 'FS-FLOW')));
    const draftBefore = JSON.parse(JSON.stringify(listBefore.find((s) => s.structure_code === 'FS-001')));
    const detailBefore = await acctDetail(P, zeroAcct);
    const acct1Before = await acctDetail(P, 1);
    const tuition = (await P.get(`${INST}/fee-heads`)).data.data.find((h) => Number(h.id) === Number(tuitionHead.id));
    facts.feeHeadTuitionBefore = tuition;

    const off = await P.post(`${INST}/fee-heads/${tuition.id}/update`, { head_code: tuition.head_code, head_name: tuition.head_name, description: tuition.description, status: 'INACTIVE' });
    const headsOff = (await P.get(`${INST}/fee-heads`)).data.data.find((h) => Number(h.id) === Number(tuition.id));
    const listOff = await structures(P);
    const d1Off = listOff.find((s) => Number(s.id) === Number(D1));
    const fsFlowOff = listOff.find((s) => s.structure_code === 'FS-FLOW');
    const sameItems = (a, b) => JSON.stringify(a.map((x) => [x.fee_head_id, x.amount]).sort()) === JSON.stringify(b.map((x) => [x.fee_head_id, x.amount]).sort());
    check('FEE-035', 'Deactivating a head leaves existing ACTIVE/superseded structure lines and amounts unchanged', off.status === 200 && headsOff?.status === 'INACTIVE' && d1Off?.status === 'ACTIVE' && d1Off?.total_amount === structBefore.total_amount && sameItems(d1Off.fee_items, structBefore.fee_items)
      && fsFlowOff?.status === fsFlowBefore.status && sameItems(fsFlowOff.fee_items, fsFlowBefore.fee_items) && d1Off.fee_items.some((i) => Number(i.fee_head_id) === Number(tuition.id)),
      `head=${headsOff?.status}, D1=${d1Off?.status}/${d1Off?.total_amount}, D1 items=${JSON.stringify(d1Off?.fee_items?.map((i) => i.head_code + ':' + i.amount))}, FS-FLOW items unchanged=${sameItems(fsFlowOff?.fee_items || [], fsFlowBefore.fee_items)}`);

    const detailOff = await acctDetail(P, zeroAcct);
    const acct1Off = await acctDetail(P, 1);
    const chargesKey = (d) => JSON.stringify(d.charges.map((c) => [c.id, c.fee_head_id, c.head_name, c.description, c.amount]));
    check('FEE-035', 'Existing posted charges keep the inactive head and their amounts (no historical rewrite)', chargesKey(detailOff) === chargesKey(detailBefore) && detailOff.account.balance === detailBefore.account.balance && detailOff.account.fee_structure_id === detailBefore.account.fee_structure_id
      && chargesKey(acct1Off) === chargesKey(acct1Before) && acct1Off.account.balance === acct1Before.account.balance && detailOff.charges.some((c) => Number(c.fee_head_id) === Number(tuition.id) && c.head_name === tuition.head_name),
      `acct#${zeroAcct} charges=${detailOff.charges.map((c) => c.head_name + ':' + c.amount).join(' | ')}, balance=${detailOff.account.balance}; acct#1 balance=${acct1Off.account.balance}`);

    const newWithInactive = await A.post(`${INST}/fee-structures`, { cts_trade_id: 3, structure_code: `QAC2INACT${S}`, structure_name: 'QA C2 draft using inactive head', effective_from: '2026-01-01', items: [{ fee_head_id: tuition.id, amount: '10.00' }, { fee_head_id: cautionHead.id, amount: '10.00' }] });
    const listAfterNew = await structures(P);
    check('FEE-035', 'A new draft cannot be created with an inactive fee head', newWithInactive.status === 422 && code(newWithInactive) === 'VALIDATION_FAILED' && listAfterNew.length === listOff.length && !listAfterNew.some((s) => s.structure_code === `QAC2INACT${S}`),
      `create=${brief(newWithInactive)} message="${newWithInactive.data?.error?.message || ''}", structures=${listOff.length}->${listAfterNew.length}`);

    const editDraftWithInactive = await A.post(`${INST}/fee-structures/${draftBefore.id}/update`, {
      cts_trade_id: 3, structure_code: draftBefore.structure_code, structure_name: draftBefore.structure_name, effective_from: draftBefore.effective_from, effective_to: draftBefore.effective_to,
      items: draftBefore.fee_items.map((i) => ({ fee_head_id: i.fee_head_id, amount: i.amount })),
    });
    const draftAfterEditAttempt = (await structures(P)).find((s) => Number(s.id) === Number(draftBefore.id));
    check('FEE-035', 'Editing an existing draft to keep/use the inactive head is refused and the draft lines are rolled back intact', editDraftWithInactive.status === 422 && code(editDraftWithInactive) === 'VALIDATION_FAILED' && draftAfterEditAttempt?.status === 'DRAFT' && sameItems(draftAfterEditAttempt.fee_items, draftBefore.fee_items),
      `update draft#${draftBefore.id}=${brief(editDraftWithInactive)}, lines still=${JSON.stringify(draftAfterEditAttempt?.fee_items?.map((i) => i.head_code + ':' + i.amount))}`);

    await P.refreshStepUp();
    const actInactive = await P.post(`${INST}/fee-structures/${draftBefore.id}/activate`, {});
    const listAfterActFail = await structures(P);
    check('FEE-035', 'Activating a draft that uses an inactive head is refused with FEE_STRUCTURE_HEAD_INACTIVE (nothing changes)', actInactive.status === 422 && code(actInactive) === 'FEE_STRUCTURE_HEAD_INACTIVE' && listAfterActFail.find((s) => Number(s.id) === Number(draftBefore.id))?.status === 'DRAFT' && listAfterActFail.find((s) => Number(s.id) === Number(D1))?.status === 'ACTIVE',
      `activate draft#${draftBefore.id}=${brief(actInactive)}, draft still DRAFT=${listAfterActFail.find((s) => Number(s.id) === Number(draftBefore.id))?.status}, D1 still ACTIVE=${listAfterActFail.find((s) => Number(s.id) === Number(D1))?.status}`);

    const onAgain = await P.post(`${INST}/fee-heads/${tuition.id}/update`, { head_code: tuition.head_code, head_name: tuition.head_name, description: tuition.description, status: 'ACTIVE' });
    const headsOn = (await P.get(`${INST}/fee-heads`)).data.data.find((h) => Number(h.id) === Number(tuition.id));
    const d2 = await A.post(`${INST}/fee-structures`, { cts_trade_id: 3, structure_code: `QAC2D2${S}`, structure_name: `QA C2 Reactivated head structure ${SUFFIX}`, effective_from: '2026-01-01', items: [{ fee_head_id: tuition.id, amount: '400.00' }, { fee_head_id: cautionHead.id, amount: '200.00' }] });
    D2 = d2.data?.id;
    await P.refreshStepUp();
    const act2 = D2 ? await P.post(`${INST}/fee-structures/${D2}/activate`, {}) : { status: 0, data: {} };
    const listEnd = await structures(P);
    const d2row = listEnd.find((s) => Number(s.id) === Number(D2));
    check('FEE-035', 'Reactivation restores use for new drafts (draft created and activated with both heads)', onAgain.status === 200 && headsOn?.status === 'ACTIVE' && d2.status === 201 && act2.status === 200 && d2row?.status === 'ACTIVE' && d2row?.fee_items?.length === 2 && d2row.fee_items.some((i) => Number(i.fee_head_id) === Number(tuition.id)),
      `head=${onAgain.status}/${headsOn?.status}, new draft#${D2}=${brief(d2)} v=${d2.data?.version_no}, activate=${brief(act2)}, ACTIVE lines=${JSON.stringify(d2row?.fee_items?.map((i) => i.head_code + ':' + i.amount))}`);
    facts.D2 = D2;
  }

  // The active structure for all new accounts from here on (expected FEE-008 charges).
  const activeStruct = (await structures(P)).find((s) => s.status === 'ACTIVE');
  const expectedChargeLines = activeStruct ? activeStruct.fee_items.filter((i) => Number(i.amount) > 0) : [];
  const expectedTotal = expectedChargeLines.reduce((t, i) => t + Number(i.amount), 0);
  facts.activeStructure = activeStruct ? { id: activeStruct.id, total: activeStruct.total_amount, lines: activeStruct.fee_items } : null;
  let drawerId = null;

  // =====================================================================
  // FEE-010 — Non-cash methods need unique references and never touch a cash drawer
  // =====================================================================
  {
    const beforeD = await acctDetail(P, 1);
    const charge = chargeWithRoom(beforeD);
    const sessionsBefore = await sqlCount('SELECT COUNT(*) FROM cash_drawer_sessions');
    const movesBefore = await sqlCount('SELECT COUNT(*) FROM cash_drawer_movements');
    const openForAdmin = ((await P.get(`${INST}/cash-drawers?limit=100`)).data.data || []).filter((d) => d.status === 'OPEN' && Number(d.opened_by) === Number(A.user.id));
    const upiRef = `QAUPI${S}`;
    const refs = { UPI: upiRef, BANK_TRANSFER: `QABANK${S}`, CARD: `QACARD${S}`, CHEQUE: `QACHQ${S}` };

    const upiBody = { idempotency_key: uniq('upi'), amount: '5.00', payment_method: 'UPI', reference_number: upiRef, allocations: [{ charge_id: charge.id, amount: '5.00' }] };
    const upi = await pay(A, 1, upiBody);
    const d1 = await acctDetail(P, 1);
    const upiPay = d1.payments.find((p) => Number(p.id) === Number(upi.data?.id));
    const upiRcpt = d1.receipts.find((r) => Number(r.payment_id) === Number(upi.data?.id));
    const upiLedger = d1.ledger.find((l) => l.entry_type === 'PAYMENT' && Number(l.source_id) === Number(upi.data?.id));
    const dbUpi = (await sql('SELECT id, cash_drawer_session_id FROM fee_payments WHERE id = ?', [upi.data?.id]))[0];
    const upiMoves = await sqlCount("SELECT COUNT(*) FROM cash_drawer_movements WHERE source_type = 'PAYMENT' AND source_id = ?", [upi.data?.id]);
    const openAfterUpi = ((await P.get(`${INST}/cash-drawers?limit=100`)).data.data || []).filter((d) => d.status === 'OPEN' && Number(d.opened_by) === Number(A.user.id));
    check('FEE-010', 'Valid UPI payment with a unique reference succeeds with no drawer open; no drawer session/movement is attached', upi.status === 201 && openForAdmin.length === 0 && openAfterUpi.length === 0 && charge.status === undefined ? true : (upi.status === 201 && openForAdmin.length === 0 && openAfterUpi.length === 0)
      , '');
    // (replaced below with the full assertion - kept single check for readability)
    checks.pop(); console.log = console.log;
    check('FEE-010', 'Valid UPI payment with a unique reference succeeds with no drawer open; no drawer session/movement is attached', upi.status === 201 && openForAdmin.length === 0 && openAfterUpi.length === 0 && dbUpi && dbUpi.cash_drawer_session_id === null && upiMoves === 0
      && (await sqlCount('SELECT COUNT(*) FROM cash_drawer_sessions')) === sessionsBefore && (await sqlCount('SELECT COUNT(*) FROM cash_drawer_movements')) === movesBefore && d1.account.balance === money(Number(beforeD.account.balance) - 5),
      `pay=${brief(upi)} id=${upi.data?.id} receipt=${upi.data?.receipt_number}, openDrawers before/after=${openForAdmin.length}/${openAfterUpi.length}, payment.cash_drawer_session_id=${dbUpi?.cash_drawer_session_id}, movements=${upiMoves}, sessions ${sessionsBefore}->${await sqlCount('SELECT COUNT(*) FROM cash_drawer_sessions')}, balance ${beforeD.account.balance}->${d1.account.balance}`);
    check('FEE-010', 'UPI method/reference are recorded consistently in payment, receipt and ledger', upiPay?.payment_method === 'UPI' && upiPay?.reference_number === upiRef && upiRcpt?.payment_method === 'UPI' && upiRcpt?.payment_reference === upiRef
      && upiLedger?.credit_amount === '5.00' && upiLedger?.debit_amount === '0.00' && upiRcpt?.received_amount === '5.00',
      `payment=${upiPay?.payment_method}/${upiPay?.reference_number}, receipt=${upiRcpt?.payment_method}/${upiRcpt?.payment_reference}/${upiRcpt?.received_amount}, ledger credit=${upiLedger?.credit_amount}`);

    const afterUpi = await acctDetail(P, 1);
    const snap = async () => ({ bal: (await acctDetail(P, 1)).account.balance, pays: await sqlCount('SELECT COUNT(*) FROM fee_payments'), rcpts: await sqlCount('SELECT COUNT(*) FROM fee_receipts'), ledger: await sqlCount('SELECT COUNT(*) FROM student_fee_ledger_entries') });
    const snap0 = await snap();
    const blanks = [];
    for (const method of ['UPI', 'BANK_TRANSFER', 'CARD', 'CHEQUE']) {
      blanks.push([method, await pay(A, 1, { idempotency_key: uniq('blank'), amount: '1.00', payment_method: method, allocations: [{ charge_id: charge.id, amount: '1.00' }] })]);
    }
    const snap1 = await snap();
    check('FEE-010', 'Blank reference is refused for UPI, bank transfer, card and cheque; nothing posts', blanks.every(([, r]) => r.status === 422 && code(r) === 'PAYMENT_REFERENCE_REQUIRED') && JSON.stringify(snap1) === JSON.stringify(snap0),
      blanks.map(([m, r]) => `${m}=${brief(r)}`).join(', ') + `, snapshot unchanged=${JSON.stringify(snap1) === JSON.stringify(snap0)} (bal=${snap1.bal})`);
    facts.snapAfterFEE010 = snap1;

    // open the Admin drawer: non-cash posts while a collector drawer is open must not touch it
    const opened = await A.post(`${INST}/cash-drawers/open`, { opening_balance: '10000.00' });
    if (opened.status !== 201) throw new Error('FEE-010: opening Admin drawer failed ' + brief(opened));
    drawerId = Number(opened.data.id);
    facts.drawerId = drawerId;
    const withDrawer = {};
    for (const [method, amount] of [['BANK_TRANSFER', '3.00'], ['CARD', '2.00'], ['CHEQUE', '1.50']]) {
      withDrawer[method] = await pay(A, 1, { idempotency_key: uniq('nc'), amount, payment_method: method, reference_number: refs[method], allocations: [{ charge_id: charge.id, amount }] });
    }
    const d2 = await acctDetail(P, 1);
    const dbRows = await sql("SELECT id, payment_method, reference_number, cash_drawer_session_id FROM fee_payments WHERE id IN (?, ?, ?)", Object.values(withDrawer).map((r) => r.data?.id));
    const moveRows = await sql("SELECT id, source_id, amount, movement_type FROM cash_drawer_movements WHERE source_type = 'PAYMENT' AND source_id IN (?, ?, ?)", Object.values(withDrawer).map((r) => r.data?.id));
    const drawerMoves = await sqlCount('SELECT COUNT(*) FROM cash_drawer_movements WHERE cash_drawer_session_id = ?', [drawerId]);
    const drawerRow = ((await P.get(`${INST}/cash-drawers?limit=100`)).data.data || []).find((x) => Number(x.id) === drawerId);
    const consistent = Object.entries(withDrawer).every(([method, r]) => {
      const p = d2.payments.find((x) => Number(x.id) === Number(r.data?.id));
      const rc = d2.receipts.find((x) => Number(x.payment_id) === Number(r.data?.id));
      const le = d2.ledger.find((l) => l.entry_type === 'PAYMENT' && Number(l.source_id) === Number(r.data?.id));
      return r.status === 201 && p?.payment_method === method && p?.reference_number === refs[method] && rc?.payment_method === method && rc?.payment_reference === refs[method] && le && Number(le.credit_amount) === Number(r.data?.id === undefined ? 0 : d2.payments.find((x) => Number(x.id) === Number(r.data.id))?.amount);
    });
    check('FEE-010', 'Valid bank/card/cheque non-cash payments succeed while a drawer is open but attach no drawer session and add no movement', Object.values(withDrawer).every((r) => r.status === 201) && dbRows.length === 3 && dbRows.every((r) => r.cash_drawer_session_id === null) && moveRows.length === 0 && drawerMoves === 0
      && drawerRow?.status === 'OPEN' && drawerRow?.opening_balance === '10000.00'
      && ['BANK_TRANSFER', 'CARD', 'CHEQUE'].every((m) => d2.payments.some((p) => p.payment_method === m && p.reference_number === refs[m] && p.status === 'POSTED') && d2.receipts.some((r) => r.payment_method === m && r.payment_reference === refs[m])),
      Object.entries(withDrawer).map(([m, r]) => `${m}=${brief(r)}/${r.data?.receipt_number}`).join(', ') + `, drawerSessions null on payments=${dbRows.every((r) => r.cash_drawer_session_id === null)}, movements for payments=${moveRows.length}, drawer#${drawerId} movements=${drawerMoves}, opening=${drawerRow?.opening_balance}`);

    // method-specific uniqueness: reuse the UPI ref within UPI -> refused, nothing posts
    const beforeReuse = await snap();
    const dupUpi = await pay(A, 1, { idempotency_key: uniq('dupupi'), amount: '1.00', payment_method: 'UPI', reference_number: upiRef, allocations: [{ charge_id: charge.id, amount: '1.00' }] });
    const dupBank = await pay(A, 1, { idempotency_key: uniq('dupbank'), amount: '1.00', payment_method: 'BANK_TRANSFER', reference_number: refs.BANK_TRANSFER, allocations: [{ charge_id: charge.id, amount: '1.00' }] });
    const dupCard = await pay(A, 1, { idempotency_key: uniq('dupcard'), amount: '1.00', payment_method: 'CARD', reference_number: refs.CARD, allocations: [{ charge_id: charge.id, amount: '1.00' }] });
    const afterReuse = await snap();
    check('FEE-010', 'A reference reused within its own method is refused and nothing posts', [dupUpi, dupBank, dupCard].every((r) => r.status === 409 && code(r) === 'DUPLICATE_PAYMENT_REFERENCE') && JSON.stringify(afterReuse) === JSON.stringify(beforeReuse)
      && (dupUpi.data?.error?.message || '').includes('already recorded on receipt'),
      `dupUPI=${brief(dupUpi)}, dupBANK=${brief(dupBank)}, dupCARD=${brief(dupCard)}, msg="${dupUpi.data?.error?.message || ''}", snapshot unchanged=${JSON.stringify(afterReuse) === JSON.stringify(beforeReuse)}`);

    // cross-method: the same reference text is allowed on a different method (method-specific uniqueness)
    const cross = await pay(A, 1, { idempotency_key: uniq('cross'), amount: '1.00', payment_method: 'BANK_TRANSFER', reference_number: upiRef, allocations: [{ charge_id: charge.id, amount: '1.00' }] });
    const dupUpi2 = await pay(A, 1, { idempotency_key: uniq('dupupi2'), amount: '1.00', payment_method: 'UPI', reference_number: upiRef, allocations: [{ charge_id: charge.id, amount: '1.00' }] });
    const dupBank2 = await pay(A, 1, { idempotency_key: uniq('dupbank2'), amount: '1.00', payment_method: 'BANK_TRANSFER', reference_number: upiRef, allocations: [{ charge_id: charge.id, amount: '1.00' }] });
    const dEnd = await acctDetail(P, 1);
    const crossRow = dEnd.payments.find((p) => Number(p.id) === Number(cross.data?.id));
    check('FEE-010', 'Reference uniqueness is per method: the same text posts once on another method, then is refused again within each method', cross.status === 201 && crossRow?.payment_method === 'BANK_TRANSFER' && crossRow?.reference_number === upiRef && dupUpi2.status === 409 && code(dupUpi2) === 'DUPLICATE_PAYMENT_REFERENCE' && dupBank2.status === 409 && code(dupBank2) === 'DUPLICATE_PAYMENT_REFERENCE' && dEnd.receipts.find((r) => Number(r.payment_id) === Number(cross.data?.id))?.payment_reference === upiRef,
      `cross(BANK with UPI ref)=${brief(cross)}, againUPI=${brief(dupUpi2)}, againBANK=${brief(dupBank2)}, balance=${dEnd.account.balance}, drawer movements total=${await sqlCount('SELECT COUNT(*) FROM cash_drawer_movements WHERE cash_drawer_session_id = ?', [drawerId])}`);
    facts.balanceAfterFEE010 = dEnd.account.balance;
  }

  // =====================================================================
  // FEE-015 — Payment date rules and back-dated accounting
  // =====================================================================
  {
    const before = await acctDetail(P, dateAcct);
    const charge = chargeWithRoom(before);
    const chargeAmt = Math.min(1, outstanding(charge)).toFixed(2);
    const snap = async () => ({ bal: (await acctDetail(P, dateAcct)).account.balance, pays: await sqlCount('SELECT COUNT(*) FROM fee_payments'), rcpts: await sqlCount('SELECT COUNT(*) FROM fee_receipts'), ledger: await sqlCount('SELECT COUNT(*) FROM student_fee_ledger_entries') });
    const today = istDate();
    const tomorrow = addDays(today, 1);
    const s0 = await snap();
    const future = await pay(A, dateAcct, { idempotency_key: uniq('datefuture'), amount: '1.00', payment_method: 'UPI', reference_number: `QADF${S}`, payment_date: tomorrow, allocations: [{ charge_id: charge.id, amount: '1.00' }] });
    const beforeOpen = await pay(A, dateAcct, { idempotency_key: uniq('dateold'), amount: '1.00', payment_method: 'UPI', reference_number: `QADO${S}`, payment_date: '2025-03-31', allocations: [{ charge_id: charge.id, amount: '1.00' }] });
    const invalidDate = await pay(A, dateAcct, { idempotency_key: uniq('datebad'), amount: '1.00', payment_method: 'UPI', reference_number: `QADB${S}`, payment_date: '2026-13-45', allocations: [{ charge_id: charge.id, amount: '1.00' }] });
    const s1 = await snap();
    check('FEE-015', 'Future payment_date is refused PAYMENT_DATE_IN_FUTURE; a date before the lower bound is refused PAYMENT_DATE_BEFORE_ACCOUNT_OPENED; nothing posts', future.status === 422 && code(future) === 'PAYMENT_DATE_IN_FUTURE' && beforeOpen.status === 422 && code(beforeOpen) === 'PAYMENT_DATE_BEFORE_ACCOUNT_OPENED' && invalidDate.status === 422 && code(invalidDate) === 'VALIDATION_FAILED' && JSON.stringify(s0) === JSON.stringify(s1),
      `future(${tomorrow})=${brief(future)}, beforeOpened(2025-03-31; openedOn 2025-04-01)=${brief(beforeOpen)}, invalid=${brief(invalidDate)}, snapshot unchanged=${JSON.stringify(s0) === JSON.stringify(s1)}`);

    // back-dated UPI payment: chosen date flows to payment, ledger and receipt snapshot
    const backDate = '2026-06-15';
    const upiBody = { idempotency_key: uniq('datebackupi'), amount: '10.00', payment_method: 'UPI', reference_number: `QADTU${S}`, payment_date: backDate, allocations: [{ charge_id: charge.id, amount: '10.00' }] };
    const backUpi = await pay(A, dateAcct, upiBody);
    const dUpi = await acctDetail(P, dateAcct);
    const bp = dUpi.payments.find((p) => Number(p.id) === Number(backUpi.data?.id));
    const br = dUpi.receipts.find((r) => Number(r.payment_id) === Number(backUpi.data?.id));
    const bl = dUpi.ledger.find((l) => l.entry_type === 'PAYMENT' && Number(l.source_id) === Number(backUpi.data?.id));
    check('FEE-015', 'Back-dated payment uses the chosen date for payment_date, ledger posted_at and receipt issued_at (IST calendar date)', backUpi.status === 201 && istDateOfUtc(bp?.payment_date) === backDate && istDateOfUtc(bl?.posted_at) === backDate && istDateOfUtc(br?.issued_at) === backDate && bp?.payment_date !== today + ' 00:00:00' && bl?.credit_amount === '10.00' && br?.received_amount === '10.00',
      `pay=${brief(backUpi)} payment_date=${bp?.payment_date} (IST ${istDateOfUtc(bp?.payment_date)}), ledger posted_at=${bl?.posted_at} (IST ${istDateOfUtc(bl?.posted_at)}), receipt issued_at=${br?.issued_at} (IST ${istDateOfUtc(br?.issued_at)}), chosen=${backDate}`);

    // back-dated CASH payment: accounting date on payment/ledger/receipt, drawer movement created_at is actual posting time
    const cashDate = '2026-06-16';
    const cashBody = { idempotency_key: uniq('datebackcash'), amount: '20.00', payment_method: 'CASH', payment_date: cashDate, allocations: [{ charge_id: charge.id, amount: '20.00' }] };
    const backCash = await pay(A, dateAcct, cashBody);
    const dCash = await acctDetail(P, dateAcct);
    const cp = dCash.payments.find((p) => Number(p.id) === Number(backCash.data?.id));
    const cr = dCash.receipts.find((r) => Number(r.payment_id) === Number(backCash.data?.id));
    const cl = dCash.ledger.find((l) => l.entry_type === 'PAYMENT' && Number(l.source_id) === Number(backCash.data?.id));
    const moves = await sql("SELECT id, cash_drawer_session_id, movement_type, source_type, source_id, amount, created_at FROM cash_drawer_movements WHERE source_type = 'PAYMENT' AND source_id = ?", [backCash.data?.id]);
    const mv = moves[0];
    check('FEE-015', 'Back-dated cash payment: payment/ledger/receipt use the chosen date, while the drawer movement created_at records the actual posting time', backCash.status === 201 && istDateOfUtc(cp?.payment_date) === cashDate && istDateOfUtc(cl?.posted_at) === cashDate && istDateOfUtc(cr?.issued_at) === cashDate && moves.length === 1 && String(mv?.created_at || '').slice(0, 10) === today && String(mv?.created_at || '').slice(0, 10) !== cashDate && Number(mv.cash_drawer_session_id) === drawerId && mv.amount === '20.00',
      `pay=${brief(backCash)}, payment_date=${cp?.payment_date}, ledger=${cl?.posted_at}, receipt=${cr?.issued_at}, movement.created_at=${mv?.created_at} (local DB time vs today ${today}), chosen=${cashDate}`);

    // today's payment (no payment_date): IST today and matching Indian FY receipt prefix
    const todayBody = { idempotency_key: uniq('datetoday'), amount: '1.00', payment_method: 'UPI', reference_number: `QADTD${S}`, allocations: [{ charge_id: charge.id, amount: '1.00' }] };
    const todayPay = await pay(A, dateAcct, todayBody);
    const dToday = await acctDetail(P, dateAcct);
    const tp = dToday.payments.find((p) => Number(p.id) === Number(todayPay.data?.id));
    const expectedRcPrefix = `RCT/${misCode}/${fyOf(today)}/`;
    check('FEE-015', 'A payment with no payment_date defaults to India today and carries the Indian financial-year receipt prefix', todayPay.status === 201 && istDateOfUtc(tp?.payment_date) === today && String(todayPay.data?.receipt_number || '').startsWith(expectedRcPrefix) && /^\d{6}$/.test(String(todayPay.data?.receipt_number || '').slice(-6)),
      `pay=${brief(todayPay)}, payment_date=${tp?.payment_date} (IST ${istDateOfUtc(tp?.payment_date)}), receipt=${todayPay.data?.receipt_number}, expectedPrefix=${expectedRcPrefix}`);

    // OI-13 policy note is documented (not silently assumed)
    const contract = fs.readFileSync(path.join(ROOT, 'docs', 'API_CONTRACT.md'), 'utf8');
    const changelog = fs.readFileSync(path.join(ROOT, 'docs', 'CHANGELOG.md'), 'utf8');
    const noteInContract = /cash drawer movement.+created_at.+actual posting time.+pending owner confirmation/is.test(contract);
    const noteInChangelog = /chosen date is the accounting\/ledger\/receipt date.+cash drawer movement's `created_at`.+actual posting time \(pending owner confirmation/is.test(changelog);
    check('FEE-015', 'Back-dated drawer-timestamp policy is raised in the documented notes as pending owner confirmation (OI-13), not silently assumed', noteInContract && noteInChangelog,
      `API_CONTRACT note=${noteInContract}, CHANGELOG note=${noteInChangelog}`);
    facts.balanceAfterFEE015 = dToday.account.balance;
  }

  // =====================================================================
  // FEE-016 — Receipt/payment numbering: institute MIS, Indian FY, concurrency, rollback, book number
  // =====================================================================
  {
    const allPayNumbers = async () => (await sql('SELECT payment_number FROM fee_payments WHERE institute_id = 1')).map((r) => r.payment_number);
    const allRcNumbers = async () => (await sql('SELECT receipt_number FROM fee_receipts WHERE institute_id = 1')).map((r) => r.receipt_number);
    const maxOf = (numbers, prefix) => numbers.filter((n) => String(n).startsWith(prefix) && /^\d{6}$/.test(String(n).slice(-6))).reduce((m, n) => Math.max(m, trailingSerial(n)), 0);
    const payPrefix = `PAY/${misCode}/`;
    const rcPrefixFor = (fy) => `RCT/${misCode}/${fy}/`;
    let maxPay = maxOf(await allPayNumbers(), payPrefix);
    let maxRc2627 = maxOf(await allRcNumbers(), rcPrefixFor('2026-27'));
    const rc2526Before = (await allRcNumbers()).filter((n) => n.startsWith(rcPrefixFor('2025-26'))).length;
    const before = await acctDetail(P, dateAcct);
    const charge = chargeWithRoom(before);

    // 31-Mar-2026 (FY 2025-26) x2 → the FY 2025-26 series starts at 000001
    const mar31a = await pay(A, dateAcct, { idempotency_key: uniq('fy2631a'), amount: '1.00', payment_method: 'UPI', reference_number: `QAFY31A${S}`, payment_date: '2026-03-31', allocations: [{ charge_id: charge.id, amount: '1.00' }] });
    const mar31b = await pay(A, dateAcct, { idempotency_key: uniq('fy2631b'), amount: '1.00', payment_method: 'UPI', reference_number: `QAFY31B${S}`, payment_date: '2026-03-31', allocations: [{ charge_id: charge.id, amount: '1.00' }] });
    check('FEE-016', '31-Mar payments use the Indian FY 2025-26 receipt series, starting at 000001 and incrementing; PAY numbers continue with MIS code', rc2526Before === 0 && mar31a.status === 201 && mar31b.status === 201
      && mar31a.data?.receipt_number === rcPrefixFor('2025-26') + '000001' && mar31b.data?.receipt_number === rcPrefixFor('2025-26') + '000002'
      && mar31a.data?.payment_number === payPrefix + pad6(maxPay + 1) && mar31b.data?.payment_number === payPrefix + pad6(maxPay + 2),
      `31-Mar A=${mar31a.data?.receipt_number}/${mar31a.data?.payment_number}, B=${mar31b.data?.receipt_number}/${mar31b.data?.payment_number}; FY2025-26 receipts before=${rc2526Before}, maxPay was ${maxPay} (prefix ${payPrefix})`);
    maxPay += 2;

    // 01-Apr-2026 (FY 2026-27) → next serial of that FY series
    const apr01 = await pay(A, dateAcct, { idempotency_key: uniq('fy2701'), amount: '1.00', payment_method: 'UPI', reference_number: `QAFY01${S}`, payment_date: '2026-04-01', allocations: [{ charge_id: charge.id, amount: '1.00' }] });
    maxRc2627 += 1; maxPay += 1;
    const mar31c = await pay(A, dateAcct, { idempotency_key: uniq('fy2631c'), amount: '1.00', payment_method: 'UPI', reference_number: `QAFY31C${S}`, payment_date: '2026-03-31', allocations: [{ charge_id: charge.id, amount: '1.00' }] });
    maxPay += 1;
    check('FEE-016', '01-Apr payment moves to the 2026-27 receipt series; 31-Mar keeps counting its own 2025-26 series (separate FY counters)', apr01.status === 201 && apr01.data?.receipt_number === rcPrefixFor('2026-27') + pad6(maxRc2627)
      && apr01.data?.payment_number === payPrefix + pad6(maxPay - 1) && mar31c.status === 201 && mar31c.data?.receipt_number === rcPrefixFor('2025-26') + '000003' && mar31c.data?.payment_number === payPrefix + pad6(maxPay),
      `01-Apr=${apr01.data?.receipt_number}/${apr01.data?.payment_number} (2026-27 max was ${maxRc2627 - 1}), 31-Mar C=${mar31c.data?.receipt_number}/${mar31c.data?.payment_number}`);
    maxRc2627 = maxRc2627; // already includes apr01

    // concurrent posts (two logged-in sessions, two servers, two accounts) → distinct consecutive numbers
    const d5 = await acctDetail(P, dateAcct); const ch5 = chargeWithRoom(d5);
    const d4 = await acctDetail(P, 4); const ch4 = chargeWithRoom(d4);
    const beforeMaxPay = maxPay; const beforeMaxRc = Math.max(maxRc2627, maxOf(await allRcNumbers(), rcPrefixFor('2026-27')));
    const [cA, cB] = await Promise.all([
      pay(A, dateAcct, { idempotency_key: uniq('concA'), amount: '1.00', payment_method: 'UPI', reference_number: `QACONCA${S}`, allocations: [{ charge_id: ch5.id, amount: '1.00' }] }),
      pay(A2, 4, { idempotency_key: uniq('concB'), amount: '1.00', payment_method: 'UPI', reference_number: `QACONCB${S}`, next_due_date: '2027-03-31', allocations: [{ charge_id: ch4.id, amount: '1.00' }] }),
    ]);
    const bothOk = cA.status === 201 && cB.status === 201;
    const paySerials = [trailingSerial(cA.data?.payment_number), trailingSerial(cB.data?.payment_number)].sort((a, b) => a - b);
    const rcSerials = [trailingSerial(cA.data?.receipt_number), trailingSerial(cB.data?.receipt_number)].sort((a, b) => a - b);
    const afterConcPays = await allPayNumbers(); const afterConcRcs = await allRcNumbers();
    check('FEE-016', 'Two concurrent posts (different sessions/servers/accounts) get distinct consecutive PAY and receipt numbers without duplicates', bothOk && cA.data?.payment_number !== cB.data?.payment_number && cA.data?.receipt_number !== cB.data?.receipt_number
      && paySerials[0] === beforeMaxPay + 1 && paySerials[1] === beforeMaxPay + 2 && rcSerials[0] === beforeMaxRc + 1 && rcSerials[1] === beforeMaxRc + 2
      && new Set(afterConcPays).size === afterConcPays.length && new Set(afterConcRcs).size === afterConcRcs.length,
      `A=${brief(cA)} ${cA.data?.payment_number}/${cA.data?.receipt_number}, B=${brief(cB)} ${cB.data?.payment_number}/${cB.data?.receipt_number}, expected PAY ${beforeMaxPay + 1}/${beforeMaxPay + 2}, RCT ${beforeMaxRc + 1}/${beforeMaxRc + 2}, unique pay=${new Set(afterConcPays).size === afterConcPays.length}, unique rcpt=${new Set(afterConcRcs).size === afterConcRcs.length}`);
    maxPay = beforeMaxPay + 2; maxRc2627 = beforeMaxRc + 2;

    // client-supplied receipt/payment numbers are ignored
    const dNow = await acctDetail(P, dateAcct); const chN = chargeWithRoom(dNow);
    const clientNum = 'QA-CLIENT-RCT-999';
    const cl1 = await pay(A, dateAcct, { idempotency_key: uniq('clientnum1'), amount: '1.00', payment_method: 'UPI', reference_number: `QACLN1${S}`, receipt_number: clientNum, payment_number: 'PAY-CLIENT-999', allocations: [{ charge_id: chN.id, amount: '1.00' }] });
    const cl2 = await pay(A, dateAcct, { idempotency_key: uniq('clientnum2'), amount: '1.00', payment_method: 'UPI', reference_number: `QACLN2${S}`, receipt_number: clientNum, payment_number: 'PAY-CLIENT-999', allocations: [{ charge_id: chN.id, amount: '1.00' }] });
    const clRows = await sql("SELECT (SELECT COUNT(*) FROM fee_receipts WHERE receipt_number = ?) AS badRc, (SELECT COUNT(*) FROM fee_payments WHERE payment_number = ?) AS badPay, (SELECT COUNT(*) FROM fee_receipts WHERE receipt_number IN (?, ?)) AS stored", [clientNum, 'PAY-CLIENT-999', cl1.data?.receipt_number, cl2.data?.receipt_number]);
    check('FEE-016', 'A client-supplied receipt/payment number cannot become authoritative: server numbers are issued, distinct and stored', cl1.status === 201 && cl2.status === 201 && cl1.data?.receipt_number !== clientNum && cl2.data?.receipt_number !== clientNum && cl1.data?.receipt_number !== cl2.data?.receipt_number
      && cl1.data?.payment_number !== 'PAY-CLIENT-999' && cl2.data?.payment_number !== 'PAY-CLIENT-999' && cl1.data?.payment_number !== cl2.data?.payment_number
      && cl1.data?.receipt_number === rcPrefixFor('2026-27') + pad6(maxRc2627 + 1) && cl2.data?.receipt_number === rcPrefixFor('2026-27') + pad6(maxRc2627 + 2)
      && Number(clRows[0].badRc) === 0 && Number(clRows[0].badPay) === 0 && Number(clRows[0].stored) === 2,
      `client receipt_number=${clientNum} -> ${cl1.data?.receipt_number} & ${cl2.data?.receipt_number}; payment_number -> ${cl1.data?.payment_number} & ${cl2.data?.payment_number}; client value rows stored=${clRows[0].badRc}/${clRows[0].badPay}`);
    maxPay += 2; maxRc2627 += 2;

    // forced rollback after number allocation: trigger fails the receipt insert inside the payment transaction
    await sql('DROP TRIGGER IF EXISTS qa_c2_fail_receipt');
    await sql("CREATE TRIGGER qa_c2_fail_receipt BEFORE INSERT ON fee_receipts FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'QA-C2 forced receipt failure'");
    const triggerExists = await sqlCount("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'qa_c2_fail_receipt'");
    const dFail = await acctDetail(P, dateAcct);
    const snapBeforeFail = { bal: dFail.account.balance, pays: await sqlCount('SELECT COUNT(*) FROM fee_payments'), rcpts: await sqlCount('SELECT COUNT(*) FROM fee_receipts'), ledger: await sqlCount('SELECT COUNT(*) FROM student_fee_ledger_entries') };
    const failKey = uniq('rollback');
    let failedPay = { status: 0, data: null };
    try {
      if (triggerExists === 1) failedPay = await pay(A, dateAcct, { idempotency_key: failKey, amount: '2.00', payment_method: 'UPI', reference_number: `QAROLL${S}`, allocations: [{ charge_id: chargeWithRoom(dFail).id, amount: '2.00' }] });
    } finally {
      await sql('DROP TRIGGER IF EXISTS qa_c2_fail_receipt');
    }
    const snapAfterFail = { bal: (await acctDetail(P, dateAcct)).account.balance, pays: await sqlCount('SELECT COUNT(*) FROM fee_payments'), rcpts: await sqlCount('SELECT COUNT(*) FROM fee_receipts'), ledger: await sqlCount('SELECT COUNT(*) FROM student_fee_ledger_entries') };
    const failRows = await sql('SELECT COUNT(*) AS c FROM fee_payments WHERE idempotency_key = ?', [failKey]);
    const nextAfterFail = await pay(A, dateAcct, { idempotency_key: uniq('afterfail'), amount: '1.00', payment_method: 'UPI', reference_number: `QAAFTERR${S}`, allocations: [{ charge_id: chargeWithRoom(dFail).id, amount: '1.00' }] });
    check('FEE-016', 'A failure after number allocation rolls the whole payment back; the rolled-back numbers are reused (no gap, no duplicate)', triggerExists === 1 && failedPay.status >= 500 && JSON.stringify(snapBeforeFail) === JSON.stringify(snapAfterFail) && Number(failRows[0].c) === 0
      && nextAfterFail.status === 201 && nextAfterFail.data?.payment_number === payPrefix + pad6(maxPay + 1) && nextAfterFail.data?.receipt_number === rcPrefixFor('2026-27') + pad6(maxRc2627 + 1),
      `trigger=${triggerExists}, forced failure=${failedPay.status}/${code(failedPay)}, rollback snapshot equal=${JSON.stringify(snapBeforeFail) === JSON.stringify(snapAfterFail)}, failed key rows=${failRows[0].c}; next=${nextAfterFail.data?.payment_number}/${nextAfterFail.data?.receipt_number} (expected ${payPrefix + pad6(maxPay + 1)} / ${rcPrefixFor('2026-27') + pad6(maxRc2627 + 1)})`);
    maxPay += 1; maxRc2627 += 1;

    // optional receipt_book_number: stored as a non-unique cross reference
    const book = `QAC2BOOK${S}`;
    const dBook = await acctDetail(P, dateAcct); const chBook = chargeWithRoom(dBook);
    const bk1 = await pay(A, dateAcct, { idempotency_key: uniq('book1'), amount: '1.00', payment_method: 'UPI', reference_number: `QABK1${S}`, receipt_book_number: book, allocations: [{ charge_id: chBook.id, amount: '1.00' }] });
    const bk2 = await pay(A, dateAcct, { idempotency_key: uniq('book2'), amount: '1.00', payment_method: 'UPI', reference_number: `QABK2${S}`, receipt_book_number: book, allocations: [{ charge_id: chBook.id, amount: '1.00' }] });
    const dBookAfter = await acctDetail(P, dateAcct);
    const bookRows = await sql('SELECT receipt_number, receipt_book_number FROM fee_receipts WHERE receipt_book_number = ?', [book]);
    const idx = await sql("SELECT INDEX_NAME, NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fee_receipts' AND COLUMN_NAME = 'receipt_book_number'");
    check('FEE-016', 'Optional receipt_book_number is stored as a non-unique cross-reference', bk1.status === 201 && bk2.status === 201 && bk1.data?.receipt_book_number === book && bk2.data?.receipt_book_number === book && bk1.data?.receipt_number !== bk2.data?.receipt_number
      && bookRows.length === 2 && bookRows.every((r) => r.receipt_book_number === book) && dBookAfter.receipts.filter((r) => r.receipt_number === bk1.data?.receipt_number || r.receipt_number === bk2.data?.receipt_number).every((r) => r.receipt_book_number === book)
      && (idx.length === 0 || idx.every((i) => Number(i.NON_UNIQUE) === 1)),
      `two receipts ${bk1.data?.receipt_number} & ${bk2.data?.receipt_number} both carry book=${book}; DB rows=${bookRows.length}; receipt_book_number index=${JSON.stringify(idx)}`);
    maxPay += 2; maxRc2627 += 2;

    // whole-number-series integrity: MIS prefix, unique, no gaps per series
    const pays = await allPayNumbers(); const rcs = await allRcNumbers();
    const byPrefix = (arr, prefix) => arr.filter((n) => String(n).startsWith(prefix)).map(trailingSerial).sort((a, b) => a - b);
    const paySerialsAll = byPrefix(pays, payPrefix);
    const gapFree = (serials) => serials.every((v, i) => i === 0 || v === serials[i - 1] + 1);
    const rcs2627 = byPrefix(rcs, rcPrefixFor('2026-27')); const rcs2526 = byPrefix(rcs, rcPrefixFor('2025-26'));
    check('FEE-016', 'Institute-wide PAY and per-FY receipt series are gapless, unique and MIS-coded after the concurrency/rollback steps', pays.every((n) => n.startsWith(payPrefix)) && rcs.every((n) => /^RCT\/[A-Z0-9]+\/\d{4}-\d{2}\/\d{6}$/.test(n) && n.startsWith(`RCT/${misCode}/`))
      && new Set(pays).size === pays.length && new Set(rcs).size === rcs.length && gapFree(paySerialsAll) && gapFree(rcs2627) && gapFree(rcs2526) && paySerialsAll[0] === 1 && rcs2627[0] === 1 && rcs2526[0] === 1,
      `PAY serials ${paySerialsAll[0]}..${paySerialsAll[paySerialsAll.length - 1]} n=${paySerialsAll.length} gapFree=${gapFree(paySerialsAll)}; RCT 2026-27 ${rcs2627[0]}..${rcs2627[rcs2627.length - 1]} n=${rcs2627.length} gapFree=${gapFree(rcs2627)}; RCT 2025-26 ${rcs2526.join(',')}; unique=${new Set(pays).size === pays.length && new Set(rcs).size === rcs.length}`);
    facts.maxPayAfterFEE016 = maxPay; facts.maxRc2627AfterFEE016 = maxRc2627;
  }

  // =====================================================================
  // FEE-008 — Concurrent opening/retry cannot create duplicate accounts
  // =====================================================================
  {
    const chargeCountBefore = await sqlCount('SELECT COUNT(*) FROM student_fee_charges');
    const ledgerBefore = await sqlCount('SELECT COUNT(*) FROM student_fee_ledger_entries');
    const accountsBefore = await sqlCount('SELECT COUNT(*) FROM student_fee_accounts');
    const openedAuditBefore = await sqlCount("SELECT COUNT(*) FROM auth_audit_logs WHERE event_code = 'FEE_ACCOUNT_OPENED'");
    const noAcct3 = await P.get(`${INST}/enrollments/3/fee-account`);
    check('FEE-008', 'Precondition: enrollment 3 has no fee account before the concurrent open', noAcct3.status === 404 && code(noAcct3) === 'FEE_ACCOUNT_NOT_FOUND', `GET enrollment 3 fee-account=${brief(noAcct3)}`);

    // two simultaneous open calls (two sessions, two servers) for enrollment 3
    const [o1, o2] = await Promise.all([
      P.post(`${INST}/enrollments/3/fee-account`, {}),
      P2.post(`${INST}/enrollments/3/fee-account`, {}),
    ]);
    const statuses = [o1.status, o2.status].sort((a, b) => a - b);
    const winner = o1.status === 201 ? o1 : o2; const loser = o1.status === 201 ? o2 : o1;
    const acct3 = await P.get(`${INST}/enrollments/3/fee-account`);
    const acct3Id = Number(winner.data?.id ?? acct3.data?.id ?? 0);
    const d3 = acct3.status === 200 ? await acctDetail(P, acct3Id) : null;
    const db3 = (await sql('SELECT id, enrollment_id, fee_structure_id, account_status FROM student_fee_accounts WHERE enrollment_id = 3'))[0];
    const charges3 = await sql('SELECT id, fee_head_id, amount FROM student_fee_charges WHERE student_fee_account_id = ? ORDER BY id', [acct3Id]);
    const chargesLedger3 = await sql("SELECT id, source_id, debit_amount FROM student_fee_ledger_entries WHERE student_fee_account_id = ? AND entry_type = 'CHARGE' ORDER BY id", [acct3Id]);
    const openedAuditAfter = await sqlCount("SELECT COUNT(*) FROM auth_audit_logs WHERE event_code = 'FEE_ACCOUNT_OPENED'");
    check('FEE-008', 'Two simultaneous open-account calls: exactly one account (201), the other is a clean duplicate error (409), no extra rows', statuses[0] === 201 && statuses[1] === 409 && code(loser) === 'FEE_ACCOUNT_EXISTS'
      && winner.data?.id && Number(acct3Id) === Number(winner.data.id) && db3 && Number(db3.fee_structure_id) === Number(activeStruct.id)
      && (await sqlCount('SELECT COUNT(*) FROM student_fee_accounts WHERE enrollment_id = 3')) === 1
      && charges3.length === expectedChargeLines.length && charges3.every((c) => Number(c.amount) > 0)
      && chargesLedger3.length === expectedChargeLines.length && Number(sumAmount(chargesLedger3, 'debit_amount')) === expectedTotal
      && d3?.account.balance === money(expectedTotal) && d3?.charges.length === expectedChargeLines.length
      && openedAuditAfter === openedAuditBefore + 1,
      `statuses=${statuses.join('/')}, winner id=${winner.data?.id}, loser=${brief(loser)}, structure#${db3?.fee_structure_id} (expected ${activeStruct.id}), charges=${charges3.length} (${charges3.map((c) => c.amount).join('+')}), ledger CHARGE=${chargesLedger3.length}, balance=${d3?.account.balance}, FEE_ACCOUNT_OPENED delta=${openedAuditAfter - openedAuditBefore}`);
    facts.acct3 = acct3Id;

    // retry after the duplicate response: same clean error, no extra rows
    const retry3 = await P.post(`${INST}/enrollments/3/fee-account`, {});
    check('FEE-008', 'Retrying the open-account call after the duplicate response is refused and creates nothing', retry3.status === 409 && code(retry3) === 'FEE_ACCOUNT_EXISTS'
      && (await sqlCount('SELECT COUNT(*) FROM student_fee_accounts WHERE enrollment_id = 3')) === 1
      && (await sqlCount('SELECT COUNT(*) FROM student_fee_charges WHERE student_fee_account_id = ?', [acct3Id])) === charges3.length,
      `retry=${brief(retry3)}, accounts for enrollment 3=${await sqlCount('SELECT COUNT(*) FROM student_fee_accounts WHERE enrollment_id = 3')}, charges=${await sqlCount('SELECT COUNT(*) FROM student_fee_charges WHERE student_fee_account_id = ?', [acct3Id])}`);

    // approval retry on an already-approved admission
    const enrollBeforeRetry = await sqlCount('SELECT COUNT(*) FROM enrollments');
    const acctBeforeRetry = await sqlCount('SELECT COUNT(*) FROM student_fee_accounts');
    const appRetry = await P.post(`${INST}/admissions/12/decision`, { decision: 'APPROVED' });
    check('FEE-008', 'Approving an already-approved admission again is refused (domain retry) with no new enrollment/account', appRetry.status === 409 && code(appRetry) === 'INVALID_ADMISSION_TRANSITION'
      && (await sqlCount('SELECT COUNT(*) FROM enrollments')) === enrollBeforeRetry && (await sqlCount('SELECT COUNT(*) FROM student_fee_accounts')) === acctBeforeRetry
      && (await sqlCount('SELECT COUNT(*) FROM enrollments WHERE admission_id = 12')) === 1,
      `repeat approval admission 12=${brief(appRetry)}, enrollments ${enrollBeforeRetry}->${await sqlCount('SELECT COUNT(*) FROM enrollments')}, accounts ${acctBeforeRetry}->${await sqlCount('SELECT COUNT(*) FROM student_fee_accounts')}`);

    // approval/open race: two simultaneous approvals of one PENDING admission
    const enrAdm3Before = await sqlCount('SELECT COUNT(*) FROM enrollments WHERE admission_id = 3');
    if (enrAdm3Before === 0) {
      const [d1, d2] = await Promise.all([
        P.post(`${INST}/admissions/3/decision`, { decision: 'APPROVED' }),
        P2.post(`${INST}/admissions/3/decision`, { decision: 'APPROVED' }),
      ]);
      const dStatuses = [d1.status, d2.status].sort((a, b) => a - b);
      const dWin = d1.status === 200 ? d1 : d2; const dLose = d1.status === 200 ? d2 : d1;
      const enrRow = (await sql('SELECT id, status FROM enrollments WHERE admission_id = 3'))[0];
      const dAcct = enrRow ? (await sql('SELECT id, fee_structure_id, account_status FROM student_fee_accounts WHERE enrollment_id = ?', [enrRow.id]))[0] : null;
      const dCharges = dAcct ? await sql('SELECT amount, fee_head_id FROM student_fee_charges WHERE student_fee_account_id = ?', [dAcct.id]) : [];
      const dLedger = dAcct ? await sql("SELECT debit_amount FROM student_fee_ledger_entries WHERE student_fee_account_id = ? AND entry_type = 'CHARGE'", [dAcct.id]) : [];
      check('FEE-008', 'Approval/open race: two simultaneous approvals of one PENDING admission produce one enrollment, one account with one charge set and one matching ledger set', dStatuses[0] === 200 && dStatuses[1] === 409 && dWin.data?.fee_account?.status === 'OPENED'
        && enrRow && Number((await sqlCount('SELECT COUNT(*) FROM enrollments WHERE admission_id = 3'))) === 1 && dAcct && Number(dAcct.fee_structure_id) === Number(activeStruct.id)
        && dCharges.length === expectedChargeLines.length && dLedger.length === expectedChargeLines.length && Number(sumAmount(dLedger, 'debit_amount')) === expectedTotal
        && ['INVALID_ADMISSION_TRANSITION', 'ENROLLMENT_EXISTS', 'ADMISSION_CONFLICT', 'DATA_CONFLICT'].includes(code(dLose)),
        `approve statuses=${dStatuses.join('/')}, loser=${brief(dLose)}, winner fee_account=${JSON.stringify(dWin.data?.fee_account)}, enrollments=${await sqlCount('SELECT COUNT(*) FROM enrollments WHERE admission_id = 3')}, account=${dAcct?.id} charges=${dCharges.length} ledger=${dLedger.length}`);
    } else {
      check('FEE-008', 'Approval/open race: two simultaneous approvals of one PENDING admission produce one enrollment, one account with one charge set and one matching ledger set', false, 'precondition: admission 3 already had an enrollment before the race');
    }

    // forced failure at the first charge insert → whole account transaction rolled back, enrollment retryable
    const beforeFail = { acct: await sqlCount('SELECT COUNT(*) FROM student_fee_accounts'), charges: await sqlCount('SELECT COUNT(*) FROM student_fee_charges'), ledger: await sqlCount('SELECT COUNT(*) FROM student_fee_ledger_entries'), openAudit: await sqlCount("SELECT COUNT(*) FROM auth_audit_logs WHERE event_code = 'FEE_ACCOUNT_OPENED'") };
    await sql('DROP TRIGGER IF EXISTS qa_c2_fail_charge');
    await sql("CREATE TRIGGER qa_c2_fail_charge BEFORE INSERT ON student_fee_charges FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'QA-C2 forced charge failure'");
    const trig2 = await sqlCount("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'qa_c2_fail_charge'");
    let forced4 = { status: 0, data: null };
    try {
      if (trig2 === 1) forced4 = await P.post(`${INST}/enrollments/4/fee-account`, {});
    } finally {
      await sql('DROP TRIGGER IF EXISTS qa_c2_fail_charge');
    }
    const afterFail = { acct: await sqlCount('SELECT COUNT(*) FROM student_fee_accounts'), charges: await sqlCount('SELECT COUNT(*) FROM student_fee_charges'), ledger: await sqlCount('SELECT COUNT(*) FROM student_fee_ledger_entries'), openAudit: await sqlCount("SELECT COUNT(*) FROM auth_audit_logs WHERE event_code = 'FEE_ACCOUNT_OPENED'") };
    const acct4Lookup = await P.get(`${INST}/enrollments/4/fee-account`);
    check('FEE-008', 'A forced failure while inserting the first charge rolls back the account insert, charges, ledger and audit; the enrollment stays retryable', trig2 === 1 && forced4.status >= 500 && JSON.stringify(beforeFail) === JSON.stringify(afterFail)
      && (await sqlCount('SELECT COUNT(*) FROM student_fee_accounts WHERE enrollment_id = 4')) === 0 && acct4Lookup.status === 404,
      `trigger=${trig2}, forced open=${brief(forced4)}, counts before=${JSON.stringify(beforeFail)} after=${JSON.stringify(afterFail)}, enrollment 4 fee-account=${brief(acct4Lookup)}`);
    const retry4 = await P.post(`${INST}/enrollments/4/fee-account`, {});
    const acct4Id = Number(retry4.data?.id || 0);
    const d4 = acct4Id ? await acctDetail(P, acct4Id) : null;
    const ch4rows = acct4Id ? await sql('SELECT amount, fee_head_id FROM student_fee_charges WHERE student_fee_account_id = ?', [acct4Id]) : [];
    const l4rows = acct4Id ? await sql("SELECT debit_amount FROM student_fee_ledger_entries WHERE student_fee_account_id = ? AND entry_type = 'CHARGE'", [acct4Id]) : [];
    check('FEE-008', 'After the rollback the same enrollment can be opened successfully exactly once', retry4.status === 201 && d4 && Number(d4.account.fee_structure_id) === Number(activeStruct.id) && d4.account.balance === money(expectedTotal) && d4.charges.length === expectedChargeLines.length && ch4rows.length === expectedChargeLines.length && l4rows.length === expectedChargeLines.length
      && (await sqlCount('SELECT COUNT(*) FROM student_fee_accounts WHERE enrollment_id = 4')) === 1,
      `retry=${brief(retry4)} acct#${acct4Id}, charges=${ch4rows.length}, ledger=${l4rows.length}, balance=${d4?.account.balance}, accounts for enrollment 4=${await sqlCount('SELECT COUNT(*) FROM student_fee_accounts WHERE enrollment_id = 4')}`);
    facts.acct4 = acct4Id;
  }

  // =====================================================================
  // FEE-031 — Account close/reopen rules preserve balance/due-date invariants
  // =====================================================================
  {
    const d3a = await acctDetail(P, 3);
    facts.acct3BeforeClose = { status: d3a.account.account_status, balance: d3a.account.balance, due: d3a.account.next_due_date };
    const closeNonZero = await P.post(`${INST}/fee-accounts/3/close`, {});
    const d3b = await acctDetail(P, 3);
    check('FEE-031', 'Closing an account with a nonzero ledger balance is refused and leaves it OPEN', closeNonZero.status === 409 && code(closeNonZero) === 'FEE_ACCOUNT_BALANCE_INVALID' && d3b.account.account_status === 'OPEN' && d3b.account.balance === d3a.account.balance,
      `close with balance ${d3a.account.balance}: ${brief(closeNonZero)}, status=${d3b.account.account_status}`);

    // settle account 3 in full (non-cash, no drawer needed)
    const c3 = sortById(d3a.charges);
    const allocations3 = c3.map((c) => ({ charge_id: c.id, amount: money(outstanding(c)) }));
    const settle3 = await pay(A, 3, { idempotency_key: uniq('settle3'), amount: money(outstanding(c3[0]) + outstanding(c3[1])), payment_method: 'UPI', reference_number: `QASETTLE3${S}`, allocations: allocations3 });
    const d3s = await acctDetail(P, 3);
    check('FEE-031', 'Settling the account in full clears its balance and next due date', settle3.status === 201 && d3s.account.balance === '0.00' && d3s.account.next_due_date === null && settle3.data?.balance === '0.00',
      `settle=${brief(settle3)}, balance=${d3s.account.balance}, next_due_date=${d3s.account.next_due_date}`);

    // zero balance WITH a due date (fixture) → close refused until the due date is cleared
    await sql("UPDATE student_fee_accounts SET next_due_date = '2027-01-15' WHERE id = 3 AND institute_id = 1");
    const d3due = await acctDetail(P, 3);
    const closeWithDue = await P.post(`${INST}/fee-accounts/3/close`, {});
    const d3due2 = await acctDetail(P, 3);
    await sql('UPDATE student_fee_accounts SET next_due_date = NULL WHERE id = 3 AND institute_id = 1');
    check('FEE-031', 'Closing a zero-balance account that still has a next due date is refused (due date must be cleared)', d3due.account.next_due_date === '2027-01-15' && d3due.account.balance === '0.00' && closeWithDue.status === 409 && code(closeWithDue) === 'FEE_ACCOUNT_BALANCE_INVALID' && d3due2.account.account_status === 'OPEN',
      `balance=0.00 due=2027-01-15 fixture -> close=${brief(closeWithDue)}, status=${d3due2.account.account_status}`);

    // close zero/no-due
    const closeOk = await P.post(`${INST}/fee-accounts/3/close`, {});
    const d3c = await acctDetail(P, 3);
    const ledBefore = await sqlCount('SELECT COUNT(*) FROM student_fee_ledger_entries WHERE student_fee_account_id = 3');
    const closedPay = await pay(A, 3, { idempotency_key: uniq('closedpay'), amount: '1.00', payment_method: 'UPI', reference_number: `QACLOSED${S}`, allocations: [{ charge_id: c3[0].id, amount: '1.00' }] });
    const closedWaiver = await A.post(`${INST}/fee-waivers`, { fee_account_id: 3, amount: '1.00', reason: 'QA closed account waiver attempt' });
    const d3d = await acctDetail(P, 3);
    check('FEE-031', 'A settled, no-due account closes; while CLOSED new postings are rejected and nothing changes', closeOk.status === 200 && closeOk.data?.account_status === 'CLOSED' && d3c.account.account_status === 'CLOSED'
      && closedPay.status === 409 && code(closedPay) === 'FEE_ACCOUNT_CLOSED' && closedWaiver.status === 409 && code(closedWaiver) === 'FEE_ACCOUNT_UNAVAILABLE'
      && d3d.account.balance === '0.00' && d3d.account.account_status === 'CLOSED' && (await sqlCount('SELECT COUNT(*) FROM student_fee_ledger_entries WHERE student_fee_account_id = 3')) === ledBefore && d3d.payments.length === d3c.payments.length,
      `close=${brief(closeOk)} -> ${d3c.account.account_status}; payment on closed=${brief(closedPay)}; waiver on closed=${brief(closedWaiver)}; ledger entries ${ledBefore}->${await sqlCount('SELECT COUNT(*) FROM student_fee_ledger_entries WHERE student_fee_account_id = 3')}`);

    // reopen: authority, reason, date on settled account, then valid
    const adminReopen = await A.post(`${INST}/fee-accounts/3/reopen`, { reason: 'QA admin reopen attempt' });
    const blankReason = await P.post(`${INST}/fee-accounts/3/reopen`, { reason: '   ' });
    const dateOnSettled = await P.post(`${INST}/fee-accounts/3/reopen`, { reason: 'QA reopen settled account with a due date', next_due_date: '2027-02-01' });
    const d3e = await acctDetail(P, 3);
    check('FEE-031', 'Reopen requires fees.sensitive and a reason; a due date on a settled account is refused DUE_DATE_BALANCE_MISMATCH', adminReopen.status === 403 && code(adminReopen) === 'INSTITUTE_ACCESS_DENIED' && blankReason.status === 422 && code(blankReason) === 'VALIDATION_FAILED'
      && dateOnSettled.status === 409 && code(dateOnSettled) === 'DUE_DATE_BALANCE_MISMATCH' && d3e.account.account_status === 'CLOSED',
      `admin=${brief(adminReopen)}, blankReason=${brief(blankReason)}, dateOnSettled=${brief(dateOnSettled)}, status still=${d3e.account.account_status}`);

    const reopenReason3 = 'QA C2 reopen settled account with reason';
    const reopen3 = await P.post(`${INST}/fee-accounts/3/reopen`, { reason: reopenReason3 });
    const d3f = await acctDetail(P, 3);
    const dueEntry3 = d3f.due_updates.find((u) => u.change_source === 'MANUAL' && u.reason === reopenReason3);
    const auditClosed = await auditCount(P, 'FEE_ACCOUNT_CLOSED', auditBase);
    const auditReopened = await auditCount(P, 'FEE_ACCOUNT_REOPENED', auditBase);
    check('FEE-031', 'Principal reopens the settled account with a reason: OPEN with no due date; the reason is recorded in history and audited', reopen3.status === 200 && d3f.account.account_status === 'OPEN' && d3f.account.next_due_date === null && d3f.account.balance === '0.00'
      && dueEntry3 && dueEntry3.previous_due_date === null && dueEntry3.next_due_date === null && dueEntry3.updated_by === 'qaprincipal' && dueEntry3.created_at && auditClosed >= 1 && auditReopened >= 1,
      `reopen=${brief(reopen3)}, status=${d3f.account.account_status}, next_due_date=${d3f.account.next_due_date}, history=${JSON.stringify(dueEntry3)}, audit closed/reopened=${auditClosed}/${auditReopened}`);

    const dueOnSettled = await P.post(`${INST}/fee-accounts/3/due-date`, { next_due_date: '2027-02-01', reason: 'QA due date on settled account' });
    const d3g = await acctDetail(P, 3);
    check('FEE-031', 'A reopened settled account still rejects a due date (DUE_DATE_BALANCE_MISMATCH)', dueOnSettled.status === 409 && code(dueOnSettled) === 'DUE_DATE_BALANCE_MISMATCH' && d3g.account.next_due_date === null,
      `due-date on settled=${brief(dueOnSettled)}, next_due_date=${d3g.account.next_due_date}`);

    // legacy CLOSED-with-debit fixture (account 4) via the QA SQL bridge
    const d4a = await acctDetail(P, 4);
    await sql("UPDATE student_fee_accounts SET account_status = 'CLOSED', next_due_date = NULL WHERE id = 4 AND institute_id = 1");
    const d4b = await acctDetail(P, 4);
    const adminReopen4 = await A.post(`${INST}/fee-accounts/4/reopen`, { reason: 'QA admin legacy reopen' });
    const noDate4 = await P.post(`${INST}/fee-accounts/4/reopen`, { reason: 'QA legacy reopen without a due date' });
    const early4 = await P.post(`${INST}/fee-accounts/4/reopen`, { reason: 'QA legacy reopen with early date', next_due_date: '2020-01-01' });
    const badDate4 = await P.post(`${INST}/fee-accounts/4/reopen`, { reason: 'QA legacy reopen with invalid date', next_due_date: 'not-a-date' });
    const d4c = await acctDetail(P, 4);
    check('FEE-031', 'Legacy CLOSED-with-debit: reopen needs Principal + valid due date (NEXT_DUE_DATE_REQUIRED / date bounds); refusals keep it CLOSED', d4a.account.account_status === 'OPEN' && d4b.account.account_status === 'CLOSED' && Number(d4b.account.balance) > 0
      && adminReopen4.status === 403 && code(adminReopen4) === 'INSTITUTE_ACCESS_DENIED' && noDate4.status === 422 && code(noDate4) === 'NEXT_DUE_DATE_REQUIRED'
      && early4.status === 422 && code(early4) === 'DUE_DATE_BEFORE_ACCOUNT_OPENED' && badDate4.status === 422 && code(badDate4) === 'VALIDATION_FAILED' && d4c.account.account_status === 'CLOSED',
      `legacy balance=${d4b.account.balance}; admin=${brief(adminReopen4)}, noDate=${brief(noDate4)}, earlyDate=${brief(early4)}, invalidDate=${brief(badDate4)}, status=${d4c.account.account_status}`);

    const legacyReason4 = 'QA C2 reopen legacy closed account carrying a debit';
    const reopen4 = await P.post(`${INST}/fee-accounts/4/reopen`, { reason: legacyReason4, next_due_date: '2027-03-31' });
    const d4d = await acctDetail(P, 4);
    const dueEntry4 = d4d.due_updates.find((u) => u.change_source === 'MANUAL' && u.reason === legacyReason4);
    const again4 = await P.post(`${INST}/fee-accounts/4/reopen`, { reason: 'QA reopen an already OPEN account' });
    check('FEE-031', 'Legacy outstanding account reopens with a valid due date; the balance is preserved and the reason is in the due-date history', reopen4.status === 200 && d4d.account.account_status === 'OPEN' && d4d.account.next_due_date === '2027-03-31' && d4d.account.balance === d4b.account.balance
      && dueEntry4 && dueEntry4.previous_due_date === null && dueEntry4.next_due_date === '2027-03-31' && dueEntry4.updated_by === 'qaprincipal' && dueEntry4.created_at && again4.status === 409 && code(again4) === 'FEE_ACCOUNT_STATE_INVALID',
      `reopen=${brief(reopen4)}, status=${d4d.account.account_status}, due=${d4d.account.next_due_date}, balance=${d4d.account.balance}, history=${JSON.stringify(dueEntry4)}, reopenAgain=${brief(again4)}`);

    // a reopened account accepts postings again
    const ch4 = chargeWithRoom(d4d);
    const afterReopenPay = await pay(A, 4, { idempotency_key: uniq('afterreopen'), amount: '1.00', payment_method: 'UPI', reference_number: `QAOPEN4${S}`, allocations: [{ charge_id: ch4.id, amount: '1.00' }] });
    const d4e = await acctDetail(P, 4);
    check('FEE-031', 'A reopened account accepts new postings again (balance/ledger move by the posted amount only)', afterReopenPay.status === 201 && Number(d4e.account.balance) === Number(d4d.account.balance) - 1 && d4e.account.next_due_date === '2027-03-31',
      `payment after reopen=${brief(afterReopenPay)}, balance ${d4d.account.balance}->${d4e.account.balance}, due=${d4e.account.next_due_date}`);
  }

  // =====================================================================
  // FEE-032 — Receipt and payment snapshots are immutable; voiding preserves evidence
  // =====================================================================
  {
    const before = await acctDetail(P, 1);
    const charge = chargeWithRoom(before);
    const book = `QAC2SNAP${S}`;
    const snapKey = uniq('snapupi');
    const s1 = await pay(A, 1, { idempotency_key: snapKey, amount: '30.00', payment_method: 'UPI', reference_number: `QASNAP${S}`, receipt_book_number: book, allocations: [{ charge_id: charge.id, amount: '30.00' }] });
    const s2 = await pay(A, 1, { idempotency_key: uniq('snapcash'), amount: '25.00', payment_method: 'CASH', reference_number: `QASNAPCASH${S}`, receipt_book_number: book, allocations: [{ charge_id: charge.id, amount: '25.00' }] });
    if (s1.status !== 201 || s2.status !== 201) throw new Error(`FEE-032: snapshot payments failed ${brief(s1)} ${brief(s2)}`);
    const s1Id = Number(s1.data.id); const s2Id = Number(s2.data.id);
    const snap = async () => {
      const d = await acctDetail(P, 1);
      const rc = await A.get(`${INST}/fee-receipts?limit=100`);
      const reg = (rc.data?.data || []).find((r) => Number(r.payment_id) === s1Id);
      return { d, reg };
    };
    const { d: d0, reg: reg0 } = await snap();
    const rc1 = d0.receipts.find((r) => Number(r.payment_id) === s1Id);
    const rc2 = d0.receipts.find((r) => Number(r.payment_id) === s2Id);
    const pm1 = d0.payments.find((p) => Number(p.id) === s1Id);
    const pm2 = d0.payments.find((p) => Number(p.id) === s2Id);
    const match = (rc, pm) => rc && pm && rc.received_amount === pm.amount && rc.payment_method === pm.payment_method && (rc.payment_reference ?? null) === (pm.reference_number ?? null) && rc.issued_at === pm.payment_date && (rc.receipt_book_number ?? null) === (pm.receipt_book_number ?? null) && Number(rc.payment_id) === Number(pm.id) && Number(rc.payment_id) === Number(pm.id);
    const r1 = d0.receipts.find((r) => Number(r.payment_id) === s1Id);
    check('FEE-032', 'Receipt snapshot exactly matches the posted payment at issuance (amount, method, reference, date, book number, payment link) for cash and non-cash', match(rc1, pm1) && match(rc2, pm2) && rc1.receipt_number === s1.data.receipt_number && rc2.receipt_number === s2.data.receipt_number && rc1.status === 'ISSUED' && rc2.status === 'ISSUED'
      && reg0 && reg0.receipt_number === rc1.receipt_number && reg0.payment_number === pm1.payment_number && reg0.issued_by === A.user.username && reg0.status === 'ISSUED',
      `UPI rc=${rc1.receipt_number} amount=${rc1.received_amount}/${pm1.amount} method=${rc1.payment_method}/${pm1.payment_method} ref=${rc1.payment_reference}/${pm1.reference_number} issued=${rc1.issued_at}/${pm1.payment_date} book=${rc1.receipt_book_number}/${pm1.receipt_book_number} issued_by=${reg0?.issued_by}; CASH rc=${rc2.receipt_number} amount=${rc2.received_amount}/${pm2.amount} book=${rc2.receipt_book_number}`);
    const snapFields = (rc) => JSON.stringify([rc.receipt_number, rc.receipt_book_number, rc.received_amount, rc.payment_method, rc.payment_reference, rc.issued_at, rc.payment_id, rc.student_fee_account_id]);
    const snap1Before = snapFields(rc1);
    facts.fee032 = { s1Id, s2Id, rc1Id: rc1.id, rc2Id: rc2.id, rc1Number: rc1.receipt_number, rc2Number: rc2.receipt_number, pm1Number: pm1.payment_number };

    // concurrent reads/prints keep the same snapshot
    const reads = await Promise.all([0, 1, 2, 3, 4, 5].map((i) => (i % 2 === 0 ? P.get(`${INST}/fee-accounts/1`) : P2.get(`${INST}/fee-accounts/1`, API_BASE_2))));
    const snapshotsEqual = reads.every((r) => r.status === 200 && snapFields(r.data.data.receipts.find((x) => Number(x.payment_id) === s1Id)) === snap1Before);
    check('FEE-032', 'Concurrent reads/prints of the receipt return the identical snapshot', snapshotsEqual, `6 parallel GETs on both servers; all equal=${snapshotsEqual}`);

    // reverse the UPI payment
    const revReason = 'QA C2 receipt snapshot reversal reason';
    const revReq = await A.post(`${INST}/payment-reversals`, { payment_id: s1Id, reason: revReason });
    if (revReq.status !== 201) throw new Error('FEE-032: reversal request failed ' + brief(revReq) + ' ' + JSON.stringify(revReq.data).slice(0, 200));
    const revId = Number(revReq.data.id);
    await P.refreshStepUp();
    const revApprove = await P.post(`${INST}/payment-reversals/${revId}/decision`, { decision: 'APPROVED' });
    await A.refreshStepUp();
    const revExec = await A.post(`${INST}/payment-reversals/${revId}/execute`, {});
    if (revExec.status !== 200) throw new Error('FEE-032: reversal execute failed ' + brief(revExec) + ' ' + JSON.stringify(revExec.data).slice(0, 200));
    const { d: d1, reg: reg1 } = await snap();
    const rc1v = d1.receipts.find((r) => Number(r.payment_id) === s1Id);
    const pm1v = d1.payments.find((p) => Number(p.id) === s1Id);
    const rc2v = d1.receipts.find((r) => Number(r.payment_id) === s2Id);
    const pm2v = d1.payments.find((p) => Number(p.id) === s2Id);
    const revLedger = d1.ledger.find((l) => l.entry_type === 'REVERSAL' && Number(l.source_id) === revId);
    const origPayLedger = d1.ledger.find((l) => l.entry_type === 'PAYMENT' && Number(l.source_id) === s1Id);
    check('FEE-032', 'After reversal the original receipt keeps every snapshot field; it becomes VOID with reason/void time and audit, and the original payment keeps its values with status REVERSED', snapFields(rc1v) === snap1Before && rc1v.status === 'VOID' && rc1v.voided_at && rc1v.void_reason === revReason
      && pm1v.status === 'REVERSED' && pm1v.amount === pm1.amount && pm1v.payment_method === pm1.payment_method && pm1v.reference_number === pm1.reference_number && pm1v.payment_date === pm1.payment_date && pm1v.payment_number === pm1.payment_number
      && revLedger && revLedger.debit_amount === '30.00' && origPayLedger && origPayLedger.credit_amount === '30.00' && origPayLedger.posted_at === pm1.payment_date
      && snapFields(rc2v) === snapFields(rc2) && rc2v.status === 'ISSUED' && pm2v.status === 'POSTED',
      `receipt ${rc1v.receipt_number}: status ${rc1.status}->${rc1v.status}, snapshot unchanged=${snapFields(rc1v) === snap1Before}, voided_at=${rc1v.voided_at}, void_reason="${rc1v.void_reason}", payment status=${pm1v.status}, reversal ledger=${revLedger?.debit_amount}, untouched cash receipt=${rc2v?.status}`);
    check('FEE-032', 'Audit records the void-causing reversal execution (actor Preserved with the original)', (await auditCount(P, 'FEE_REVERSAL_EXECUTED', auditBase)) >= 1, `FEE_REVERSAL_EXECUTED events this run=${await auditCount(P, 'FEE_REVERSAL_EXECUTED', auditBase)}`);

    // reports link the void receipt to the original payment without losing evidence
    const regRow1 = reg1;
    const payReg = (await A.get(`${INST}/fee-payments?limit=100`)).data?.data || [];
    const payRow1 = payReg.find((p) => Number(p.id) === s1Id);
    check('FEE-032', 'Receipt and payment reports link the VOID receipt to its original payment/number without losing evidence', reg1 && reg1.status === 'VOID' && reg1.void_reason === revReason && reg1.payment_id === s1Id && reg1.payment_number === pm1.payment_number && reg1.receipt_number === rc1.receipt_number && reg1.received_amount === '30.00' && reg1.payment_reference === `QASNAP${S}`
      && payRow1 && payRow1.status === 'REVERSED' && payRow1.receipt_number === rc1.receipt_number && payRow1.receipt_status === 'VOID' && payRow1.void_reason === revReason && payRow1.amount === '30.00',
      `receipt registry: ${reg1?.status} payment#${reg1?.payment_id} ${reg1?.payment_number} ${reg1?.receipt_number} ${reg1?.received_amount}; payment registry: status=${payRow1?.status} receipt=${payRow1?.receipt_number}/${payRow1?.receipt_status} void_reason="${payRow1?.void_reason}"`);

    // no normal API surface can edit/delete a receipt/payment snapshot or rewrite a number
    const attacks = [
      ['PUT', `${INST}/fee-receipts/${rc1.id}`, { received_amount: '1.00', receipt_number: 'RCT/HACK/999999' }],
      ['PATCH', `${INST}/fee-receipts/${rc1.id}`, { receipt_number: 'RCT/HACK/999999' }],
      ['DELETE', `${INST}/fee-receipts/${rc1.id}`, undefined],
      ['POST', `${INST}/fee-receipts/${rc1.id}/update`, { received_amount: '1.00' }],
      ['POST', `${INST}/fee-receipts/${rc1.id}/void`, { reason: 'rewrite via void endpoint' }],
      ['PUT', `${INST}/fee-accounts/1/receipts`, { receipt_number: 'RCT/HACK/999999' }],
      ['POST', `${INST}/fee-accounts/1/receipts`, { receipt_number: 'RCT/HACK/999999' }],
      ['PUT', `${INST}/fee-payments/${s1Id}`, { amount: '1.00' }],
      ['PATCH', `${INST}/fee-payments/${s1Id}`, { payment_number: 'PAY/HACK/999999' }],
      ['DELETE', `${INST}/fee-payments/${s1Id}`, undefined],
      ['POST', `${INST}/fee-accounts/1/payments/${s1Id}/update`, { amount: '1.00' }],
      ['DELETE', `${INST}/fee-accounts/1/payments/${s1Id}`, undefined],
    ];
    const attackResults = [];
    for (const [method, p, body] of attacks) attackResults.push([method, p.replace(INST, ''), await P.req(p, { method, body })]);
    const { d: d2, reg: reg2 } = await snap();
    const rc1x = d2.receipts.find((r) => Number(r.payment_id) === s1Id);
    const pm1x = d2.payments.find((p) => Number(p.id) === s1Id);
    const rc2x = d2.receipts.find((r) => Number(r.payment_id) === s2Id);
    check('FEE-032', 'No normal API can edit/delete a historical receipt/payment snapshot, rewrite a number, or re-void a receipt', attackResults.every(([, , r]) => r.status >= 400 && r.status < 500)
      && snapFields(rc1x) === snap1Before && rc1x.status === 'VOID' && rc1x.void_reason === revReason && pm1x.status === 'REVERSED' && pm1x.amount === '30.00' && pm1x.payment_number === pm1.payment_number && pm1x.receipt_number === pm1.receipt_number
      && snapFields(rc2x) === snapFields(rc2) && rc2x.status === 'ISSUED' && reg2?.receipt_number === rc1.receipt_number,
      `12 mutation attempts all 4xx=${attackResults.every(([, , r]) => r.status >= 400 && r.status < 500)}: ${attackResults.map(([m, p, r]) => `${m} ${p}=${brief(r)}`).join('; ')}; snapshot unchanged=${snapFields(rc1x) === snap1Before}`);
  }

  // =====================================================================
  // FEE-022 — Principal can cancel only unexecuted refunds/reversals with a reason
  // =====================================================================
  {
    const ledgerSnap = async () => ({ rows: await sqlCount('SELECT COUNT(*) FROM student_fee_ledger_entries'), moves: await sqlCount('SELECT COUNT(*) FROM cash_drawer_movements') });
    const balOf = async (id) => (await acctDetail(P, id)).account.balance;

    // ---- refunds: settle account 2 then create 300.00 verified credit with an approved CREDIT adjustment
    const d2a = await acctDetail(P, 2);
    const c2 = sortById(d2a.charges);
    const settle2 = await pay(A, 2, { idempotency_key: uniq('settle2'), amount: '2000.00', payment_method: 'UPI', reference_number: `QASETTLE2${S}`, allocations: c2.map((c) => ({ charge_id: c.id, amount: '1000.00' })) });
    if (settle2.status !== 201) throw new Error('FEE-022: settling account 2 failed ' + brief(settle2));
    const adjReq = await A.post(`${INST}/fee-adjustments`, { fee_account_id: 2, charge_id: c2[0].id, adjustment_type: 'CREDIT', amount: '300.00', reason: 'QA C2 credit correction creating verified refundable credit' });
    if (adjReq.status !== 201) throw new Error('FEE-022: credit adjustment request failed ' + brief(adjReq));
    await P.refreshStepUp();
    const adjApprove = await P.post(`${INST}/fee-adjustments/${adjReq.data.id}/decision`, { decision: 'APPROVED' });
    const d2credit = await acctDetail(P, 2);
    if (adjApprove.status !== 200 || d2credit.account.balance !== '-300.00') throw new Error('FEE-022: credit setup failed ' + brief(adjApprove) + ' balance=' + d2credit.account.balance);
    facts.acct2CreditEstablished = d2credit.account.balance;

    const refundIds = {};
    for (const [tag, method] of [['R1', 'UPI'], ['R2', 'UPI'], ['R3', 'CASH']]) {
      const r = await A.post(`${INST}/fee-refunds`, { fee_account_id: 2, amount: '100.00', refund_method: method, reference_number: method === 'UPI' ? `QAREF${tag}${S}` : null, reason: `QA C2 refund ${tag} cancellation tests` });
      if (r.status !== 201) throw new Error(`FEE-022: refund request ${tag} failed ${brief(r)} ${JSON.stringify(r.data).slice(0, 200)}`);
      refundIds[tag] = Number(r.data.id);
      facts[`refund${tag}`] = r.data;
    }
    const refundRow = async (id) => (await sql('SELECT id, status, cancelled_reason, cancelled_by, cancelled_at, amount, decision_reason, approved_by, paid_by, refunded_at FROM fee_refunds WHERE id = ?', [id]))[0];

    // R1: PENDING → admin refused, blank reason refused, Principal cancels with reason
    const r1Admin = await A.post(`${INST}/fee-refunds/${refundIds.R1}/cancel`, { reason: 'QA admin cancel attempt' });
    const r1Blank = await P.post(`${INST}/fee-refunds/${refundIds.R1}/cancel`, { reason: '   ' });
    const r1Before = await refundRow(refundIds.R1);
    const r1Cancel = await P.post(`${INST}/fee-refunds/${refundIds.R1}/cancel`, { reason: 'QA C2 refund R1 cancelled by Principal' });
    const r1After = await refundRow(refundIds.R1);
    check('FEE-022', 'Cancelling a PENDING refund: admin refused (403), blank reason refused (422), Principal with reason succeeds', r1Admin.status === 403 && code(r1Admin) === 'INSTITUTE_ACCESS_DENIED' && r1Blank.status === 422 && code(r1Blank) === 'VALIDATION_FAILED' && r1Before.status === 'PENDING'
      && r1Cancel.status === 200 && r1Cancel.data?.status === 'CANCELLED' && r1After.status === 'CANCELLED',
      `admin=${brief(r1Admin)}, blank=${brief(r1Blank)}, principal=${brief(r1Cancel)}; status ${r1Before.status}->${r1After.status}`);
    check('FEE-022', 'Refund cancellation history records actor, reason and time', r1After.cancelled_reason === 'QA C2 refund R1 cancelled by Principal' && Number(r1After.cancelled_by) === Number(P.user.id) && r1After.cancelled_at
      && (await auditCount(P, 'FEE_REFUND_CANCELLED', auditBase)) >= 1,
      `cancelled_by=${r1After.cancelled_by} (principal ${P.user.id}), cancelled_reason="${r1After.cancelled_reason}", cancelled_at=${r1After.cancelled_at}, FEE_REFUND_CANCELLED events=${await auditCount(P, 'FEE_REFUND_CANCELLED', auditBase)}`);
    const regR1 = ((await P.get(`${INST}/fee-refunds?limit=100`)).data?.data || []).find((r) => Number(r.id) === refundIds.R1);
    check('FEE-022', 'The refund registry shows the CANCELLED state and its reason', regR1?.status === 'CANCELLED' && regR1?.cancelled_reason === 'QA C2 refund R1 cancelled by Principal', `registry: ${regR1?.status} reason="${regR1?.cancelled_reason}"`);

    // cancelled refund can no longer execute or alter ledger/drawer
    const snapR1 = await ledgerSnap(); const balR1 = await balOf(2);
    await A.refreshStepUp();
    const r1Pay = await A.post(`${INST}/fee-refunds/${refundIds.R1}/pay`, {});
    await P.refreshStepUp();
    const r1ApproveAgain = await P.post(`${INST}/fee-refunds/${refundIds.R1}/approve`, { decision: 'APPROVED' });
    const r1CancelAgain = await P.post(`${INST}/fee-refunds/${refundIds.R1}/cancel`, { reason: 'second cancel' });
    const snapR1b = await ledgerSnap();
    check('FEE-022', 'A cancelled refund cannot be approved, paid or cancelled again and does not alter ledger/drawer/balance', r1Pay.status === 409 && code(r1Pay) === 'REFUND_STATE_INVALID' && r1ApproveAgain.status === 409 && code(r1ApproveAgain) === 'REFUND_STATE_INVALID' && r1CancelAgain.status === 409 && code(r1CancelAgain) === 'REFUND_NOT_CANCELLABLE'
      && JSON.stringify(snapR1) === JSON.stringify(snapR1b) && (await balOf(2)) === balR1 && (await refundRow(refundIds.R1)).status === 'CANCELLED',
      `pay=${brief(r1Pay)}, approve=${brief(r1ApproveAgain)}, cancelAgain=${brief(r1CancelAgain)}, ledger/moves ${JSON.stringify(snapR1)}->${JSON.stringify(snapR1b)}, balance=${balR1}`);

    // R2: approved-but-unexecuted → Principal may cancel
    await P.refreshStepUp();
    const r2Approve = await P.post(`${INST}/fee-refunds/${refundIds.R2}/approve`, { decision: 'APPROVED' });
    const r2Mid = await refundRow(refundIds.R2);
    const r2Cancel = await P.post(`${INST}/fee-refunds/${refundIds.R2}/cancel`, { reason: 'QA C2 approved-unexecuted refund R2 cancelled by Principal' });
    const r2After = await refundRow(refundIds.R2);
    check('FEE-022', 'An APPROVED-but-unexecuted refund can be cancelled by the Principal with a reason', r2Approve.status === 200 && r2Mid.status === 'APPROVED' && r2Cancel.status === 200 && r2Cancel.data?.status === 'CANCELLED' && r2After.status === 'CANCELLED' && Number(r2After.cancelled_by) === Number(P.user.id) && r2After.cancelled_reason === 'QA C2 approved-unexecuted refund R2 cancelled by Principal' && r2After.cancelled_at,
      `approve=${brief(r2Approve)} -> ${r2Mid.status}; cancel=${brief(r2Cancel)} -> ${r2After.status}, cancelled_by=${r2After.cancelled_by}, reason="${r2After.cancelled_reason}", at=${r2After.cancelled_at}`);
    const snapR2 = await ledgerSnap(); const balR2 = await balOf(2);
    await A.refreshStepUp();
    const r2Pay = await A.post(`${INST}/fee-refunds/${refundIds.R2}/pay`, {});
    const snapR2b = await ledgerSnap();
    check('FEE-022', 'A cancelled approved refund cannot be paid afterwards and alters nothing', r2Pay.status === 409 && code(r2Pay) === 'REFUND_STATE_INVALID' && JSON.stringify(snapR2) === JSON.stringify(snapR2b) && (await balOf(2)) === balR2,
      `pay cancelled-approved refund=${brief(r2Pay)}, ledger/moves unchanged=${JSON.stringify(snapR2) === JSON.stringify(snapR2b)}, balance=${balR2}`);

    // R3: executed (PAID) refund cannot be cancelled
    await P.refreshStepUp();
    const r3Approve = await P.post(`${INST}/fee-refunds/${refundIds.R3}/approve`, { decision: 'APPROVED' });
    await A.refreshStepUp();
    const r3Pay = await A.post(`${INST}/fee-refunds/${refundIds.R3}/pay`, {});
    const r3Paid = await refundRow(refundIds.R3);
    const d2paid = await acctDetail(P, 2);
    const snapR3 = await ledgerSnap(); const balR3 = await balOf(2);
    const r3Cancel = await P.post(`${INST}/fee-refunds/${refundIds.R3}/cancel`, { reason: 'QA try to cancel an already paid refund' });
    const r3AdminCancel = await A.post(`${INST}/fee-refunds/${refundIds.R3}/cancel`, { reason: 'QA admin try to cancel a paid refund' });
    const r3After = await refundRow(refundIds.R3);
    const snapR3b = await ledgerSnap();
    check('FEE-022', 'An executed (PAID) refund cannot be cancelled or altered, by Principal or Admin; the payout stays on the ledger/drawer', r3Approve.status === 200 && r3Pay.status === 200 && r3Paid.status === 'PAID' && r3Paid.paid_by && r3Paid.refunded_at && r3Cancel.status === 409 && code(r3Cancel) === 'REFUND_NOT_CANCELLABLE' && r3AdminCancel.status === 403
      && r3After.status === 'PAID' && r3After.cancelled_by === null && r3After.cancelled_reason === null && JSON.stringify(snapR3) === JSON.stringify(snapR3b)
      && d2paid.ledger.some((l) => l.entry_type === 'REFUND' && Number(l.source_id) === Number(refundIds.R3) && l.debit_amount === '100.00')
      && (await sqlCount("SELECT COUNT(*) FROM cash_drawer_movements WHERE source_type = 'REFUND' AND source_id = ? AND movement_type = 'REFUND_OUT' AND amount = '100.00'", [refundIds.R3])) === 1,
      `approve=${brief(r3Approve)}, pay=${brief(r3Pay)} -> ${r3Paid.status}; principal cancel=${brief(r3Cancel)}, admin cancel=${brief(r3AdminCancel)}, still=${r3After.status}, ledger REFUND=100, drawer REFUND_OUT=100, balance=${balR3}`);

    // ---- reversals on account 1 (three small UPI payments)
    const d1a = await acctDetail(P, 1);
    const ch1 = chargeWithRoom(d1a);
    const pays = {};
    for (const tag of ['P3', 'P4', 'P5']) {
      const p = await pay(A, 1, { idempotency_key: uniq(`revpay${tag}`), amount: '5.00', payment_method: 'UPI', reference_number: `QAREV${tag}${S}`, allocations: [{ charge_id: ch1.id, amount: '5.00' }] });
      if (p.status !== 201) throw new Error(`FEE-022: payment ${tag} failed ${brief(p)}`);
      pays[tag] = Number(p.data.id);
    }
    const revRow = async (id) => (await sql('SELECT id, status, cancelled_reason, cancelled_by, cancelled_at, original_payment_id, decision_reason, approved_by, reversed_at FROM fee_payment_reversals WHERE id = ?', [id]))[0];
    const paymentRow = async (id) => (await sql('SELECT id, status FROM fee_payments WHERE id = ?', [id]))[0];
    const receiptStatus = async (pid) => (await sql('SELECT status FROM fee_receipts WHERE payment_id = ?', [pid]))[0]?.status;

    // V1: PENDING reversal cancelled
    const v1 = await A.post(`${INST}/payment-reversals`, { payment_id: pays.P3, reason: 'QA C2 pending reversal V1 cancellation test' });
    if (v1.status !== 201) throw new Error('FEE-022: reversal V1 request failed ' + brief(v1));
    const v1Id = Number(v1.data.id);
    const v1Admin = await A.post(`${INST}/payment-reversals/${v1Id}/cancel`, { reason: 'QA admin cancel attempt' });
    const v1Blank = await P.post(`${INST}/payment-reversals/${v1Id}/cancel`, { reason: '' });
    const v1Before = await revRow(v1Id);
    const v1Cancel = await P.post(`${INST}/payment-reversals/${v1Id}/cancel`, { reason: 'QA C2 reversal V1 cancelled by Principal' });
    const v1After = await revRow(v1Id);
    check('FEE-022', 'Cancelling a PENDING reversal: admin refused (403), blank reason refused (422), Principal with reason succeeds and history records actor/reason/time', v1Admin.status === 403 && code(v1Admin) === 'INSTITUTE_ACCESS_DENIED' && v1Blank.status === 422 && code(v1Blank) === 'VALIDATION_FAILED' && v1Before.status === 'PENDING'
      && v1Cancel.status === 200 && v1Cancel.data?.status === 'CANCELLED' && v1After.status === 'CANCELLED' && Number(v1After.cancelled_by) === Number(P.user.id) && v1After.cancelled_reason === 'QA C2 reversal V1 cancelled by Principal' && v1After.cancelled_at
      && (await auditCount(P, 'FEE_REVERSAL_CANCELLED', auditBase)) >= 1,
      `admin=${brief(v1Admin)}, blank=${brief(v1Blank)}, principal=${brief(v1Cancel)}; ${v1Before.status}->${v1After.status}, by=${v1After.cancelled_by}, reason="${v1After.cancelled_reason}", at=${v1After.cancelled_at}`);
    const snapV1 = await ledgerSnap(); const balV1 = await balOf(1);
    await A.refreshStepUp();
    const v1Exec = await A.post(`${INST}/payment-reversals/${v1Id}/execute`, {});
    await P.refreshStepUp();
    const v1Approve = await P.post(`${INST}/payment-reversals/${v1Id}/decision`, { decision: 'APPROVED' });
    const v1Again = await P.post(`${INST}/payment-reversals/${v1Id}/cancel`, { reason: 'second cancel' });
    const snapV1b = await ledgerSnap();
    check('FEE-022', 'A cancelled reversal cannot be executed/approved/cancelled again; the original payment, receipt, ledger and drawer stay untouched', v1Exec.status === 409 && code(v1Exec) === 'REVERSAL_STATE_INVALID' && v1Approve.status === 409 && code(v1Approve) === 'REVERSAL_STATE_INVALID' && v1Again.status === 409 && code(v1Again) === 'REVERSAL_NOT_CANCELLABLE'
      && (await paymentRow(pays.P3)).status === 'POSTED' && (await receiptStatus(pays.P3)) === 'ISSUED' && JSON.stringify(snapV1) === JSON.stringify(snapV1b) && (await balOf(1)) === balV1,
      `execute=${brief(v1Exec)}, approve=${brief(v1Approve)}, cancelAgain=${brief(v1Again)}, payment=${(await paymentRow(pays.P3)).status}, receipt=${await receiptStatus(pays.P3)}, ledger/moves unchanged=${JSON.stringify(snapV1) === JSON.stringify(snapV1b)}, balance=${balV1}`);

    // V2: APPROVED-unexecuted reversal cancelled
    const v2 = await A.post(`${INST}/payment-reversals`, { payment_id: pays.P4, reason: 'QA C2 approved reversal V2 cancellation test' });
    const v2Id = Number(v2.data?.id);
    await P.refreshStepUp();
    const v2Approve = await P.post(`${INST}/payment-reversals/${v2Id}/decision`, { decision: 'APPROVED' });
    const v2Mid = await revRow(v2Id);
    const v2Cancel = await P.post(`${INST}/payment-reversals/${v2Id}/cancel`, { reason: 'QA C2 approved-unexecuted reversal V2 cancelled by Principal' });
    const v2After = await revRow(v2Id);
    check('FEE-022', 'An APPROVED-but-unexecuted reversal can be cancelled by the Principal with a reason (actor/reason/time recorded)', v2.status === 201 && v2Approve.status === 200 && v2Mid.status === 'APPROVED' && v2Cancel.status === 200 && v2Cancel.data?.status === 'CANCELLED' && v2After.status === 'CANCELLED'
      && Number(v2After.cancelled_by) === Number(P.user.id) && v2After.cancelled_reason === 'QA C2 approved-unexecuted reversal V2 cancelled by Principal' && v2After.cancelled_at,
      `request=${brief(v2)}, approve=${brief(v2Approve)} -> ${v2Mid.status}, cancel=${brief(v2Cancel)} -> ${v2After.status}, by=${v2After.cancelled_by}, reason="${v2After.cancelled_reason}", at=${v2After.cancelled_at}`);
    const snapV2 = await ledgerSnap(); const balV2 = await balOf(1);
    await A.refreshStepUp();
    const v2Exec = await A.post(`${INST}/payment-reversals/${v2Id}/execute`, {});
    const snapV2b = await ledgerSnap();
    check('FEE-022', 'A cancelled approved reversal cannot be executed and alters nothing', v2Exec.status === 409 && code(v2Exec) === 'REVERSAL_STATE_INVALID' && (await paymentRow(pays.P4)).status === 'POSTED' && (await receiptStatus(pays.P4)) === 'ISSUED' && JSON.stringify(snapV2) === JSON.stringify(snapV2b) && (await balOf(1)) === balV2,
      `execute=${brief(v2Exec)}, payment=${(await paymentRow(pays.P4)).status}, receipt=${await receiptStatus(pays.P4)}, ledger/moves unchanged=${JSON.stringify(snapV2) === JSON.stringify(snapV2b)}, balance=${balV2}`);

    // V3: executed reversal cannot be cancelled
    const v3 = await A.post(`${INST}/payment-reversals`, { payment_id: pays.P5, reason: 'QA C2 executed reversal V3' });
    const v3Id = Number(v3.data?.id);
    await P.refreshStepUp();
    const v3Approve = await P.post(`${INST}/payment-reversals/${v3Id}/decision`, { decision: 'APPROVED' });
    await A.refreshStepUp();
    const v3Exec = await A.post(`${INST}/payment-reversals/${v3Id}/execute`, {});
    const v3Mid = await revRow(v3Id);
    const snapV3 = await ledgerSnap(); const balV3 = await balOf(1);
    const v3Cancel = await P.post(`${INST}/payment-reversals/${v3Id}/cancel`, { reason: 'QA try to cancel an executed reversal' });
    const v3AdminCancel = await A.post(`${INST}/payment-reversals/${v3Id}/cancel`, { reason: 'QA admin try to cancel an executed reversal' });
    const v3After = await revRow(v3Id);
    const snapV3b = await ledgerSnap();
    check('FEE-022', 'An executed reversal cannot be cancelled (Principal 409 REVERSAL_NOT_CANCELLABLE, Admin 403); it stays EXECUTED and ledger/drawer/balance are unchanged', v3.status === 201 && v3Approve.status === 200 && v3Exec.status === 200 && v3Exec.data?.status === 'EXECUTED' && v3Mid.status === 'EXECUTED'
      && v3Cancel.status === 409 && code(v3Cancel) === 'REVERSAL_NOT_CANCELLABLE' && v3AdminCancel.status === 403 && v3After.status === 'EXECUTED' && v3After.cancelled_by === null && v3After.cancelled_reason === null && JSON.stringify(snapV3) === JSON.stringify(snapV3b)
      && (await paymentRow(pays.P5)).status === 'REVERSED' && (await receiptStatus(pays.P5)) === 'VOID' && (await balOf(1)) === balV3,
      `request=${brief(v3)}, approve=${brief(v3Approve)}, execute=${brief(v3Exec)} -> ${v3Mid.status}; principal cancel=${brief(v3Cancel)}, admin cancel=${brief(v3AdminCancel)}, still=${v3After.status}; payment=${(await paymentRow(pays.P5)).status}, receipt=${await receiptStatus(pays.P5)}, ledger/moves unchanged=${JSON.stringify(snapV3) === JSON.stringify(snapV3b)}, balance=${balV3}`);

    const cancelledRefunds = await sqlCount("SELECT COUNT(*) FROM fee_refunds WHERE status = 'CANCELLED' AND cancelled_by = ? AND cancelled_at IS NOT NULL AND institute_id = 1", [P.user.id]);
    const cancelledRevs = await sqlCount("SELECT COUNT(*) FROM fee_payment_reversals WHERE status = 'CANCELLED' AND cancelled_by = ? AND cancelled_at IS NOT NULL AND institute_id = 1", [P.user.id]);
    check('FEE-022', 'Cancellation audit trail exists for every cancelled refund/reversal (two of each, actor = Principal)', cancelledRefunds === 2 && cancelledRevs === 2 && (await auditCount(P, 'FEE_REFUND_CANCELLED', auditBase)) >= 2 && (await auditCount(P, 'FEE_REVERSAL_CANCELLED', auditBase)) >= 2,
      `cancelled refunds by principal=${cancelledRefunds}, reversals=${cancelledRevs}, audit FEE_REFUND_CANCELLED=${await auditCount(P, 'FEE_REFUND_CANCELLED', auditBase)}, FEE_REVERSAL_CANCELLED=${await auditCount(P, 'FEE_REVERSAL_CANCELLED', auditBase)}`);
    facts.acct2BalanceAfterFEE022 = await balOf(2);
  }

  // =====================================================================
  // FEE-029 — Bulk fee operations use the same posting, limits, numbering and atomicity
  // =====================================================================
  {
    const ops = async () => (await P.get(`${INST}/bulk/operations`)).data?.data || [];
    const opsCount = async () => (await ops()).length;
    const baseOps = await opsCount();
    const bal4 = async () => (await acctDetail(P, 4)).account.balance;
    const payCount = async () => sqlCount('SELECT COUNT(*) FROM fee_payments');
    const rctCount = async () => sqlCount('SELECT COUNT(*) FROM fee_receipts');
    const maxSerialSql = async (table, col, prefix) => {
      const rows = await sql(`SELECT ${col} AS n FROM ${table} WHERE institute_id = 1`);
      return rows.filter((r) => String(r.n).startsWith(prefix) && /^\d{6}$/.test(String(r.n).slice(-6))).reduce((m, r) => Math.max(m, trailingSerial(r.n)), 0);
    };

    // unauthenticated calls are refused
    const unauthList = await fetch(API_BASE + `${INST}/bulk/operations`, { headers: { Origin: ORIGIN } });
    const unauthPay = await fetch(API_BASE + `${INST}/bulk/payments`, { method: 'POST', headers: { Origin: ORIGIN, 'Content-Type': 'application/json' }, body: '{}' });
    check('FEE-029', 'Bulk fee endpoints require an authenticated session (401) and fees.manage remains the queue/process gate', unauthList.status === 401 && unauthPay.status === 401 && (await A.get(`${INST}/bulk/operations`)).status === 200,
      `unauth list=${unauthList.status}, unauth queue=${unauthPay.status}, admin list=${(await A.get(`${INST}/bulk/operations`)).status}`);

    // early all-or-nothing refusal of a mixed valid/invalid batch
    const d4s = await acctDetail(P, 4);
    const payBeforeMixed = await payCount();
    const invRef = `QAINV${S}`;
    const goodRow = { student_fee_account_id: 4, amount: '10.00', payment_method: 'UPI', reference_number: `QAGOOD${S}` };
    const mixed = await A.post(`${INST}/bulk/payments`, { payments: [
      goodRow,
      { student_fee_account_id: 4, amount: '999999.00', payment_method: 'UPI', reference_number: `${invRef}1` },
      { student_fee_account_id: 4, amount: '1.00', payment_method: 'UPI', reference_number: '' },
      { student_fee_account_id: 999999999, amount: '1.00', payment_method: 'UPI', reference_number: `${invRef}3` },
    ] });
    const rowsFlagged = mixed.data?.error?.details?.rows?.map((x) => x.row);
    check('FEE-029', 'A mixed valid/invalid batch is refused up-front (BULK_ROWS_INVALID) naming the bad rows; nothing is queued or posted', mixed.status === 422 && code(mixed) === 'BULK_ROWS_INVALID' && JSON.stringify(rowsFlagged) === '[2,3,4]'
      && (await opsCount()) === baseOps && (await bal4()) === d4s.account.balance && (await payCount()) === payBeforeMixed,
      `mixed=${brief(mixed)}, flagged rows=${JSON.stringify(rowsFlagged)}, operations=${await opsCount()}, balance=${await bal4()}`);

    // closed account row is refused up-front as well (temporary CLOSED fixture on the settled account 3)
    await sql("UPDATE student_fee_accounts SET account_status = 'CLOSED' WHERE id = 3 AND institute_id = 1");
    let closedRowRes;
    try {
      closedRowRes = await A.post(`${INST}/bulk/payments`, { payments: [goodRow, { student_fee_account_id: 3, amount: '1.00', payment_method: 'UPI', reference_number: `${invRef}CLOSED` }] });
    } finally {
      await sql("UPDATE student_fee_accounts SET account_status = 'OPEN' WHERE id = 3 AND institute_id = 1");
    }
          check('FEE-029', 'A bulk batch containing a closed account is refused up-front without queueing or posting', closedRowRes.status === 422 && code(closedRowRes) === 'BULK_ROWS_INVALID' && (closedRowRes.data?.error?.details?.rows || []).some((x) => x.row === 2 && /closed/i.test(x.message)) && (await opsCount()) === baseOps && (await bal4()) === d4s.account.balance,
      `closed-row batch=${brief(closedRowRes)}, rows=${JSON.stringify(closedRowRes.data?.error?.details?.rows || [])}, operations=${await opsCount()}`);

    // valid bulk payment batch (CASH + UPI, no explicit allocations → server oldest-first split)
    const maxPayBefore = await maxSerialSql('fee_payments', 'payment_number', `PAY/${misCode}/`);
    const maxRcBefore = await maxSerialSql('fee_receipts', 'receipt_number', `RCT/${misCode}/2026-27/`);
    const d4b = await acctDetail(P, 4);
    const cashRow = { student_fee_account_id: 4, amount: '10.00', payment_method: 'CASH' };
    const upiRow = { student_fee_account_id: 4, amount: '20.00', payment_method: 'UPI', reference_number: `QABULK${S}` };
    const auditStartBefore = await sqlCount("SELECT COUNT(*) FROM auth_audit_logs WHERE event_code = 'BULK_PAYMENT_POSTING_STARTED'");
    const queued = await A.post(`${INST}/bulk/payments`, { payments: [cashRow, upiRow] });
    const opId = Number(queued.data?.id || 0);
    const opPending = opId ? (await P.get(`${INST}/bulk/operations/${opId}`)).data?.data : null;
    const queuedItems = opId ? (await P.get(`${INST}/bulk/operations/${opId}/items`)).data?.data || [] : [];
    let processed = { status: 0, data: null };
    if (opId) processed = await A.post(`${INST}/bulk/operations/${opId}/process`, {});
    const opFinal = opId ? (await P.get(`${INST}/bulk/operations/${opId}`)).data?.data : null;
    const finalItems = opId ? (await P.get(`${INST}/bulk/operations/${opId}/items`)).data?.data || [] : [];
    const d4c = await acctDetail(P, 4);
    const payDelta = (await payCount()) - (await sqlCount('SELECT COUNT(*) FROM fee_payments WHERE id > 0')) + (await payCount()) - (await payCount()); // no-op guard
    const newPayRows = await sql('SELECT id, payment_number, amount, payment_method, reference_number, student_fee_account_id FROM fee_payments WHERE id > (SELECT COALESCE(MAX(id),0) FROM fee_payments WHERE idempotency_key NOT LIKE ?) ORDER BY id', ['bulk-%']);
    facts.bulkOpId = opId;
    const bothItemsOk = finalItems.length === 2 && finalItems.every((i) => i.status === 'SUCCESS' && i.result_data?.payment_number?.startsWith(`PAY/${misCode}/`) && i.result_data?.receipt_number?.startsWith(`RCT/${misCode}/2026-27/`));
    const itemNumbers = finalItems.map((i) => ({ pay: i.result_data?.payment_number, rcpt: i.result_data?.receipt_number, id: i.result_data?.id }));
    const paySerialsNow = itemNumbers.map((x) => trailingSerial(x.pay)).sort((a, b) => a - b);
    const rcSerialsNow = itemNumbers.map((x) => trailingSerial(x.rcpt)).sort((a, b) => a - b);
    check('FEE-029', 'A valid bulk payment batch processes COMPLETED: same FeePosting rules (HTTP 201-equivalent rows, server numbering, limits)', queued.status === 201 && queued.data?.status === 'PENDING' && queued.data?.total_records === 2 && opPending?.status === 'PENDING' && queuedItems.length === 2 && queuedItems.every((i) => i.status === 'PENDING' && i.full_name)
      && processed.status === 200 && processed.data?.status === 'COMPLETED' && processed.data?.successful === 2 && processed.data?.failed === 0 && opFinal?.status === 'COMPLETED' && opFinal?.successful_records === 2 && opFinal?.failed_records === 0
      && bothItemsOk && paySerialsNow[0] === maxPayBefore + 1 && paySerialsNow[1] === maxPayBefore + 2 && rcSerialsNow[0] === maxRcBefore + 1 && rcSerialsNow[1] === maxRcBefore + 2
      && new Set(itemNumbers.map((x) => x.pay)).size === 2 && new Set(itemNumbers.map((x) => x.rcpt)).size === 2,
      `queue=${brief(queued)} op#${opId}; pending items=${queuedItems.length}; process=${brief(processed)} ${JSON.stringify(processed.data)}; final=${opFinal?.status} succ=${opFinal?.successful_records} fail=${opFinal?.failed_records}; items=${JSON.stringify(itemNumbers)}; expected PAY ${maxPayBefore + 1}/${maxPayBefore + 2}, RCT ${maxRcBefore + 1}/${maxRcBefore + 2}`);

    // balance reduced once per row; ledger, receipts and (cash-only) drawer movement identical to single postings
    const payIds = itemNumbers.map((x) => Number(x.id));
    const newPays = payIds.length ? await sql('SELECT id, amount, payment_method, reference_number, cash_drawer_session_id FROM fee_payments WHERE id IN (?, ?)', payIds) : [];
    const newRcs = payIds.length ? await sql('SELECT payment_id, receipt_number, received_amount, payment_method, payment_reference, status FROM fee_receipts WHERE payment_id IN (?, ?)', payIds) : [];
    const newLedger = payIds.length ? await sql("SELECT source_id, entry_type, credit_amount FROM student_fee_ledger_entries WHERE entry_type = 'PAYMENT' AND source_id IN (?, ?)", payIds) : [];
    const newMoves = payIds.length ? await sql("SELECT source_type, source_id, movement_type, amount, cash_drawer_session_id FROM cash_drawer_movements WHERE source_type = 'PAYMENT' AND source_id IN (?, ?)", payIds) : [];
    const cashPay = newPays.find((p) => p.payment_method === 'CASH'); const upiPayRow = newPays.find((p) => p.payment_method === 'UPI');
    const cashId = Number(cashPay?.id); const upiId = Number(upiPayRow?.id);
    check('FEE-029', 'Bulk payments post the same ledger receipts and cash-drawer movement as single postings (cash row only), balance reduced once per row', newPays.length === 2 && newPays.reduce((t, p) => t + Number(p.amount), 0) === 30 && upiPayRow?.reference_number === `QABULK${S}`
      && newRcs.length === 2 && newRcs.every((r) => r.status === 'ISSUED') && newLedger.length === 2 && Number(sumAmount(newLedger, 'credit_amount')) === 30
      && Number(d4c.account.balance) === Number(d4b.account.balance) - 30 && d4c.account.next_due_date === '2027-03-31'
      && newMoves.length === 1 && newMoves[0].source_id === cashId ? true : (newMoves.length === 1 && Number(newMoves[0].source_id) === cashId && newMoves[0].amount === '10.00' && newMoves[0].movement_type === 'PAYMENT_IN' && Number(newMoves[0].cash_drawer_session_id) === drawerId)
      && cashPay?.cash_drawer_session_id !== null && upiPayRow?.cash_drawer_session_id === null,
      `pays=${JSON.stringify(newPays)}, receipts=${newRcs.length}, ledger credits=${newLedger.map((l) => l.credit_amount).join('+')}, movements=${JSON.stringify(newMoves)} (expected one PAYMENT_IN 10.00 for cash payment#${cashId}), balance ${d4b.account.balance}->${d4c.account.balance}, due=${d4c.account.next_due_date}`);
    check('FEE-029', 'Bulk start markers, per-row postings and the process run are audited under the actor', (await sqlCount("SELECT COUNT(*) FROM auth_audit_logs WHERE event_code = 'BULK_PAYMENT_POSTING_STARTED'")) === auditStartBefore + 1
      && (await sqlCount("SELECT COUNT(*) FROM auth_audit_logs WHERE event_code = 'BULK_OPERATION_PROCESSED' AND actor_user_id = ? AND id > ?", [A.user.id, auditBase])) >= 1
      && (await auditLogs(P, 'BULK_PAYMENT_POSTING_STARTED')).filter((r) => Number(r.id) > auditBase && r.actor_username === 'admin_9948f3b0').length === 1,
      `BULK_PAYMENT_POSTING_STARTED ${auditStartBefore}->${await sqlCount("SELECT COUNT(*) FROM auth_audit_logs WHERE event_code = 'BULK_PAYMENT_POSTING_STARTED'")}; BULK_OPERATION_PROCESSED by admin this run=${await sqlCount("SELECT COUNT(*) FROM auth_audit_logs WHERE event_code = 'BULK_OPERATION_PROCESSED' AND actor_user_id = ? AND id > ?", [A.user.id, auditBase])}`);

    // retry of the processed operation is refused and does not duplicate
    const retryProcess = await A.post(`${INST}/bulk/operations/${opId}/process`, {});
    check('FEE-029', 'Retrying a processed bulk operation is refused and posts nothing again (idempotent at the operation/row level)', retryProcess.status === 409 && code(retryProcess) === 'INVALID_OPERATION_STATE' && Number(await bal4()) === Number(d4c.account.balance)
      && payIds.every(async (pid) => (await sqlCount('SELECT COUNT(*) FROM fee_payments WHERE id = ?', [pid])) === 1),
      `reprocess=${brief(retryProcess)}, balance unchanged=${await bal4()}, each row payment still single=${payIds.map((id) => id).join(',')}`);

    // runtime-invalid row: duplicate reference inside one batch. Pre-validation passes; the second row fails at posting.
    const runtimeRef = `QADUPRT${S}`;
    const d4d = await acctDetail(P, 4);
    const beforeRuntime = { pay: await payCount(), rct: await rctCount(), maxPay: await maxSerialSql('fee_payments', 'payment_number', `PAY/${misCode}/`), maxRc: await maxSerialSql('fee_receipts', 'receipt_number', `RCT/${misCode}/2026-27/`), bal: await bal4(), ledger: await sqlCount('SELECT COUNT(*) FROM student_fee_ledger_entries') };
    const rtQueued = await A.post(`${INST}/bulk/payments`, { payments: [
      { student_fee_account_id: 4, amount: '5.00', payment_method: 'UPI', reference_number: runtimeRef },
      { student_fee_account_id: 4, amount: '5.00', payment_method: 'UPI', reference_number: runtimeRef },
    ] });
    const rtOp = Number(rtQueued.data?.id || 0);
    const rtProcess = rtOp ? await A.post(`${INST}/bulk/operations/${rtOp}/process`, {}) : { status: 0, data: null };
    const rtItems = rtOp ? (await P.get(`${INST}/bulk/operations/${rtOp}/items`)).data?.data || [] : [];
    const rtOk = rtItems.find((i) => i.row_number === 1); const rtBad = rtItems.find((i) => i.row_number === 2);
    const afterRuntime = { pay: await payCount(), rct: await rctCount(), maxPay: await maxSerialSql('fee_payments', 'payment_number', `PAY/${misCode}/`), maxRc: await maxSerialSql('fee_receipts', 'receipt_number', `RCT/${misCode}/2026-27/`), bal: await bal4(), ledger: await sqlCount('SELECT COUNT(*) FROM student_fee_ledger_entries') };
    const failedKeyRows = rtOp ? await sqlCount("SELECT COUNT(*) FROM fee_payments WHERE idempotency_key = ?", [`bulk-${rtOp}-2`]) : -1;
    check('FEE-029', 'A runtime-invalid bulk row is atomic on its own (documented per-row queue grouping -> status PARTIAL): the bad row posts no payment/receipt/ledger and consumes no number; the valid row commits once', rtQueued.status === 201 && rtProcess.status === 200 && rtProcess.data?.status === 'PARTIAL' && rtProcess.data?.successful === 1 && rtProcess.data?.failed === 1
      && rtOk?.status === 'SUCCESS' && rtBad?.status === 'FAILED' && /already recorded on receipt/i.test(rtBad?.error_message || '') && failedKeyRows === 0
      && afterRuntime.pay === beforeRuntime.pay + 1 && afterRuntime.rct === beforeRuntime.rct + 1 && afterRuntime.maxPay === beforeRuntime.maxPay + 1 && afterRuntime.maxRc === beforeRuntime.maxRc + 1
      && afterRuntime.ledger === beforeRuntime.ledger + 1 && Number(afterRuntime.bal) === Number(beforeRuntime.bal) - 5,
      `op#${rtOp} queued=${brief(rtQueued)}, process=${brief(rtProcess)} ${JSON.stringify(rtProcess.data)}; row1=${rtOk?.status} ${rtOk?.result_data?.payment_number}/${rtOk?.result_data?.receipt_number}; row2=${rtBad?.status} msg="${rtBad?.error_message}"; pay/rct/ledger deltas=${afterRuntime.pay - beforeRuntime.pay}/${afterRuntime.rct - beforeRuntime.rct}/${afterRuntime.ledger - beforeRuntime.ledger}; failed-key rows=${failedKeyRows}; balance ${beforeRuntime.bal}->${afterRuntime.bal}`);

    // ---- bulk waiver (waits for the Principal like a single waiver)
    const d4e = await acctDetail(P, 4);
    const waiverQ = await A.post(`${INST}/bulk/waiver-refund`, { type: 'waiver', requests: [{ student_fee_account_id: 4, amount: '100.00', reason: 'QA C2 bulk waiver request' }] });
    const wOp = Number(waiverQ.data?.id || 0);
    const waiverP = wOp ? await A.post(`${INST}/bulk/operations/${wOp}/process`, {}) : { status: 0, data: null };
    const waiverItems = wOp ? (await P.get(`${INST}/bulk/operations/${wOp}/items`)).data?.data || [] : [];
    const wItem = waiverItems[0];
    const waiverId = Number(wItem?.result_data?.id || 0);
    const wReg = ((await P.get(`${INST}/fee-waivers?limit=100`)).data?.data || []).find((w) => Number(w.id) === waiverId);
    const d4w = await acctDetail(P, 4);
    check('FEE-029', 'A bulk waiver creates the same pending waiver request (server WVR number, audited start, bulk marker) without moving the ledger until Principal approval', waiverQ.status === 201 && waiverP.status === 200 && waiverP.data?.status === 'COMPLETED' && waiverP.data?.successful === 1 && wItem?.status === 'SUCCESS'
      && wItem.result_data?.type === 'waiver' && wItem.result_data?.status === 'PENDING' && /^WVR\/[A-Z0-9]+\/\d{6}$/.test(String(wItem.result_data?.waiver_number || '')) && wItem.result_data.waiver_number.startsWith(`WVR/${misCode}/`)
      && wReg && wReg.status === 'PENDING' && Number(wReg.amount) === 100 && String(wReg.reason || '').includes(`[bulk-op:${wOp};item:`) && wReg.reason.includes('QA C2 bulk waiver request')
      && Number(d4w.account.balance) === Number(d4e.account.balance) && wReg.waiver_number === wItem.result_data.waiver_number,
      `queue=${brief(waiverQ)} op#${wOp}, process=${brief(waiverP)} ${JSON.stringify(waiverP.data)}, waiver#${waiverId} ${wItem?.result_data?.waiver_number} status=${wReg?.status}, reason="${wReg?.reason}", balance unchanged ${d4e.account.balance}->${d4w.account.balance}`);
    const wAdminApprove = await A.refreshStepUp().then(() => A.post(`${INST}/fee-waivers/${waiverId}/decision`, { decision: 'APPROVED' })).catch((e) => ({ status: 0, data: { error: { message: String(e) } } }));
    await P.refreshStepUp();
    const wApprove = await P.post(`${INST}/fee-waivers/${waiverId}/decision`, { decision: 'APPROVED' });
    const d4x = await acctDetail(P, 4);
    check('FEE-029', 'A bulk-created waiver still needs the Principal (Admin 403), then posts a WAIVER ledger credit like a single waiver', wAdminApprove.status === 403 && wApprove.status === 200 && d4x.ledger.some((l) => l.entry_type === 'WAIVER' && Number(l.source_id) === waiverId && l.credit_amount === '100.00')
      && Number(d4x.account.balance) === Number(d4w.account.balance) - 100 && d4x.account.next_due_date === '2027-03-31',
      `admin approve=${brief(wAdminApprove)}, principal approve=${brief(wApprove)}, balance ${d4w.account.balance}->${d4x.account.balance}, WAIVER ledger 100, due=${d4x.account.next_due_date}`);

    // ---- bulk refund request against verified credit (account 2 still has credit)
    const d2r = await acctDetail(P, 2);
    const creditBefore = Number(d2r.account.balance);
    const refundQ = await A.post(`${INST}/bulk/waiver-refund`, { type: 'refund', requests: [{ student_fee_account_id: 2, amount: '50.00', refund_method: 'UPI', reference_number: `QABULKREF${S}`, reason: 'QA C2 bulk refund request' }] });
    const rOp = Number(refundQ.data?.id || 0);
    const refundP = rOp ? await A.post(`${INST}/bulk/operations/${rOp}/process`, {}) : { status: 0, data: null };
    const refundItems = rOp ? (await P.get(`${INST}/bulk/operations/${rOp}/items`)).data?.data || [] : [];
    const rItem = refundItems[0];
    const bulkRefundId = Number(rItem?.result_data?.id || 0);
    const rReg = ((await P.get(`${INST}/fee-refunds?limit=100`)).data?.data || []).find((r) => Number(r.id) === bulkRefundId);
    const d2rAfterReq = await acctDetail(P, 2);
    check('FEE-029', 'A bulk refund creates the same pending refund request against verified credit (server RFD number, bulk marker); nothing pays out before approval', refundQ.status === 201 && refundP.status === 200 && refundP.data?.status === 'COMPLETED' && refundP.data?.successful === 1 && rItem?.status === 'SUCCESS'
      && rItem.result_data?.type === 'refund' && rItem.result_data?.status === 'PENDING' && /^RFD\/[A-Z0-9]+\/\d{6}$/.test(String(rItem.result_data?.refund_number || '')) && rItem.result_data.refund_number.startsWith(`RFD/${misCode}/`)
      && rReg && rReg.status === 'PENDING' && Number(rReg.amount) === 50 && String(rReg.reason || '').includes(`[bulk-op:${rOp};item:`) && rReg.refund_method === 'UPI' && rReg.reference_number === `QABULKREF${S}`
      && d2rAfterReq.account.balance === d2r.account.balance && creditBefore < 0,
      `queue=${brief(refundQ)} op#${rOp}, process=${brief(refundP)} ${JSON.stringify(refundP.data)}, refund#${bulkRefundId} ${rItem?.result_data?.refund_number} status=${rReg?.status}, reason="${rReg?.reason}", balance unchanged ${d2r.account.balance}->${d2rAfterReq.account.balance}`);
    await P.refreshStepUp();
    const brApprove = await P.post(`${INST}/fee-refunds/${bulkRefundId}/approve`, { decision: 'APPROVED' });
    await A.refreshStepUp();
    const brPay = await A.post(`${INST}/fee-refunds/${bulkRefundId}/pay`, {});
    const d2rEnd = await acctDetail(P, 2);
    check('FEE-029', 'A bulk-created refund is approved by the Principal then paid with the same ledger debit as a single refund', brApprove.status === 200 && brPay.status === 200 && brPay.data?.status === 'PAID' && d2rEnd.ledger.some((l) => l.entry_type === 'REFUND' && Number(l.source_id) === bulkRefundId && l.debit_amount === '50.00')
      && Number(d2rEnd.account.balance) === Number(d2r.account.balance) + 50,
      `approve=${brief(brApprove)}, pay=${brief(brPay)}, balance ${d2r.account.balance}->${d2rEnd.account.balance}, REFUND ledger 50`);

    // bulk waiver/refund start markers audited
    const starts = await sql("SELECT event_code, COUNT(*) c FROM auth_audit_logs WHERE id > ? AND event_code IN ('BULK_WAIVER_REQUEST_STARTED','BULK_REFUND_REQUEST_STARTED','BULK_PAYMENT_POSTING_STARTED') GROUP BY event_code", [auditBase]);
    const startMap = Object.fromEntries(starts.map((r) => [r.event_code, Number(r.c)]));
    check('FEE-029', 'Every bulk start is audited (payment, waiver, refund) and the bulk-item markers are stored on the created requests', (startMap.BULK_PAYMENT_POSTING_STARTED || 0) >= 2 && (startMap.BULK_WAIVER_REQUEST_STARTED || 0) >= 1 && (startMap.BULK_REFUND_REQUEST_STARTED || 0) >= 1
      && String(wReg?.reason || '').includes(`[bulk-op:${wOp};item:`) && String(rReg?.reason || '').includes(`[bulk-op:${rOp};item:`),
      `audit start events this run=${JSON.stringify(startMap)}; waiver marker=${String(wReg?.reason || '').includes(`[bulk-op:${wOp};item:`)}, refund marker=${String(rReg?.reason || '').includes(`[bulk-op:${rOp};item:`)}`);
  }

  // ---------- write evidence ----------
  const out = buildOutput();
  fs.mkdirSync(path.dirname(OUT), { recursive: true });
  fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
  console.log(`\nFees Cycle 2 probe: ${out.summary.passed}/${out.summary.total} checks passed, ${out.summary.failed} failed. Output=${OUT}`);
  for (const [cid, c] of Object.entries(out.cases)) console.log(`  ${cid}: ${c.pass ? 'PASS' : 'FAIL'} (${c.passed}/${c.checks})`);
  process.exitCode = out.summary.failed ? 2 : 0;
}

main().catch((error) => {
  console.error(error.stack || error.message);
  try {
    const out = buildOutput({ aborted: error.message });
    fs.mkdirSync(path.dirname(OUT), { recursive: true });
    fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
  } catch (writeError) { console.error('could not write partial evidence: ' + writeError.message); }
  process.exitCode = 1;
});
