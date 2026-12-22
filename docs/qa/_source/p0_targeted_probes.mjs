/**
 * Targeted QA probes for high-risk P0 cases not directly asserted by the
 * repository's main API suite. Mutates ONLY the isolated QA database behind
 * API_BASE and writes a compact, privacy-safe result JSON.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const API_BASE = process.env.QA_API_BASE || 'http://127.0.0.1:8083';
const ORIGIN = process.env.FRONTEND_URL || 'http://127.0.0.1:5173';
const EMAIL = process.env.TEST_PRINCIPAL_EMAIL || 'qa.principal@example.test';
const PASSWORD = process.env.TEST_PRINCIPAL_PASSWORD || 'QaPrincipal#2026x';
const OUT = process.env.QA_PROBE_OUT;
if (!OUT) throw new Error('QA_PROBE_OUT is required');

const results = [];
let cookie = '';
let csrf = '';
let stepUp = '';

function record(caseId, name, pass, expected, actual, evidence = '') {
  results.push({ caseId, name, pass: Boolean(pass), expected, actual, evidence });
  console.log(`${pass ? 'PASS' : 'FAIL'} | ${caseId} | ${name} | expected=${expected} | actual=${actual}${evidence ? ' | ' + evidence : ''}`);
}

async function req(urlPath, { method = 'GET', body, withAuth = true } = {}) {
  const headers = { Accept: 'application/json', Origin: ORIGIN };
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  if (withAuth && cookie) headers.Cookie = cookie;
  if (withAuth && csrf && method !== 'GET') headers['X-CSRF-Token'] = csrf;
  if (withAuth && stepUp && method !== 'GET') headers['X-Step-Up-Token'] = stepUp;
  const res = await fetch(API_BASE + urlPath, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) });
  const text = await res.text();
  let data = null;
  try { data = text ? JSON.parse(text) : null; } catch { data = null; }
  return { status: res.status, data, headers: res.headers };
}

async function login() {
  const res = await req('/api/auth/login', { method: 'POST', withAuth: false, body: { identifier: EMAIL, password: PASSWORD } });
  if (res.status !== 200) throw new Error(`Login failed: HTTP ${res.status} ${res.data?.error?.code || ''}`);
  cookie = (res.headers.get('set-cookie') || '').split(';')[0];
  const c = await req('/api/auth/csrf');
  csrf = c.data?.csrf_token || '';
  const s = await req('/api/auth/step-up', { method: 'POST', body: { password: PASSWORD } });
  stepUp = s.data?.step_up_token || '';
  if (!cookie || !csrf) throw new Error('Login session/CSRF missing');
}

function code(res) { return res.data?.error?.code || (res.status >= 200 && res.status < 300 ? 'SUCCESS' : `HTTP_${res.status}`); }

async function main() {
  const health = await req('/api/health', { withAuth: false });
  if (health.status !== 200 || !String(health.data?.test_database || '').startsWith('iti_erp_test_qa')) {
    throw new Error(`Refusing probe: not the isolated QA API (${health.data?.test_database || 'unknown'}).`);
  }
  await login();
  const me = await req('/api/me');
  const instituteId = me.data?.active_institute?.id;
  if (!instituteId) throw new Error('No active institute');

  // AUTH-004: a second first-institute bootstrap must be refused.
  const secondInit = await req('/api/institutes/initial', {
    method: 'POST',
    body: { official_name: 'Second QA Institute', mis_code: 'QA2ND01', address_line: '1 QA Road', village_city: 'Patna', district: 'Patna', pin_code: '800001' },
  });
  const secondCode = code(secondInit);
  record('AUTH-004', 'Second first-institute setup refused', secondInit.status >= 400 && ['BOOTSTRAP_ALREADY_USED', 'BOOTSTRAP_NOT_AUTHORIZED'].includes(secondCode),
    '4xx + BOOTSTRAP_ALREADY_USED/BOOTSTRAP_NOT_AUTHORIZED', `HTTP ${secondInit.status} ${secondCode}`);

  // CORE-005: a newly created PENDING unit cannot immediately create an ITSU.
  const trades = await req(`/api/master/cts-trades?institute_id=${instituteId}`);
  const shifts = await req(`/api/master/shifts?institute_id=${instituteId}`);
  const unitsBefore = await req(`/api/institutes/${instituteId}/trade-units`);
  const trade = (trades.data?.data || []).find((t) => t.status === 'ACTIVE');
  const shift = (shifts.data?.data || []).find((s) => s.status === 'ACTIVE');
  let newUnit = null;
  if (trade && shift) {
    const used = new Set((unitsBefore.data?.data || []).filter((u) => u.cts_trade_id === trade.id).map((u) => Number(u.unit_number)));
    let unitNumber = null;
    for (let n = 1; n <= 40; n++) if (!used.has(n)) { unitNumber = n; break; }
    if (unitNumber !== null) {
      const created = await req(`/api/institutes/${instituteId}/trade-units`, { method: 'POST', body: { cts_trade_id: trade.id, unit_number: unitNumber } });
      if (created.status === 201 && created.data?.id) newUnit = created.data.id;
    }
  }
  if (newUnit) {
    const unitsNow = await req(`/api/institutes/${instituteId}/trade-units`);
    const unitRow = (unitsNow.data?.data || []).find((u) => u.id === newUnit);
    const itsu = await req(`/api/institutes/${instituteId}/itsu`, { method: 'POST', body: { trade_unit_id: newUnit, shift_id: shift.id, is_dst_affiliated: false } });
    const c = code(itsu);
    record('CORE-005', 'PENDING unit cannot create ITSU', unitRow?.affiliation_status === 'PENDING' && itsu.status >= 400 && ['AFFILIATION_REQUIRED', 'TRADE_UNIT_NOT_ELIGIBLE'].includes(c),
      'unit=PENDING + 4xx AFFILIATION_REQUIRED/TRADE_UNIT_NOT_ELIGIBLE', `unit=${unitRow?.affiliation_status || 'unknown'}, HTTP ${itsu.status} ${c}`);
  } else {
    record('CORE-005', 'PENDING unit cannot create ITSU', false, 'Precondition: available trade/shift/unit slot', 'NOT EXECUTED: precondition unavailable');
  }

  // ACA-012: an active batch with open trainees must not be cancelled.
  const batches = await req(`/api/institutes/${instituteId}/batches`);
  const batch = (batches.data?.data || []).find((b) => b.status === 'ACTIVE' && (Number(b.pending_admissions) > 0 || Number(b.approved_admissions) > 0 || Number(b.occupied_seats) > 0));
  if (batch) {
    const cancel = await req(`/api/institutes/${instituteId}/batches/${batch.id}/status`, { method: 'POST', body: { status: 'CANCELLED', reason: 'QA probe ACA-012' } });
    const c = code(cancel);
    const readBack = await req(`/api/institutes/${instituteId}/batches`);
    const after = (readBack.data?.data || []).find((b) => b.id === batch.id);
    record('ACA-012', 'Open batch cannot be closed', cancel.status >= 400 && c === 'BATCH_HAS_OPEN_TRAINEES' && after?.status === 'ACTIVE',
      '409 BATCH_HAS_OPEN_TRAINEES + batch remains ACTIVE', `HTTP ${cancel.status} ${c}, status=${after?.status || 'unknown'}`,
      `batch=${batch.id}, pending=${batch.pending_admissions}, approved=${batch.approved_admissions}, occupied=${batch.occupied_seats}`);
  } else {
    record('ACA-012', 'Open batch cannot be closed', false, 'Active batch with open trainees', 'NOT EXECUTED: no matching batch found');
  }

  // ACA-011: illegal lifecycle transition ACTIVE -> PLANNED is refused through
  // the transition table with the documented INVALID_BATCH_TRANSITION code.
  if (batch) {
    const invalid = await req(`/api/institutes/${instituteId}/batches/${batch.id}/status`, { method: 'POST', body: { status: 'PLANNED' } });
    const c = code(invalid);
    record('ACA-011', 'ACTIVE -> PLANNED lifecycle transition refused', invalid.status === 409 && c === 'INVALID_BATCH_TRANSITION',
      '409 INVALID_BATCH_TRANSITION', `HTTP ${invalid.status} ${c}`, `batch=${batch.id}; retest after OBS-01 fix`);
  }

  const out = {
    executedAt: new Date().toISOString(),
    apiBase: API_BASE,
    database: health.data.test_database,
    instituteId,
    total: results.length,
    passed: results.filter((r) => r.pass).length,
    failed: results.filter((r) => !r.pass).length,
    results,
  };
  fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
  console.log(`Targeted probes: ${out.passed}/${out.total} passed; output=${OUT}`);
  process.exitCode = out.failed ? 2 : 0;
}

main().catch((error) => {
  console.error(error.stack || error.message);
  try { fs.writeFileSync(OUT, JSON.stringify({ error: error.message, results }, null, 2), 'utf8'); } catch {}
  process.exitCode = 1;
});
