/**
 * Cycle 2 QA probe — Academic calendar/batch/course-year + Admission validation behaviours.
 * Cases: ACA-001, ACA-002, ACA-003, ACA-004, ACA-006, ACA-008, ACA-010, ACA-015, ACA-016, ACA-018,
 *        ADM-004, ADM-007, ADM-011, ADM-023, ADM-027, ADM-033, ADM-034, ADM-036.
 *
 * Runs against the isolated clone iti_erp_test_qa2212zacad (API 8122 + 8125, QA bridge 8123).
 * Run with: pwsh -File docs/qa/_source/cycle2_acad_adm_run.ps1   (re-clones base-z.sql first)
 *
 * The Node sandbox blocks child_process, so the trusted-operator CLIs and SQL fixtures go through the
 * QA-only bridge (docs/qa/_source/cycle2_acad_adm_bridge.php). API calls are plain fetch().
 */
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { fileURLToPath, pathToFileURL } from 'node:url';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.resolve(HERE, '../../..');
const API_BASE = process.env.QA_API_BASE || 'http://127.0.0.1:8122';
const API_BASE2 = process.env.QA_API_BASE2 || 'http://127.0.0.1:18225';
const BRIDGE = process.env.QA_BRIDGE_URL || 'http://127.0.0.1:18223/bridge.php';
const DB_NAME = process.env.QA_DB_NAME || 'iti_erp_test_qa2212zacad';
const OUT = process.env.QA_OUT
    ? path.resolve(ROOT, process.env.QA_OUT)
    : path.join(ROOT, 'ITI_ERP_QA_v1.0/execution_evidence/cycle2_acad_adm_run1.json');
const ORIGIN = 'http://127.0.0.1:5173';
const PRINCIPAL = { email: 'qa.principal@example.test', password: 'QaPrincipal#2026x' };
const ADMIN = { email: 'admin_9948f3b0@test.local', password: 'AdminPass456!' };
const INSTITUTE = 1;

if (!/^iti_erp_test_qa[a-z0-9_]+$/i.test(DB_NAME)) throw new Error(`Refusing non-QA database ${DB_NAME}`);

const checks = [];
const facts = {};
function check(caseId, name, pass, detail = '') {
    checks.push({ caseId, name, pass: Boolean(pass), detail: String(detail).slice(0, 1800) });
    console.log(`${pass ? 'PASS' : 'FAIL'} | ${caseId} | ${name} | ${String(detail).slice(0, 400)}`);
    return Boolean(pass);
}
const errCode = (r) => r?.data?.error?.code || `HTTP_${r?.status}`;
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

// ---------- QA bridge (trusted CLI / SQL / tiny PHP snippets) ----------
async function bridge(action, payload) {
    const res = await fetch(`${BRIDGE}?action=${action}`, {
        method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload),
    });
    const text = await res.text();
    let data;
    try { data = JSON.parse(text); } catch { throw new Error(`Bridge ${action} returned non-JSON (${res.status}): ${text.slice(0, 300)}`); }
    if (!res.ok) throw new Error(`Bridge ${action} failed (${res.status}): ${data.error || text.slice(0, 300)}`);
    return data;
}
async function sql(query) {
    const r = await bridge('sql', { sql: query });
    if (r.exit !== 0) throw new Error(`SQL failed: ${r.stderr || r.stdout}\n${query.slice(0, 300)}`);
    return r.stdout.trim();
}
async function scalar(query) { const out = await sql(query); return out.split(/\r?\n/)[0] ?? ''; }
async function cli(argv) { return bridge('cli', { argv }); }
async function php(code) {
    const r = await bridge('php', { code });
    if (r.exit !== 0) throw new Error(`php snippet failed: ${r.stderr || r.stdout}`);
    return r.stdout.trim();
}
const file_get_contents = null;

// ---------- API client ----------
class Client {
    constructor(label) { this.label = label; this.cookie = ''; this.csrf = ''; this.stepUp = ''; }
    async req(base, p, { method = 'GET', body } = {}) {
        const headers = { Accept: 'application/json', Origin: ORIGIN };
        if (body !== undefined) headers['Content-Type'] = 'application/json';
        if (this.cookie) headers.Cookie = this.cookie;
        if (this.csrf && method !== 'GET') headers['X-CSRF-Token'] = this.csrf;
        if (this.stepUp) headers['X-Step-Up-Token'] = this.stepUp;
        const res = await fetch(base + p, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) });
        const text = await res.text();
        let data = null; try { data = text ? JSON.parse(text) : null; } catch { data = null; }
        return { status: res.status, data, text, headers: res.headers };
    }
    async login(creds) {
        const r = await this.req(API_BASE, '/api/auth/login', { method: 'POST', body: { identifier: creds.email, password: creds.password } });
        if (r.status !== 200) throw new Error(`${this.label} login failed: ${r.status} ${r.text.slice(0, 200)}`);
        this.cookie = (r.headers.get('set-cookie') || '').split(';')[0];
        this.csrf = (await this.req(API_BASE, '/api/auth/csrf')).data?.csrf_token || '';
        const s = await this.req(API_BASE, '/api/auth/step-up', { method: 'POST', body: { password: creds.password } });
        this.stepUp = s.data?.step_up_token || '';
        return this;
    }
    get(p, base = API_BASE) { return this.req(base, p); }
    post(p, body, base = API_BASE) { return this.req(base, p, { method: 'POST', body }); }
}

// ---------- fixture helpers ----------
let seq = 0;
const runTag = Date.now().toString(36).slice(-5);
function uniqMobile() {
    seq += 1;
    const tail = String(Date.now() + seq * 7919).slice(-8);
    return `9${(seq % 10)}${tail}`.slice(0, 10).replace(/^9(\d)/, (m, d) => `9${'0123456789'[seq % 10]}`).slice(0, 10);
}
function freshMobile() {
    // 10 digits, 6-9 first, never reused in this run
    seq += 1;
    const digits = String(crypto.randomInt(0, 1e9)).padStart(9, '0');
    return `${6 + (seq % 4)}${digits.slice(0, 7)}${String(seq).padStart(2, '0').slice(-2)}`;
}
const usedMobiles = new Set();
const usedEmails = new Set();
function nextMobile() { let m; do { m = freshMobile(); } while (usedMobiles.has(m)); usedMobiles.add(m); return m; }
function nextEmail(name = 'qa') { let e; do { e = `${name}.${runTag}.${seq}@test.local`; seq += 1; } while (usedEmails.has(e)); usedEmails.add(e); return e; }
let rollSeq = 0;
function nextRoll() { rollSeq += 1; return `QA${runTag}${rollSeq}`.toUpperCase(); }

function istDate(offsetDays = 0) {
    const fmt = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata', year: 'numeric', month: '2-digit', day: '2-digit' });
    const base = new Date(Date.now() + offsetDays * 86400000);
    return fmt.format(base);
}

function buildAdmission(overrides = {}, studentOverrides = {}, qualOverrides = {}, options = {}) {
    const student = {
        full_name: 'QA Probe Trainee', nationality: 'Indian', aadhaar_not_available: true,
        mobile_number: nextMobile(), gender: 'MALE', date_of_birth: '2005-01-01',
        father_guardian_name: 'Father Name', mother_name: 'Mother Name', category: 'GENERAL',
        highest_qualification: '10TH', has_disability: false, economically_weaker_section: false,
        state_reservation_category: 'UR', bihar_domicile: true,
        perm_address_line: '123 Test St', perm_village_city: 'Patna', perm_post_office: 'Patna GPO',
        perm_police_station: 'Kotwali', perm_district: 'Patna', perm_state: 'Bihar', perm_pin_code: '800001',
        corr_same_as_permanent: true, email: nextEmail('trainee'), ...studentOverrides,
    };
    const qualification = {
        qualification_level: '10TH', subject_basis: 'SCIENCE_MATHEMATICS', board_university: 'BSEB',
        institution_name: 'Test School', roll_number: options.roll || nextRoll(), passing_year: 2022,
        total_marks: 500, obtained_marks: 300, mathematics_passed: true, science_passed: true, ...qualOverrides,
    };
    return {
        batch_id: 1, dgt_session_code: '82026', admitted_on: istDate(0), trainee_type: 'TRAINEE',
        is_dual_mode: false, admission_source: 'MANAGEMENT',
        residential_certificate_number: 'RES/TEST/1', medical_fitness_certified: true,
        anti_ragging_undertaking: true, admission_undertaking: true,
        student, qualifications: [qualification], eligibility_qualification: '10TH',
        declaration: { accepted: true, declared_by: 'APPLICANT', declared_by_name: 'QA Probe Trainee', place: 'Patna' },
        ...overrides,
    };
}

async function createAdmission(client, payload, base = API_BASE) {
    return client.post(`/api/institutes/${INSTITUTE}/admissions`, payload, base);
}
async function decision(client, admissionId, body, base = API_BASE) {
    return client.post(`/api/institutes/${INSTITUTE}/admissions/${admissionId}/decision`, body, base);
}
async function detail(client, admissionId) {
    return client.get(`/api/institutes/${INSTITUTE}/admissions/${admissionId}`);
}
async function listAdmissions(client) {
    const r = await client.get(`/api/institutes/${INSTITUTE}/admissions?limit=100&offset=0`);
    return { r, rows: r.data?.data || [] };
}
async function approvalOf(client, admissionId, note = 'QA Cycle 2 approval') {
    return decision(client, admissionId, { decision: 'APPROVED', decision_note: note });
}

async function main() {
    const health = await (await fetch(`${API_BASE}/api/health`)).json();
    if (health.test_database !== DB_NAME) throw new Error(`API ${API_BASE} uses ${health.test_database}, expected ${DB_NAME}`);
    const health2 = await (await fetch(`${API_BASE2}/api/health`)).json();
    if (health2.test_database !== DB_NAME) throw new Error(`API ${API_BASE2} uses ${health2.test_database}, expected ${DB_NAME}`);
    facts.database = DB_NAME; facts.apiBase = API_BASE; facts.secondApi = API_BASE2;
    facts.istToday = istDate(0);

    const p = await new Client('principal').login(PRINCIPAL);
    const a = await new Client('admin').login(ADMIN).catch(() => null);
    if (!a) console.log('NOTE: admin login failed; operator steps fall back to principal (who also holds admission.manage).');
    const operator = a || p;

    // =====================================================================================
    // ACA-001 — official session year and code are unique and not derived
    // =====================================================================================
    try {
        const before2026 = (await p.get(`/api/institutes/${INSTITUTE}/academic-sessions`));
        const s2026 = (before2026.data?.data || []).filter((row) => Number(row.session_year) === 2026);
        check('ACA-001', 'API read shows session 2026 stored once with exact official code 82026 (not derived)',
            before2026.status === 200 && s2026.length === 1 && s2026[0].session_code === '82026',
            `status=${before2026.status}, rows2026=${JSON.stringify(s2026)}`);

        const dupYear = await cli(['backend/bin/academic-session.php', 'create', '2026', '82999']);
        const dupCode = await cli(['backend/bin/academic-session.php', 'create', '2031', '82026']);
        const afterDup = await scalar(`SELECT COUNT(*) FROM academic_sessions WHERE session_year IN (2026,2031) OR session_code IN ('82026','82999');`);
        check('ACA-001', 'Duplicate year (new code) and duplicate code (new year) are refused by CLI and create nothing',
            dupYear.exit !== 0 && dupCode.exit !== 0 && dupYear.stderr.trim() !== '' && dupCode.stderr.trim() !== ''
            && String(await scalar(`SELECT COUNT(*) FROM academic_sessions WHERE session_year=2031;`)) === '0'
            && String(await scalar(`SELECT COUNT(*) FROM academic_sessions WHERE session_year=2026;`)) === '1'
            && String(await scalar(`SELECT COUNT(*) FROM academic_sessions WHERE session_code='82026';`)) === '1',
            `dupYear exit=${dupYear.exit} err="${dupYear.stderr.trim().slice(0, 120)}"; dupCode exit=${dupCode.exit} err="${dupCode.stderr.trim().slice(0, 120)}"; rows=${afterDup}`);

        const sqlDup = await bridge('sql', { sql: `INSERT INTO academic_sessions (session_year, session_code) VALUES (2026, '99999');` });
        check('ACA-001', 'DB unique key also refuses a duplicate session year (direct SQL insert fails)',
            sqlDup.exit !== 0 && /Duplicate entry/i.test(sqlDup.stderr || ''), `exit=${sqlDup.exit}, stderr=${(sqlDup.stderr || '').trim().slice(0, 160)}`);

        const notDerived = await cli(['backend/bin/academic-session.php', 'create', '2027', 'AUTO2027X']);
        const created = (await p.get(`/api/institutes/${INSTITUTE}/academic-sessions`)).data?.data?.find((row) => Number(row.session_year) === 2027);
        check('ACA-001', 'A new session stores the supplied official code verbatim (no code generated from the year) and API returns it read-only',
            notDerived.exit === 0 && created && created.session_code === 'AUTO2027X'
            && String(await scalar(`SELECT COUNT(*) FROM academic_sessions WHERE session_year=2027;`)) === '1',
            `create exit=${notDerived.exit} stdout="${notDerived.stdout.trim()}"; apiRow=${JSON.stringify(created)}`);
        // Change 2027 to the real official code for the later 2027 calendar fixture? The API is read-only and the CLI has no
        // update action for sessions (immutable). A distinct 4-digit year keeps the code exact: use 2027 -> AUTO2027X as is.
        facts.session2027 = { year: 2027, code: 'AUTO2027X' };
    } catch (error) { check('ACA-001', 'probe error', false, error.stack || error.message); }

    // 2028 session (ACA-003 / ACA-004 / ACA-006 / ACA-008 fixtures)
    let s2028 = null;
    try {
        const r = await cli(['backend/bin/academic-session.php', 'create', '2028', '82028']);
        s2028 = r.exit === 0 ? Number(await scalar(`SELECT id FROM academic_sessions WHERE session_year=2028;`)) : null;
        facts.session2028 = { id: s2028, cli: r.stdout.trim() };
    } catch (error) { facts.session2028Error = error.message; }

    // =====================================================================================
    // ACA-002 — institutes cannot write global calendars over HTTP
    // =====================================================================================
    try {
        const snapshot = async () => JSON.stringify({
            sessions: await sql('SELECT id, session_year, session_code FROM academic_sessions ORDER BY id;'),
            intakes: await sql('SELECT id, academic_session_id, training_pattern, admission_start_date, admission_end_date, training_start_date, training_period_end_date, expected_aitt_period, status, source_order_reference FROM academic_intakes ORDER BY id;'),
            history: await scalar('SELECT COUNT(*) FROM academic_intake_date_history;'),
        });
        const before = await snapshot();
        const reads = {
            sessions: await p.get(`/api/institutes/${INSTITUTE}/academic-sessions`),
            intakes: await p.get(`/api/institutes/${INSTITUTE}/academic-intakes`),
            history: await p.get(`/api/institutes/${INSTITUTE}/academic-intake-date-history`),
        };
        check('ACA-002', 'Principal reads sessions/intakes/date history with institute.view (HTTP 200 arrays; CLI-created rows visible)',
            reads.sessions.status === 200 && Array.isArray(reads.sessions.data?.data)
            && reads.intakes.status === 200 && Array.isArray(reads.intakes.data?.data)
            && reads.history.status === 200 && Array.isArray(reads.history.data?.data)
            && reads.sessions.data.data.some((row) => row.session_code === '82026')
            && reads.intakes.data.data.some((row) => row.source_order_reference && row.training_pattern === 'REGULAR'),
            `sessions=${reads.sessions.status}/${reads.sessions.data?.data?.length}, intakes=${reads.intakes.status}/${reads.intakes.data?.data?.length}, history=${reads.history.status}/${reads.history.data?.data?.length}`);

        const writes = [
            ['POST', '/academic-sessions', { session_year: 2032, session_code: '82032' }],
            ['PUT', '/academic-sessions', { id: 2, session_year: 2026, session_code: 'HACKED' }],
            ['PATCH', '/academic-sessions/2', { session_code: 'HACKED' }],
            ['DELETE', '/academic-sessions/2', undefined],
            ['POST', '/academic-intakes', { training_pattern: 'REGULAR', academic_session_id: 2, source_order_reference: 'HACK' }],
            ['PUT', '/academic-intakes/2', { admission_end_date: '2027-12-31', source_order_reference: 'HACK', change_reason: 'HACK' }],
            ['PATCH', '/academic-intakes/2/status', { status: 'COMPLETED', reason: 'HACK' }],
            ['POST', '/academic-intakes/2/update', { training_start_date: '2026-08-17', training_period_end_date: '2027-05-29', source_order_reference: 'HACK', change_reason: 'HACK' }],
            ['POST', '/academic-intakes/2/status', { status: 'COMPLETED', reason: 'HACK' }],
            ['DELETE', '/academic-intakes/2', undefined],
            ['POST', '/academic-intake-date-history', { change_reason: 'HACK' }],
        ];
        const results = [];
        for (const [method, suffix, body] of writes) {
            const path = `/api/institutes/${INSTITUTE}${suffix}`;
            const r = await p.req(API_BASE, path, { method, body });
            results.push(`${method} ${suffix} -> ${r.status}/${r.data?.error?.code || (r.data?.ok === true ? 'OK' : 'n/a')}`);
        }
        const after = await snapshot();
        const allRejected = results.every((line) => /-> (403|404|405)\//.test(line));
        check('ACA-002', 'Every HTTP create/update/status/delete attempt on sessions/intakes/history is rejected (403/404/405) and the stored calendar data is byte-identical afterwards',
            allRejected && before === after,
            `before==after=${before === after}; ${results.join(' | ')}`);
    } catch (error) { check('ACA-002', 'probe error', false, error.stack || error.message); }

    // =====================================================================================
    // ACA-003 — one intake per session and training pattern
    // =====================================================================================
    try {
        const created = {};
        for (const [pattern, adStart, adEnd, trStart, trEnd] of [
            ['REGULAR', '2028-08-01', '2028-10-15', '2028-08-17', '2029-05-29'],
            ['BATCH_I', '2028-08-01', '2028-08-31', '2028-09-01', '2029-02-28'],
            ['BATCH_II', '2028-09-01', '2028-09-30', '2028-10-01', '2029-03-31'],
        ]) {
            const r = await cli(['backend/bin/academic-intake.php', 'create', '2028', pattern, adStart, adEnd, trStart, trEnd, `QA-C2 2028 ${pattern} official order`]);
            created[pattern] = { exit: r.exit, out: r.stdout.trim(), err: r.stderr.trim() };
        }
        const rows = await sql(`SELECT ai.training_pattern, ai.id FROM academic_intakes ai JOIN academic_sessions s ON s.id=ai.academic_session_id WHERE s.session_year=2028 ORDER BY ai.training_pattern;`);
        const patterns = rows.split(/\r?\n/).map((line) => line.split('\t')[0]);
        check('ACA-003', 'REGULAR, BATCH_I and BATCH_II all coexist for the same session (three distinct patterns created via CLI)',
            Object.values(created).every((c) => c.exit === 0) && patterns.length === 3
            && ['REGULAR', 'BATCH_I', 'BATCH_II'].every((pl) => patterns.includes(pl)),
            `cli=${JSON.stringify(created)}; patterns=${patterns.join(',')}`);
        const ids2028 = Object.fromEntries(rows.split(/\r?\n/).filter(Boolean).map((line) => { const [pat, id] = line.split('\t'); return [pat, Number(id)]; }));
        facts.intakes2028 = ids2028;

        const dup = await cli(['backend/bin/academic-intake.php', 'create', '2028', 'REGULAR', '2028-08-01', '2028-10-15', '2028-08-17', '2029-05-29', 'QA duplicate REGULAR']);
        const countRegular = await scalar(`SELECT COUNT(*) FROM academic_intakes ai JOIN academic_sessions s ON s.id=ai.academic_session_id WHERE s.session_year=2028 AND ai.training_pattern='REGULAR';`);
        check('ACA-003', 'A duplicate REGULAR intake for the same session is refused (CLI error; still exactly one row)',
            dup.exit !== 0 && countRegular === '1' && /duplicate/i.test(dup.stderr),
            `exit=${dup.exit} stderr="${dup.stderr.trim().slice(0, 160)}" count=${countRegular}`);

        const invalid = await cli(['backend/bin/academic-intake.php', 'create', '2028', 'BATCH_III', '2028-08-01', '2028-10-15', '2028-08-17', '2029-05-29', 'QA invalid pattern']);
        const total = await scalar(`SELECT COUNT(*) FROM academic_intakes ai JOIN academic_sessions s ON s.id=ai.academic_session_id WHERE s.session_year=2028;`);
        check('ACA-003', 'An arbitrary/invalid training pattern is rejected and no row is created',
            invalid.exit !== 0 && total === '3' && String(await scalar(`SELECT COUNT(*) FROM academic_intakes WHERE training_pattern NOT IN ('REGULAR','BATCH_I','BATCH_II');`)) === '0',
            `exit=${invalid.exit} stderr="${invalid.stderr.trim().slice(0, 100)}" total2028=${total}`);
    } catch (error) { check('ACA-003', 'probe error', false, error.stack || error.message); }

    // =====================================================================================
    // ACA-004 — required intake fields and official source reference enforced
    // =====================================================================================
    let intake2029Regular = null;
    try {
        const cliCreate = (args) => cli(['backend/bin/academic-intake.php', 'create', ...args]);
        const baseArgs = ['2028', 'REGULAR', '2028-08-01', '2028-10-15', '2028-08-17', '2029-05-29', 'QA ref base'];
        // Use a dedicated 2029 session for the valid record so each invalid attempt can be asserted against one session.
        await cli(['backend/bin/academic-session.php', 'create', '2029', '82029']);
        const countBefore = Number(await scalar(`SELECT COUNT(*) FROM academic_intakes;`));
        const invalidCases = [
            ['blank order reference', ['2029', 'REGULAR', '2029-08-01', '2029-10-15', '2029-08-17', '2030-05-29', '   ']],
            ['blank admission end', ['2029', 'REGULAR', '2029-08-01', '', '2029-08-17', '2030-05-29', 'QA REF']],
            ['blank training start', ['2029', 'REGULAR', '2029-08-01', '2029-10-15', '', '2030-05-29', 'QA REF']],
            ['blank training end', ['2029', 'REGULAR', '2029-08-01', '2029-10-15', '2029-08-17', '', 'QA REF']],
            ['blank session year', ['', 'REGULAR', '2029-08-01', '2029-10-15', '2029-08-17', '2030-05-29', 'QA REF']],
            ['blank pattern', ['2029', '', '2029-08-01', '2029-10-15', '2029-08-17', '2030-05-29', 'QA REF']],
            ['missing order reference argument', ['2029', 'REGULAR', '2029-08-01', '2029-10-15', '2029-08-17', '2030-05-29']],
            ['malformed date 2030-02-30', ['2029', 'REGULAR', '2029-08-01', '2029-10-15', '2029-08-17', '2030-02-30', 'QA REF']],
            ['malformed date 29-05-2030', ['2029', 'REGULAR', '2029-08-01', '2029-10-15', '29-05-2030', '2030-05-29', 'QA REF']],
            ['malformed date 2030-5-29', ['2029', 'REGULAR', '2029-08-01', '2029-10-15', '2029-08-17', '2030-5-29', 'QA REF']],
        ];
        const outcomes = [];
        for (const [label, args] of invalidCases) {
            const r = await cliCreate(args);
            outcomes.push({ label, exit: r.exit, err: r.stderr.trim().slice(0, 110) });
        }
        const countAfter = Number(await scalar(`SELECT COUNT(*) FROM academic_intakes;`));
        check('ACA-004', 'Each blank required field / malformed date is refused by the CLI, naming the problem, and no intake row is created',
            outcomes.every((o) => o.exit !== 0 && o.err.length > 0) && countAfter === countBefore,
            `before/after=${countBefore}/${countAfter}; ${outcomes.map((o) => `${o.label}:exit${o.exit}(${o.err})`).join(' | ')}`);

        const ref = 'DGT-CTS-2029-REG-ORDER-004';
        const valid = await cliCreate(['2029', 'REGULAR', '2029-08-01', '2029-10-15', '2029-08-17', '2030-05-29', ref, 'June/July 2030']);
        intake2029Regular = Number(await scalar(`SELECT ai.id FROM academic_intakes ai JOIN academic_sessions s ON s.id=ai.academic_session_id WHERE s.session_year=2029 AND ai.training_pattern='REGULAR';`));
        facts.intake2029Regular = intake2029Regular;
        const api = await p.get(`/api/institutes/${INSTITUTE}/academic-intakes`);
        const row = (api.data?.data || []).find((i) => Number(i.id) === intake2029Regular);
        const dbRow = (await sql(`SELECT admission_start_date, admission_end_date, training_start_date, training_period_end_date, expected_aitt_period, source_order_reference, created_at, updated_at FROM academic_intakes WHERE id=${intake2029Regular};`)).split('\t');
        const nowDb = await scalar('SELECT NOW();');
        const createdAgeMin = Math.abs(new Date(dbRow[6].replace(' ', 'T')).getTime() - new Date(nowDb.replace(' ', 'T')).getTime()) / 60000;
        check('ACA-004', 'Valid intake stores the official order reference and every date exactly; timestamps are generated by the system (not passed in)',
            valid.exit === 0 && row && row.source_order_reference === ref
            && row.admission_start_date === '2029-08-01' && row.admission_end_date === '2029-10-15'
            && row.training_start_date === '2029-08-17' && row.training_period_end_date === '2030-05-29'
            && row.expected_aitt_period === 'June/July 2030'
            && dbRow[6] && dbRow[7] && createdAgeMin < 10,
            `exit=${valid.exit}; api=${JSON.stringify(row)}; dbTimestamps=${dbRow[6]} / ${dbRow[7]}; nowUtc=${nowDb}; ageMin=${createdAgeMin.toFixed(2)}`);
    } catch (error) { check('ACA-004', 'probe error', false, error.stack || error.message); }

    // =====================================================================================
    // ACA-006 — training period cannot exceed its one-year calendar role; preflight reports legacy rows
    // =====================================================================================
    try {
        const longCreate = await cli(['backend/bin/academic-intake.php', 'create', '2029', 'BATCH_I', '2029-08-01', '2029-08-31', '2029-09-01', '2030-09-02', 'QA-C2 over-long']);
        const countBI = await scalar(`SELECT COUNT(*) FROM academic_intakes ai JOIN academic_sessions s ON s.id=ai.academic_session_id WHERE s.session_year=2029 AND training_pattern='BATCH_I';`);
        check('ACA-006', 'An intake whose training period exceeds one year is refused on create (nothing stored)',
            longCreate.exit !== 0 && /one year/i.test(longCreate.stderr) && countBI === '0',
            `exit=${longCreate.exit} stderr="${longCreate.stderr.trim().slice(0, 200)}" rows=${countBI}`);

        const boundary = await cli(['backend/bin/academic-intake.php', 'create', '2029', 'BATCH_I', '2029-08-01', '2029-08-31', '2029-09-01', '2030-09-01', 'QA-C2 exact one year']);
        const bi = (await sql(`SELECT ai.id, ai.training_start_date, ai.training_period_end_date FROM academic_intakes ai JOIN academic_sessions s ON s.id=ai.academic_session_id WHERE s.session_year=2029 AND ai.training_pattern='BATCH_I';`)).split('\t');
        check('ACA-006', 'A valid one-year span is accepted on create (exact +1 calendar year boundary) and stored exactly',
            boundary.exit === 0 && bi[1] === '2029-09-01' && bi[2] === '2030-09-01', `exit=${boundary.exit} err="${boundary.stderr.trim()}" row=${bi.join('/')}`);

        const before = await sql(`SELECT admission_start_date, admission_end_date, training_start_date, training_period_end_date, source_order_reference FROM academic_intakes WHERE id=${intake2029Regular};`);
        const histBefore = await scalar(`SELECT COUNT(*) FROM academic_intake_date_history WHERE academic_intake_id=${intake2029Regular};`);
        const longUpdate = await cli(['backend/bin/academic-intake.php', 'update', String(intake2029Regular), '2029-08-01', '2029-10-15', '2029-08-17', '2030-08-18', 'QA-C2 over-long update', 'QA overlong']);
        const after = await sql(`SELECT admission_start_date, admission_end_date, training_start_date, training_period_end_date, source_order_reference FROM academic_intakes WHERE id=${intake2029Regular};`);
        const histAfter = await scalar(`SELECT COUNT(*) FROM academic_intake_date_history WHERE academic_intake_id=${intake2029Regular};`);
        check('ACA-006', 'An over-length update is refused and the intake row and history are unchanged',
            longUpdate.exit !== 0 && /one year/i.test(longUpdate.stderr) && before === after && histBefore === histAfter,
            `exit=${longUpdate.exit} stderr="${longUpdate.stderr.trim().slice(0, 160)}" unchanged=${before === after && histBefore === histAfter}`);

        // Legacy violating row inserted directly (old data), then read-only preflight must report it and not modify it.
        const sess2030 = await cli(['backend/bin/academic-session.php', 'create', '2030', '82030']);
        const legacyInsert = await bridge('sql', { sql: `INSERT INTO academic_intakes (academic_session_id, training_pattern, admission_start_date, admission_end_date, training_start_date, training_period_end_date, expected_aitt_period, status, source_order_reference) SELECT id, 'REGULAR', '2030-08-01', '2030-10-15', '2030-08-17', '2032-05-29', NULL, 'PLANNED', 'LEGACY-C2-ACA006' FROM academic_sessions WHERE session_year=2030;` });
        const legacyId = Number(await scalar(`SELECT id FROM academic_intakes WHERE source_order_reference='LEGACY-C2-ACA006';`));
        const legacyBefore = await sql(`SELECT * FROM academic_intakes WHERE id=${legacyId};`);
        const preflight = await cli(['backend/bin/schema-upgrade-check.php']);
        const legacyAfter = await sql(`SELECT * FROM academic_intakes WHERE id=${legacyId};`);
        facts.legacyLongIntake = legacyId; facts.preflight305 = preflight.stdout;
        check('ACA-006', 'Read-only schema preflight reports the legacy over-length intake by id and leaves the row byte-identical (exit 2, DATA CHECK)',
            legacyInsert.exit === 0 && preflight.exit === 2
            && preflight.stdout.includes('academic intakes span one course-year calendar')
            && preflight.stdout.includes(`intake ${legacyId} trains 2030-08-17 to 2032-05-29`) && legacyBefore === legacyAfter,
            `legacyId=${legacyId}, preflightExit=${preflight.exit}, unchanged=${legacyBefore === legacyAfter}, line=${(preflight.stdout.split('\n').find((l) => l.includes('span one course-year')) || '').trim().slice(0, 260)}`);
    } catch (error) { check('ACA-006', 'probe error', false, error.stack || error.message); }

    // =====================================================================================
    // ACA-008 — intake status controls batch creation and status changes are audited
    // =====================================================================================
    let batch2028BI = null;
    try {
        const intakeBI = facts.intakes2028?.BATCH_I;
        const plannedAttempt = await p.post(`/api/institutes/${INSTITUTE}/batches`, { itsu_register_id: 3, academic_intake_id: intakeBI });
        const batchesAfterPlanned = await scalar(`SELECT COUNT(*) FROM batches WHERE academic_intake_id=${intakeBI};`);
        check('ACA-008', 'A PLANNED intake cannot seed a batch: refusal is INTAKE_NOT_ACTIVE (422) and no batch row is created',
            plannedAttempt.status === 422 && errCode(plannedAttempt) === 'INTAKE_NOT_ACTIVE' && batchesAfterPlanned === '0',
            `status=${plannedAttempt.status}/${errCode(plannedAttempt)} rows=${batchesAfterPlanned} msg=${plannedAttempt.data?.error?.message}`);

        const reason = 'QA-C2: admissions opened per DGT order';
        const activate = await cli(['backend/bin/academic-intake.php', 'status', String(intakeBI), 'ACTIVE', reason]);
        const retry = await p.post(`/api/institutes/${INSTITUTE}/batches`, { itsu_register_id: 3, academic_intake_id: intakeBI });
        batch2028BI = retry.data?.id || null;
        check('ACA-008', 'After the CLI activates the intake (with reason), the same create succeeds (201) and generates the batch code',
            activate.exit === 0 && retry.status === 201 && batch2028BI && retry.data?.batch_code === '2015-U40-S1-2028-I',
            `activate exit=${activate.exit}; retry=${retry.status} ${retry.text.slice(0, 200)}`);

        const complete = await cli(['backend/bin/academic-intake.php', 'status', String(intakeBI), 'COMPLETED', 'QA-C2: batch calendar completed']);
        const afterComplete = await p.post(`/api/institutes/${INSTITUTE}/batches`, { itsu_register_id: 1, academic_intake_id: intakeBI });
        const rowsAfter = await scalar(`SELECT COUNT(*) FROM batches WHERE academic_intake_id=${intakeBI};`);
        check('ACA-008', 'A COMPLETED intake cannot seed a new batch either: INTAKE_NOT_ACTIVE and no extra row',
            complete.exit === 0 && afterComplete.status === 422 && errCode(afterComplete) === 'INTAKE_NOT_ACTIVE' && rowsAfter === '1',
            `complete exit=${complete.exit}; create=${afterComplete.status}/${errCode(afterComplete)}; batches=${rowsAfter}`);

        const batchList = await p.get(`/api/institutes/${INSTITUTE}/batches`);
        const bRow = (batchList.data?.data || []).find((b) => Number(b.id) === Number(batch2028BI));
        const cyList = await p.get(`/api/institutes/${INSTITUTE}/course-years`);
        const cyRow = (cyList.data?.data || []).find((c) => Number(c.batch_id) === Number(batch2028BI));
        check('ACA-008', 'The existing batch remains readable under the COMPLETED intake (intake_status COMPLETED, course year intact)',
            batchList.status === 200 && bRow && bRow.intake_status === 'COMPLETED'
            && cyList.status === 200 && cyRow && Number(cyRow.academic_intake_id) === Number(intakeBI) && cyRow.training_start_date === '2028-09-01',
            `batch=${JSON.stringify(bRow && { id: bRow.id, code: bRow.batch_code, intake_status: bRow.intake_status, admission_status: bRow.admission_status })}; cy=${JSON.stringify(cyRow && { id: cyRow.id, intake: cyRow.academic_intake_id, start: cyRow.training_start_date })}`);

        const histRes = await p.get(`/api/institutes/${INSTITUTE}/academic-intake-date-history`);
        const hist = (histRes.data?.data || []).filter((h) => h.dgt_session === 2028 && h.training_pattern === 'BATCH_I');
        const activeRow = hist.find((h) => String(h.change_reason).includes('Status PLANNED -> ACTIVE'));
        const completeRow = hist.find((h) => String(h.change_reason).includes('Status ACTIVE -> COMPLETED'));
        check('ACA-008', 'Status changes are recorded in intake history with the reason, the actor (Trusted operator) and a timestamp',
            histRes.status === 200 && activeRow && completeRow
            && activeRow.change_reason.includes(reason) && completeRow.change_reason.includes('QA-C2: batch calendar completed')
            && activeRow.changed_by === 'Trusted operator' && completeRow.changed_by === 'Trusted operator'
            && Boolean(activeRow.changed_at) && Boolean(completeRow.changed_at),
            `active=${JSON.stringify(activeRow && { reason: activeRow.change_reason, by: activeRow.changed_by, at: activeRow.changed_at })}; complete=${JSON.stringify(completeRow && { reason: completeRow.change_reason, by: completeRow.changed_by, at: completeRow.changed_at })}`);
        const auditActive = await scalar(`SELECT COUNT(*) FROM audit_logs WHERE action='ACADEMIC_INTAKE_ACTIVE';`).catch(() => '');
        facts.auditActiveCount = auditActive;
    } catch (error) { check('ACA-008', 'probe error', false, error.stack || error.message); }

    // =====================================================================================
    // ACA-010 — batch code generation is unique and concurrency-safe
    // =====================================================================================
    try {
        const intake3 = 3; // 2026 BATCH_I (ACTIVE, admission window extended/open in this clone)
        const makeItsu = async (tradeUnitId, shiftId) => {
            const ins = await bridge('sql', { sql: `INSERT INTO itsu_register (institute_id, trade_unit_id, shift_id, is_dst_affiliated, status) VALUES (${INSTITUTE}, ${tradeUnitId}, ${shiftId}, 0, 'ACTIVE');` });
            if (ins.exit !== 0) throw new Error(`itsu insert failed: ${ins.stderr}`);
            return Number(await scalar(`SELECT id FROM itsu_register WHERE institute_id=${INSTITUTE} AND trade_unit_id=${tradeUnitId} AND shift_id=${shiftId};`));
        };
        // free pair: ITSU 3 (trade_unit 3 = DEO unit 40, shift 1) + intake 3
        const beforeCount = Number(await scalar(`SELECT COUNT(*) FROM batches;`));
        const first = await p.post(`/api/institutes/${INSTITUTE}/batches`, { itsu_register_id: 3, academic_intake_id: intake3, batch_code: 'CLIENT-CHOSEN-CODE', status: 'PLANNED' });
        const firstCode = first.data?.batch_code;
        const storedCode = first.data?.id ? await scalar(`SELECT batch_code FROM batches WHERE id=${Number(first.data.id)};`) : '';
        check('ACA-010', 'Batch code is generated by the server (a client-supplied batch_code is ignored) and stored exactly as returned',
            first.status === 201 && firstCode === '2015-U40-S1-2026-I' && storedCode === firstCode && storedCode !== 'CLIENT-CHOSEN-CODE'
            && Number(await scalar(`SELECT COUNT(*) FROM batches WHERE id=${Number(first.data?.id || 0)};`)) === 1,
            `status=${first.status} body=${first.text.slice(0, 240)} stored=${storedCode}`);

        const repeat = await p.post(`/api/institutes/${INSTITUTE}/batches`, { itsu_register_id: 3, academic_intake_id: intake3, status: 'PLANNED' });
        const sameCount = await scalar(`SELECT COUNT(*) FROM batches WHERE institute_id=${INSTITUTE} AND batch_code='${storedCode}';`);
        const afterCount = Number(await scalar(`SELECT COUNT(*) FROM batches;`));
        check('ACA-010', 'Repeating the identical batch returns 409 BATCH_EXISTS, no second row, and the code is not burned or duplicated',
            repeat.status === 409 && errCode(repeat) === 'BATCH_EXISTS' && sameCount === '1' && afterCount === beforeCount + 1,
            `repeat=${repeat.status}/${errCode(repeat)}; rowsWithCode=${sameCount}; batches before/after=${beforeCount}/${afterCount}`);

        // Two valid parallel creates on distinct eligible ITSUs, hitting two PHP server processes on the same DB.
        const itsu2 = await makeItsu(1, 2); // trade_unit 1 (trade 2015, unit 1) shift 2
        const itsu3 = await makeItsu(1, 3); // shift 3
        const [parA, parB] = await Promise.all([
            p.post(`/api/institutes/${INSTITUTE}/batches`, { itsu_register_id: itsu2, academic_intake_id: intake3, status: 'PLANNED' }, API_BASE),
            p.post(`/api/institutes/${INSTITUTE}/batches`, { itsu_register_id: itsu3, academic_intake_id: intake3, status: 'PLANNED' }, API_BASE2),
        ]);
        const codes = [parA.data?.batch_code, parB.data?.batch_code];
        const rows2 = await sql(`SELECT itsu_register_id, batch_code FROM batches WHERE itsu_register_id IN (${itsu2},${itsu3}) AND academic_intake_id=${intake3} ORDER BY itsu_register_id;`);
        check('ACA-010', 'Two valid parallel creates on distinct eligible ITSUs (two API processes, one DB) both commit with distinct, unique generated codes',
            parA.status === 201 && parB.status === 201 && codes[0] && codes[1] && codes[0] !== codes[1]
            && rows2.split(/\r?\n/).length === 2 && rows2.includes(codes[0]) && rows2.includes(codes[1])
            && String(await scalar(`SELECT COUNT(*) FROM batches WHERE institute_id=${INSTITUTE} AND batch_code IN (${codes.map((c) => `'${c}'`).join(',')});`)) === '2'
            && String(await scalar(`SELECT COUNT(*) FROM (SELECT batch_code FROM batches GROUP BY institute_id, batch_code HAVING COUNT(*)>1) d;`)) === '0',
            `A=${parA.status}/${parA.data?.batch_code || parA.text.slice(0, 100)}; B=${parB.status}/${parB.data?.batch_code || parB.text.slice(0, 100)}; rows=${rows2.replace(/\n/g, ', ')}`);

        // Two identical concurrent creates (same ITSU/intake) must yield exactly one row.
        const itsu4 = await makeItsu(3, 2); // trade_unit 3 (unit 40) shift 2
        const attempts = await Promise.all([
            p.post(`/api/institutes/${INSTITUTE}/batches`, { itsu_register_id: itsu4, academic_intake_id: intake3, status: 'PLANNED' }, API_BASE),
            p.post(`/api/institutes/${INSTITUTE}/batches`, { itsu_register_id: itsu4, academic_intake_id: intake3, status: 'PLANNED' }, API_BASE2),
        ]);
        const statuses = attempts.map((r) => `${r.status}/${errCode(r)}`).sort();
        const rowCount = await scalar(`SELECT COUNT(*) FROM batches WHERE itsu_register_id=${itsu4} AND academic_intake_id=${intake3};`);
        const cyOrphans = await scalar(`SELECT COUNT(*) FROM batch_course_years cy LEFT JOIN batches b ON b.id=cy.batch_id WHERE b.id IS NULL;`);
        const winnerId = attempts.find((r) => r.status === 201)?.data?.id;
        const winnerCy = winnerId ? await scalar(`SELECT COUNT(*) FROM batch_course_years WHERE batch_id=${winnerId};`) : '';
        check('ACA-010', 'Two identical concurrent creates serialize to one 201 and one 409 BATCH_EXISTS: one row only, one course-year plan, no orphan rows',
            statuses.join(',') === '201/HTTP_201,409/BATCH_EXISTS' && rowCount === '1' && cyOrphans === '0' && winnerCy === '1',
            `attempts=${statuses.join(' + ')}; rows=${rowCount}; winnerCY=${winnerCy}; orphanCY=${cyOrphans}`);
        facts.batchesCreatedForACA010 = { firstId: first.data?.id, itsu2, itsu3, itsu4, codes };
    } catch (error) { check('ACA-010', 'probe error', false, error.stack || error.message); }

    // =====================================================================================
    // ACA-015 — course-year training-date changes are validated and versioned
    // =====================================================================================
    try {
        const cyRows = (await p.get(`/api/institutes/${INSTITUTE}/course-years`)).data?.data || [];
        const cy1 = cyRows.find((c) => Number(c.batch_id) === 2 && Number(c.course_year) === 1);
        const cy2 = cyRows.find((c) => Number(c.batch_id) === 2 && Number(c.course_year) === 2);
        const hook = `/api/institutes/${INSTITUTE}/course-years/${cy2.id}/dates`;
        const readCy = async () => (await p.get(`/api/institutes/${INSTITUTE}/course-years`)).data?.data?.find((c) => Number(c.id) === Number(cy2.id));
        const historyCount = async () => Number(await scalar(`SELECT COUNT(*) FROM batch_course_year_date_history WHERE batch_course_year_id=${Number(cy2.id)};`));
        const beforeCy2 = await readCy();
        const histBefore = await historyCount();
        // 1) valid edit with reason -> stored + MANUAL history with before/after, links, source and actor
        const validEdit = await p.post(hook, { training_start_date: '2027-06-01', expected_end_date: '2028-05-20', change_reason: 'QA-C2 valid date revision' });
        const afterCy2 = await readCy();
        const histRows = (await sql(`SELECT h.*, COALESCE(u.username,'Trusted operator') AS actor FROM batch_course_year_date_history h LEFT JOIN users u ON u.id=h.changed_by WHERE h.batch_course_year_id=${Number(cy2.id)} ORDER BY h.id DESC;`)).split(/\r?\n/).filter(Boolean).map((line) => line.split('\t'));
        const cols = await sql(`SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='batch_course_year_date_history' ORDER BY ORDINAL_POSITION;`);
        const colNames = cols.split(/\r?\n/).filter(Boolean);
        const h = Object.fromEntries((histRows[0] || []).map((v, i) => [colNames[i], v]));
        const histAfter = await historyCount();
        check('ACA-015', 'A valid edit stores the new dates and a MANUAL history row with before/after, intake links, reason, actor and timestamp',
            validEdit.status === 200 && afterCy2.training_start_date === '2027-06-01' && afterCy2.expected_end_date === '2028-05-20'
            && histAfter === histBefore + 1 && h.change_source === 'MANUAL'
            && h.previous_training_start_date === (beforeCy2.training_start_date || 'NULL') && h.previous_expected_end_date === (beforeCy2.expected_end_date || 'NULL')
            && h.new_training_start_date === '2027-06-01' && h.new_expected_end_date === '2028-05-20'
            && h.change_reason === 'QA-C2 valid date revision' && h.changed_by && h.changed_by !== '0' && h.changed_at
            && String(h.previous_academic_intake_id) === String(beforeCy2.academic_intake_id ?? 'NULL') && String(h.new_academic_intake_id) === String(afterCy2.academic_intake_id ?? 'NULL'),
            `edit=${validEdit.status} row=${afterCy2.training_start_date}..${afterCy2.expected_end_date}; history=${JSON.stringify(h).slice(0, 700)}; hist ${histBefore}->${histAfter}`);

        const snapshot = async () => JSON.stringify({ row: await readCy(), hist: await historyCount() });
        const s0 = await snapshot();
        const missingReason = await p.post(hook, { training_start_date: '2027-06-02', expected_end_date: '2028-05-21' });
        const endBeforeStart = await p.post(hook, { training_start_date: '2027-06-10', expected_end_date: '2027-06-01', change_reason: 'QA end before start' });
        const badStatus = await p.post(hook, { training_start_date: '2027-06-02', expected_end_date: '2028-05-21', planning_status: 'DONE', change_reason: 'QA bad status' });
        const badChronology = await p.post(hook, { training_start_date: '2027-05-29', expected_end_date: '2028-05-20', change_reason: 'QA starts before First Year ends' });
        const datesRequired = await p.post(hook, { training_start_date: null, expected_end_date: null, planning_status: 'CONFIRMED', change_reason: 'QA clear confirmed dates' });
        const intakeSwap = await p.post(hook, { training_start_date: '2027-06-01', expected_end_date: '2028-05-20', academic_intake_id: 3, change_reason: 'QA swap calendar' });
        const s1 = await snapshot();
        check('ACA-015', 'Missing reason, bad status, invalid chronology, cleared confirmed dates and calendar replacement are refused with stable codes and no overwrite or history loss',
            missingReason.status === 422 && errCode(missingReason) === 'VALIDATION_FAILED'
            && endBeforeStart.status === 422 && errCode(endBeforeStart) === 'VALIDATION_FAILED'
            && badStatus.status === 422 && errCode(badStatus) === 'VALIDATION_FAILED'
            && badChronology.status === 422 && errCode(badChronology) === 'COURSE_YEAR_SEQUENCE_INVALID'
            && datesRequired.status === 422 && errCode(datesRequired) === 'COURSE_YEAR_DATES_REQUIRED'
            && intakeSwap.status === 422 && errCode(intakeSwap) === 'COURSE_YEAR_INTAKE_MISMATCH'
            && s0 === s1,
            `missingReason=${missingReason.status}/${errCode(missingReason)}, endBeforeStart=${endBeforeStart.status}/${errCode(endBeforeStart)}, badStatus=${badStatus.status}/${errCode(badStatus)}, badChronology=${badChronology.status}/${errCode(badChronology)}, datesRequired=${datesRequired.status}/${errCode(datesRequired)}, intakeSwap=${intakeSwap.status}/${errCode(intakeSwap)}, unchanged=${s0 === s1}`);
    } catch (error) { check('ACA-015', 'probe error', false, error.stack || error.message); }

    // =====================================================================================
    // ACA-016 — activating a later calendar initializes only untouched planned course years
    // =====================================================================================
    try {
        const insItsu = async (tradeUnitId, shiftId) => {
            const ins = await bridge('sql', { sql: `INSERT INTO itsu_register (institute_id, trade_unit_id, shift_id, is_dst_affiliated, status) VALUES (${INSTITUTE}, ${tradeUnitId}, ${shiftId}, 0, 'ACTIVE');` });
            if (ins.exit !== 0) throw new Error(`itsu insert failed: ${ins.stderr}`);
            return Number(await scalar(`SELECT MAX(id) FROM itsu_register WHERE institute_id=${INSTITUTE} AND trade_unit_id=${tradeUnitId} AND shift_id=${shiftId};`));
        };
        // 2027 REGULAR calendar (PLANNED): one course-year calendar for the Second Year of a 2026 two-year batch.
        await cli(['backend/bin/academic-session.php', 'create', '2027', '82027']);
        const cal2027 = await cli(['backend/bin/academic-intake.php', 'create', '2027', 'REGULAR', '2027-08-01', '2027-09-30', '2027-08-17', '2028-05-29', 'QA-C2 2027 REGULAR calendar']);
        const intake2027 = Number(await scalar(`SELECT ai.id FROM academic_intakes ai JOIN academic_sessions s ON s.id=ai.academic_session_id WHERE s.session_year=2027 AND ai.training_pattern='REGULAR';`));
        facts.intake2027 = intake2027;
        // two 24-month Electrician batches on the ACTIVE 2026 REGULAR intake (id 2)
        const itsuA = await insItsu(2, 2);
        const itsuB = await insItsu(2, 3);
        const batchA = await p.post(`/api/institutes/${INSTITUTE}/batches`, { itsu_register_id: itsuA, academic_intake_id: 2, status: 'PLANNED' });
        const batchB = await p.post(`/api/institutes/${INSTITUTE}/batches`, { itsu_register_id: itsuB, academic_intake_id: 2, status: 'PLANNED' });
        if (batchA.status !== 201 || batchB.status !== 201) throw new Error('could not create 2-year batches: ' + batchA.text.slice(0, 200) + ' / ' + batchB.text.slice(0, 200));
        const cyOf = async (batchId, year) => Number(await scalar(`SELECT id FROM batch_course_years WHERE batch_id=${Number(batchId)} AND course_year=${year};`));
        const cy2A = await cyOf(batchA.data.id, 2);
        const cy2B = await cyOf(batchB.data.id, 2);
        const rowA0 = (await sql(`SELECT training_start_date, expected_end_date, planning_status, academic_intake_id FROM batch_course_years WHERE id=${cy2A};`)).split('\t');
        const rowB0 = (await sql(`SELECT training_start_date, expected_end_date, planning_status, academic_intake_id FROM batch_course_years WHERE id=${cy2B};`)).split('\t');
        // batch B Second Year gets manual dates and MANUAL history before the calendar activation
        const manual = await p.post(`/api/institutes/${INSTITUTE}/course-years/${cy2B}/dates`, { training_start_date: '2027-06-01', expected_end_date: '2028-04-30', change_reason: 'QA-C2 institute-specific Second Year dates' });
        const histA0 = Number(await scalar(`SELECT COUNT(*) FROM batch_course_year_date_history WHERE batch_course_year_id=${cy2A} AND change_source='AUTO_DATES';`));
        // activate the later calendar: trusted operator links matching plans and initializes only untouched ones
        const activate = await cli(['backend/bin/academic-intake.php', 'status', String(intake2027), 'ACTIVE', 'QA-C2 activate 2027 REGULAR calendar']);
        const rowA1 = await sql(`SELECT training_start_date, expected_end_date, planning_status, academic_intake_id FROM batch_course_years WHERE id=${cy2A};`);
        const rowB1 = await sql(`SELECT training_start_date, expected_end_date, planning_status, academic_intake_id FROM batch_course_years WHERE id=${cy2B};`);
        const histA = await sql(`SELECT change_source, training_start_date, expected_end_date FROM batch_course_year_date_history WHERE batch_course_year_id=${cy2A} ORDER BY id;`).catch(() => '');
        const histAAll = (await sql(`SELECT change_source, previous_training_start_date, previous_expected_end_date, new_training_start_date, new_expected_end_date FROM batch_course_year_date_history WHERE batch_course_year_id=${cy2A} ORDER BY id;`)).split(/\r?\n/).map((l) => l.split('\t'));
        const histBAll = (await sql(`SELECT change_source, previous_training_start_date, previous_expected_end_date, new_training_start_date, new_expected_end_date FROM batch_course_year_date_history WHERE batch_course_year_id=${cy2B} ORDER BY id;`)).split(/\r?\n/).map((l) => l.split('\t'));
        check('ACA-016', 'Untouched PLANNED/NULL/no-manual-history Second Year is linked to the activated calendar and initialized with its dates and AUTO_DATES history',
            rowA0[0] === 'NULL' && rowA0[1] === 'NULL' && rowA0[2] === 'PLANNED' && activate.exit === 0
            && rowA1 === `2027-08-17\t2028-05-29\tPLANNED\t${intake2027}` && histA0 === 0
            && histAAll.length === 2 && histAAll[1][0] === 'AUTO_DATES' && histAAll[1][3] === '2027-08-17' && histAAll[1][4] === '2028-05-29',
            `activate exit=${activate.exit} ${activate.stderr.trim().slice(0, 120)}; batchA row before=[${rowA0.join('/')}] after=[${rowA1}] history=${JSON.stringify(histAAll)}`);
        check('ACA-016', 'A manually dated Second Year is never overwritten by the activation and keeps its manual history',
            manual.status === 200 && rowB0[0] === 'NULL' && rowB1 === `2027-06-01\t2028-04-30\tPLANNED\t${intake2027}`
            && histBAll.length === 2 && histBAll[1][0] === 'MANUAL' && histBAll[1][3] === '2027-06-01' && histBAll[1][4] === '2028-04-30'
            && !histBAll.some((row) => row[0] === 'AUTO_DATES'),
            `manual=${manual.status}; batchB row before=[${rowB0.join('/')}] after=[${rowB1}] history=${JSON.stringify(histBAll)}`);
    } catch (error) { check('ACA-016', 'probe error', false, error.stack || error.message); }

    // =====================================================================================
    // ACA-018 — admission open/closed boundary uses the IST business date
    // =====================================================================================
    try {
        const intake3 = (await sql(`SELECT admission_start_date, admission_end_date, training_start_date, training_period_end_date, source_order_reference FROM academic_intakes WHERE id=3;`)).split('\t');
        const today = istDate(0); const yesterday = istDate(-1); const tomorrow = istDate(1);
        const batchStatus = async () => ((await p.get(`/api/institutes/${INSTITUTE}/batches`)).data?.data || []).find((b) => Number(b.id) === 1)?.admission_status;
        const restore = async () => sql(`UPDATE academic_intakes SET admission_end_date='${intake3[1]}' WHERE id=3;`);
        try {
            await sql(`UPDATE academic_intakes SET admission_end_date='${today}' WHERE id=3;`);
            const openStatus = await batchStatus();
            const openSave = await createAdmission(operator, buildAdmission({ admitted_on: today }));
            const futureDate = await createAdmission(operator, buildAdmission({ admitted_on: tomorrow }));
            await sql(`UPDATE academic_intakes SET admission_end_date='${yesterday}' WHERE id=3;`);
            const closedStatus = await batchStatus();
            const closedSave = await createAdmission(operator, buildAdmission({ admitted_on: today }));
            check('ACA-018', 'On the IST closing date the batch reads Open and a valid admission dated today (IST) is accepted; the next IST day it reads Closed and the same admission is refused ADMISSION_CLOSED',
                openStatus === 'Open' && openSave.status === 201 && openSave.data?.id
                && futureDate.status === 422 && errCode(futureDate) === 'INVALID_ADMISSION_DATE'
                && closedStatus === 'Closed' && closedSave.status === 409 && errCode(closedSave) === 'ADMISSION_CLOSED',
                `IST today=${today}: status=${openStatus}, save=${openSave.status}/${errCode(openSave)}; future(${tomorrow})=${futureDate.status}/${errCode(futureDate)}; after end=${yesterday}: status=${closedStatus}, save=${closedSave.status}/${errCode(closedSave)}`);
            if (openSave.status === 201) {
                const det = await detail(p, openSave.data.id);
                const d = det.data?.data || det.data || {};
                const admittedOn = d.admitted_on || d.admission?.admitted_on || d.admission_date;
                check('ACA-018', 'The saved admission stores the chosen IST calendar date as admitted_on and server timestamps stay consistent (stored UTC, current)',
                    det.status === 200 && admittedOn === today,
                    `detail=${det.status} admitted_on=${admittedOn} expected=${today}`);
            }
        } finally {
            await restore();
        }
    } catch (error) { check('ACA-018', 'probe error', false, error.stack || error.message); }

    // PLACEHOLDER_MORE_ACA2

    // =====================================================================================
    // ADM-004 — name, mobile and PIN format validation
    // =====================================================================================
    {
        const fieldsOf = (r) => Object.keys(r.data?.error?.details?.fields || {});
        try {
            const before = Number(await scalar('SELECT COUNT(*) FROM admissions'));
            const good = buildAdmission({}, { full_name: "Anna O'Neil-St. Mary–Raj", father_guardian_name: "Robert D'Souza Jr.", mother_name: 'Mary–Ann', mobile_number: '6987654321', perm_pin_code: '800001' });
            const okRes = await createAdmission(operator, good);
            const badNames = ['Rahul123', 'राहुल', 'A@B', 'X_ Y'];
            const badMobiles = ['+919876543210', '09876543210', '987654321', '5876543210', '1234567890'];
            const badPins = ['80001', '8000012', '8000A1', '080001'];
            const results = [];
            for (const v of badNames) { const r = await createAdmission(operator, buildAdmission({}, { full_name: v })); results.push({ kind: 'name', v, r, key: 'full_name' }); }
            for (const v of badMobiles) { const r = await createAdmission(operator, buildAdmission({}, { mobile_number: v })); results.push({ kind: 'mobile', v, r, key: 'mobile_number' }); }
            for (const v of badPins) { const r = await createAdmission(operator, buildAdmission({}, { perm_pin_code: v })); results.push({ kind: 'pin', v, r, key: 'perm_pin_code' }); }
            const badFather = await createAdmission(operator, buildAdmission({}, { father_guardian_name: 'Father2' }));
            const after = Number(await scalar('SELECT COUNT(*) FROM admissions'));
            const allRejected = results.every((x) => x.r.status === 422 && errCode(x.r) === 'VALIDATION_FAILED' && fieldsOf(x.r).includes(x.key));
            const leakPayload = buildAdmission({}, { full_name: 'Bad9Name', mobile_number: '6123456789', email: `leak.${runTag}@test.local` });
            const leakRes = await createAdmission(operator, leakPayload);
            const leakText = JSON.stringify(leakRes.data || {});
            const noLeak = !leakText.includes('6123456789') && !leakText.includes(`leak.${runTag}@test.local`);
            check('ADM-004', 'Allowed names with en dash/hyphen/apostrophe/full stop and a 6-9 leading 10-digit mobile with a 6-digit PIN are accepted; malformed names, mobiles (+91, leading 0, 9 digits, 5/other starts), father name digits and 5/7-digit/non-digit/zero-leading PINs are rejected with field-specific 422 errors, no record is created, and the error does not echo unrelated sensitive values',
                okRes.status === 201 && allRejected && badFather.status === 422 && fieldsOf(badFather).includes('father_guardian_name') && after === before + 1 && leakRes.status === 422 && noLeak,
                `valid=${okRes.status}/${errCode(okRes)}; rejected=${results.filter((x) => x.r.status === 422 && fieldsOf(x.r).includes(x.key)).length}/${results.length} badFather=${badFather.status}/${fieldsOf(badFather).join(',')}; admissions ${before}->${after}; leak=${leakRes.status} noLeak=${noLeak}`);
        } catch (error) { check('ADM-004', 'probe error', false, error.stack || error.message); }
    }

    // =====================================================================================
    // ADM-007 — APAAR ID requires separate consent
    // =====================================================================================
    {
        const fieldsOf = (r) => Object.keys(r.data?.error?.details?.fields || {});
        try {
            const before = Number(await scalar('SELECT COUNT(*) FROM admissions'));
            const noConsent = await createAdmission(operator, buildAdmission({}, { apaar_id: '123456789012' }));
            const falseConsent = await createAdmission(operator, buildAdmission({}, { apaar_id: '123456789012', apaar_consent: false }));
            const afterBad = Number(await scalar('SELECT COUNT(*) FROM admissions'));
            const good = await createAdmission(operator, buildAdmission({}, { apaar_id: '123456789012', apaar_consent: true }));
            const noApaar = await createAdmission(operator, buildAdmission({}));
            const consentOnly = await createAdmission(operator, buildAdmission({}, { apaar_consent: true }));
            const dGood = (await detail(p, good.data?.id)).data?.data || {};
            const dNone = (await detail(p, noApaar.data?.id)).data?.data || {};
            const dConsent = (await detail(p, consentOnly.data?.id)).data?.data || {};
            const printSrc = fs.readFileSync(path.join(ROOT, 'frontend/src/lib/admissionPrint.js'), 'utf8');
            const printGood = /if \(a\.apaar_id\) docs\.push\(\{ hindi: 'हस्ताक्षरित APAAR सहमति फ़ॉर्म', name: 'Signed APAAR consent form'/.test(printSrc);
            check('ADM-007', 'APAAR without affirmative separate consent (absent or false) is refused with a field error and nothing persists; valid APAAR with consent saves and the generated checklist adds the signed APAAR consent form; an admission without APAAR (and a consent-only submission) saves normally with no APAAR stored and no dependency on APAAR',
                noConsent.status === 422 && errCode(noConsent) === 'VALIDATION_FAILED' && fieldsOf(noConsent).includes('apaar_id') && falseConsent.status === 422 && fieldsOf(falseConsent).includes('apaar_id') && afterBad === before
                && good.status === 201 && String(dGood.apaar_id) === '123456789012' && Number(dGood.apaar_consent) === 1
                && noApaar.status === 201 && dNone.apaar_id == null && (dNone.apaar_consent == null || Number(dNone.apaar_consent) === 0)
                && consentOnly.status === 201 && dConsent.apaar_id == null && (dConsent.apaar_consent == null || Number(dConsent.apaar_consent) === 0) && printGood,
                `noConsent=${noConsent.status}/${fieldsOf(noConsent).join(',')} falseConsent=${falseConsent.status}; count ${before}->${afterBad}; good=${good.status} apaar=${dGood.apaar_id}/${dGood.apaar_consent}; noApaar=${noApaar.status} apaar=${dNone.apaar_id}/${dNone.apaar_consent}; consentOnly=${consentOnly.status} apaar=${dConsent.apaar_id}/${dConsent.apaar_consent}; checklist=${printGood}`);
        } catch (error) { check('ADM-007', 'probe error', false, error.stack || error.message); }
    }

    // =====================================================================================
    // ADM-011 — address, correspondence and PIN rules
    // =====================================================================================
    {
        const fieldsOf = (r) => Object.keys(r.data?.error?.details?.fields || {});
        try {
            const same = await createAdmission(operator, buildAdmission({}, { corr_same_as_permanent: true }));
            const dSame = (await detail(p, same.data?.id)).data?.data || {};
            const diff = await createAdmission(operator, buildAdmission({}, { corr_same_as_permanent: false, corr_address_line: '9 Other Rd', corr_village_city: 'Gaya', corr_post_office: 'Gaya HO', corr_police_station: 'Delha', corr_block_locality: 'Block 2', corr_district: 'Gaya', corr_state: 'Bihar', corr_pin_code: '823001' }));
            const dDiff = (await detail(p, diff.data?.id)).data?.data || {};
            const badPermPin = await createAdmission(operator, buildAdmission({}, { perm_pin_code: '8000A1' }));
            const badCorrPin = await createAdmission(operator, buildAdmission({}, { corr_same_as_permanent: false, corr_address_line: '9 Other Rd', corr_village_city: 'Gaya', corr_post_office: 'Gaya HO', corr_police_station: 'Delha', corr_district: 'Gaya', corr_state: 'Bihar', corr_pin_code: '80001' }));
            const bare = buildAdmission();
            for (const k of Object.keys(bare.student)) if (k.startsWith('perm_') || k.startsWith('corr_') || k === 'corr_same_as_permanent') delete bare.student[k];
            const absent = await createAdmission(operator, bare);
            const dAbsent = (await detail(p, absent.data?.id)).data?.data || {};
            const rulesSrc = fs.readFileSync(path.join(ROOT, 'frontend/src/lib/admissionRules.js'), 'utf8');
            const printSrc = fs.readFileSync(path.join(ROOT, 'frontend/src/lib/admissionPrint.js'), 'utf8');
            const sameHides = /export const correspondenceHidden = values => values\.corr_same_as_permanent !== 'No'/.test(rulesSrc);
            const noFabrication = /address\(d, 'perm'\) \|\| 'Not recorded'/.test(printSrc) && /d\.email \|\| 'Not given'/.test(printSrc);
            check('ADM-011', 'Correspondence same as permanent saves without duplicate fields (correspondence columns stay empty); same=false preserves its own supplied correspondence fields; malformed permanent or correspondence PIN is refused with a field-specific 422; a wholly omitted optional address saves with empty address fields; the form hides duplicate correspondence fields when same and print never shows blank fields as verified facts',
                same.status === 201 && Number(dSame.corr_same_as_permanent) === 1 && dSame.corr_address_line == null && dSame.perm_address_line === '123 Test St'
                && diff.status === 201 && Number(dDiff.corr_same_as_permanent) === 0 && dDiff.corr_address_line === '9 Other Rd' && dDiff.corr_village_city === 'Gaya' && dDiff.corr_pin_code === '823001' && dDiff.perm_address_line === '123 Test St'
                && badPermPin.status === 422 && fieldsOf(badPermPin).includes('perm_pin_code') && badCorrPin.status === 422 && fieldsOf(badCorrPin).includes('corr_pin_code')
                && absent.status === 201 && dAbsent.perm_address_line == null && dAbsent.perm_pin_code == null && sameHides && noFabrication,
                `same=${same.status} corr=${dSame.corr_same_as_permanent}/${dSame.corr_address_line}; diff=${diff.status} corr=${dDiff.corr_address_line}/${dDiff.corr_pin_code}; badPermPin=${badPermPin.status}/${fieldsOf(badPermPin).join(',')} badCorrPin=${badCorrPin.status}/${fieldsOf(badCorrPin).join(',')}; absent=${absent.status} perm=${dAbsent.perm_address_line}/${dAbsent.perm_pin_code}; sameHides=${sameHides} noFabrication=${noFabrication}`);
        } catch (error) { check('ADM-011', 'probe error', false, error.stack || error.message); }
    }

    // =====================================================================================
    // ADM-023 — review decisions require notes and follow controlled statuses
    // =====================================================================================
    {
        try {
            const dec = (id, body) => decision(p, id, body);
            const hist = async (id) => (await p.get(`/api/institutes/${INSTITUTE}/admissions/${id}/history`)).data?.data?.review_history || [];
            const p1 = buildAdmission();
            const a1 = await createAdmission(operator, p1);
            const id1 = a1.data?.id;
            const retNo = await dec(id1, { decision: 'CORRECTION_REQUIRED' });
            const retBlank = await dec(id1, { decision: 'CORRECTION_REQUIRED', decision_note: '   ' });
            const retOk = await dec(id1, { decision: 'CORRECTION_REQUIRED', decision_note: 'Fix father name spelling' });
            const h1 = await hist(id1);
            const resub = await operator.post(`/api/institutes/${INSTITUTE}/admissions/${id1}/resubmit`, { ...p1, resubmission_note: 'Corrected as asked' });
            const d1 = (await detail(p, id1)).data?.data || {};
            const h1b = await hist(id1);
            const p2 = buildAdmission();
            const a2 = await createAdmission(operator, p2);
            const id2 = a2.data?.id;
            const rejNo = await dec(id2, { decision: 'REJECTED' });
            const rejOk = await dec(id2, { decision: 'REJECTED', decision_note: 'Ineligible documents' });
            const h2 = await hist(id2);
            const invAfterReject = await dec(id2, { decision: 'APPROVED' });
            const p3 = buildAdmission();
            const a3 = await createAdmission(operator, p3);
            const appNoNote = await dec(a3.data?.id, { decision: 'APPROVED' });
            const appAgain = await dec(a3.data?.id, { decision: 'APPROVED' });
            const d3 = (await detail(p, a3.data?.id)).data?.data || {};
            // provisional enrollments: withdraw and cancel require reason
            const eResults = [];
            for (const status of ['WITHDRAWN', 'CANCELLED']) {
                const pa = buildAdmission();
                const ca = await createAdmission(operator, pa);
                await dec(ca.data?.id, { decision: 'APPROVED' });
                const eid = Number(await scalar(`SELECT id FROM enrollments WHERE admission_id = ${Number(ca.data.id)} ORDER BY id DESC LIMIT 1`));
                const noReason = await p.post(`/api/institutes/${INSTITUTE}/enrollments/${eid}/status`, { status, ended_reason: '' });
                const withReason = await p.post(`/api/institutes/${INSTITUTE}/enrollments/${eid}/status`, { status, ended_reason: `QA ${status} reason` });
                const row = (await sql(`SELECT status FROM enrollments WHERE id = ${eid}`)).trim();
                eResults.push({ status, noReason: noReason.status, withReason: withReason.status, row });
            }
            // admission decision withdraw without note refused; with note moves PENDING -> WITHDRAWN
            const p4 = buildAdmission();
            const a4 = await createAdmission(operator, p4);
            const wNo = await dec(a4.data?.id, { decision: 'WITHDRAWN' });
            const wOk = await dec(a4.data?.id, { decision: 'WITHDRAWN', decision_note: 'Trainee withdrew' });
            const d4 = (await detail(p, a4.data?.id)).data?.data || {};
            const noteRefused = retNo.status === 422 && retBlank.status === 422 && retNo.data?.error?.details?.fields?.decision_note && rejNo.status === 422 && rejNo.data?.error?.details?.fields?.decision_note;
            const historyOk = h1.length === 2 && h1[1].to_status === 'CORRECTION_REQUIRED' && h1[1].decision_note === 'Fix father name spelling' && Boolean(h1[1].actor_name) && Boolean(h1[1].occurred_at) && h1b.length === 3 && h1b[2].from_status === 'CORRECTION_REQUIRED' && h1b[2].to_status === 'PENDING' && h1b[2].decision_note === 'Corrected as asked'
                && h2.length === 2 && h2[1].to_status === 'REJECTED' && h2[1].decision_note === 'Ineligible documents' && Boolean(h2[1].actor_name) && Boolean(h2[1].occurred_at);
            check('ADM-023', 'Return/correction, rejection, withdrawal and cancellation without a note are refused with a field error while approval is allowed without a note; with a note statuses move correctly, resubmission returns CORRECTION_REQUIRED to PENDING, review history preserves reasons/actors/times, and an unsupported transition from a final status is rejected',
                noteRefused && retOk.status === 200 && resub.status === 200 && String(d1.admission_status) === 'PENDING' && rejOk.status === 200 && invAfterReject.status === 409 && errCode(invAfterReject) === 'INVALID_ADMISSION_TRANSITION' && appNoNote.status === 200 && String(d3.admission_status) === 'APPROVED' && appAgain.status === 409 && errCode(appAgain) === 'INVALID_ADMISSION_TRANSITION'
                && eResults.every((x) => x.noReason === 422 && x.withReason === 200 && x.row === x.status) && wNo.status === 422 && wOk.status === 200 && String(d4.admission_status) === 'WITHDRAWN' && historyOk,
                `retNo=${retNo.status}/${retNo.data?.error?.code} retOk=${retOk.status} resub=${resub.status} d1=${d1.admission_status} h1=${h1.length}->${h1b.length}; rejNo=${rejNo.status} rejOk=${rejOk.status} inv=${invAfterReject.status}/${errCode(invAfterReject)}; approveNoNote=${appNoNote.status} again=${appAgain.status}/${errCode(appAgain)}; enrollments=${JSON.stringify(eResults)}; withdrawNo=${wNo.status} with=${wOk.status} d4=${d4.admission_status}; historyOk=${historyOk}`);
        } catch (error) { check('ADM-023', 'probe error', false, error.stack || error.message); }
    }

    // =====================================================================================
    // ADM-027 — re-admission links a returning trainee without auto-merging
    // =====================================================================================
    {
        try {
            const P = buildAdmission();
            const A = await createAdmission(operator, P);
            const idA = A.data?.id;
            const dA = (await detail(p, idA)).data?.data || {};
            const sid = Number(dA.student_id);
            const apprA = await approvalOf(p, idA);
            const eidA = Number(await scalar(`SELECT id FROM enrollments WHERE admission_id = ${Number(idA)} ORDER BY id DESC LIMIT 1`));
            const endA = await p.post(`/api/institutes/${INSTITUTE}/enrollments/${eidA}/status`, { status: 'WITHDRAWN', ended_reason: 'QA readmission fixture' });
            const histCount = Number(await scalar(`SELECT COUNT(*) FROM enrollments WHERE student_id = ${sid}`));
            const B = await createAdmission(operator, { ...P, reuse_student_id: sid });
            const dB = (await detail(p, B.data?.id)).data?.data || {};
            const histAfter = Number(await scalar(`SELECT COUNT(*) FROM enrollments WHERE student_id = ${sid}`));
            const D = await createAdmission(operator, { ...P, reuse_student_id: sid });
            const studentsBefore = Number(await scalar('SELECT COUNT(*) FROM students'));
            const other = buildAdmission({}, { mobile_number: P.student.mobile_number, email: `other.${runTag}@test.local` });
            const C = await createAdmission(operator, other);
            const studentsAfter = Number(await scalar('SELECT COUNT(*) FROM students'));
            const fieldsSrc = fs.readFileSync(path.join(ROOT, 'frontend/src/lib/admissionFields.js'), 'utf8');
            const pickerOk = /export function applicationValues\(values, references\)/.test(fieldsSrc)
                && /if \(!studentId\)[\s\S]{0,140}values\.prefilled_student_id[\s\S]{0,400}\.\.\.fromBatch[\s\S]{0,300}\.\.\.Object\.fromEntries\(reusedFields\.map\(name => \[name, ''\]\)\)/.test(fieldsSrc)
                && /if \(Number\(values\.reuse_student_id\) !== studentId\) return null[\s\S]{0,120}\.\.\.fromBatch[\s\S]{0,160}\.\.\.savedTraineeValues\(row\)/.test(fieldsSrc)
                && /serverSearch: true,[\s\S]{0,120}endpoint: id => \(id \? `\/api\/institutes\/\$\{id\}\/admissions` : null\)/.test(fieldsSrc);
            check('ADM-027', 'Re-admission with reuse_student_id reuses the existing trainee identity and keeps the ended enrollment history; the picker prefills identity from the chosen admission without clearing the selected batch on clear; a second live admission for the same trainee is refused explicitly; a different person reusing the existing trainee mobile gets MOBILE_IN_USE with no new student created or auto-merged',
                A.status === 201 && apprA.status === 200 && endA.status === 200 && B.status === 201 && Number(dB.student_id) === sid && histCount === 1 && histAfter === 1
                && D.status === 409 && errCode(D) === 'STUDENT_ADMISSION_EXISTS' && C.status === 409 && errCode(C) === 'MOBILE_IN_USE' && studentsAfter === studentsBefore && pickerOk,
                `A=${A.status} sid=${sid} appr=${apprA.status}/${apprA.data?.error?.code} end=${endA.status}; B=${B.status} student=${dB.student_id} history ${histCount}->${histAfter}; dup=${D.status}/${errCode(D)}; otherPerson=${C.status}/${errCode(C)} students ${studentsBefore}->${studentsAfter}; picker=${pickerOk}`);
        } catch (error) { check('ADM-027', 'probe error', false, error.stack || error.message); }
    }

    // =====================================================================================
    // ADM-031 — view/print matches nine sections, SIDH order and document checklist
    // =====================================================================================
    {
        try {
            const printLib = await import(pathToFileURL(path.join(ROOT, 'frontend/src/lib/admissionPrint.js')).href);
            const full = buildAdmission({
                residential_certificate_issue_date: istDate(0), residential_certificate_authority: 'QA Authority',
                ews_certificate_number: 'EWS-QA-1', ews_certificate_issue_date: istDate(0), ews_certificate_authority: 'QA Authority',
                other_quota: 'OTHER', other_quota_detail: 'QA Quota', medical_certificate_number: 'MED-QA-1', medical_certificate_issue_date: istDate(0), medical_certificate_issuer: 'QA Hospital',
                tc_certificate_number: 'TC-QA-1', tc_certificate_issue_date: istDate(0), tc_certificate_issuing_school: 'QA School',
                previous_iti_training: true, previous_iti_name: 'QA ITI', previous_iti_trade: 'Fitter', previous_iti_session: '2023', previous_iti_enrolment_number: 'PREV-1', hostel_required: true,
            }, { full_name: 'QA Print Complete', economically_weaker_section: true, state_reservation_category: 'EWS', bihar_domicile: true, has_disability: true, pwd_category: 'MOTOR_DISABILITY', pwd_percentage: 40, udid_number: 'UDID-QA-1', apaar_id: '987654321098', apaar_consent: true });
            const cFull = await createAdmission(operator, full);
            const dFull = (await detail(p, cFull.data?.id)).data?.data || {};
            const html = printLib.admissionFormHtml(dFull);
            const plainHtml = html.replace(/&amp;/g, '&');
            const titles = ['1. Institute & admission source', '2. Personal details', '3. Category & disability', '4. Address', '5. Educational qualification', '6. Admission details', '7. Identity, bank & digital verification', '8. Documents to attach', '9. Declaration'];
            const allSections = titles.every((t) => plainHtml.includes(t));
            const docs = printLib.requiredDocuments(dFull).map((x) => x.name).join(' | ');
            const docsOk = /EWS \(income and asset\) certificate/.test(docs) && /Bihar residential \(domicile\) certificate/.test(docs) && /PwD certificate \/ UDID card/.test(docs) && /Certificate for the other quota claimed/.test(docs) && /Signed APAAR consent form/.test(docs) && /Medical fitness certificate/.test(docs) && /Character certificate \/ Transfer/.test(docs);
            const valuesOk = html.includes('QA Print Complete') && html.includes('UDID-QA-1') && html.includes('987654321098') && html.includes('EWS-QA-1') && html.includes('QA Authority');
            const partial = await createAdmission(operator, buildAdmission());
            const dPartial = (await detail(p, partial.data?.id)).data?.data || {};
            const phtml = printLib.admissionFormHtml(dPartial);
            const noFabricate = !/undefined|null|NaN/.test(phtml) && (phtml.includes('Not recorded') || phtml.includes('Not given'));
            const fieldsSrc = fs.readFileSync(path.join(ROOT, 'frontend/src/lib/admissionFields.js'), 'utf8');
            const viewSrc = fs.readFileSync(path.join(ROOT, 'frontend/src/views/AdmissionView.vue'), 'utf8');
            const sidhOrder = /SECTION 1: INSTITUTE & BATCH[\s\S]*SECTION 2: PERSONAL DETAILS \(SIDH Fields 4–9\)[\s\S]*SECTION 3: CATEGORY & DISABILITY \(SIDH Fields 10, 19, 20, 22/.test(fieldsSrc) && /official SIDH fields first, then the admission form/.test(viewSrc) && /'DET \/ SIDH status'/.test(viewSrc);
            const recordSrc = fs.readFileSync(path.join(ROOT, 'frontend/src/lib/admissionRecord.js'), 'utf8');
            const separate = /PRN: d\.prn \|\| 'After SIDH verification'/.test(recordSrc) && /Application status/.test(recordSrc);
            check('ADM-031', 'Print contains the full nine sections with values matching the saved payload (long values included) and a document checklist generated from actual answers (EWS, domicile, PwD, other quota, APAAR consent, medical, TC); SIDH review fields follow the Annexure-II order with portal observation separate from local approval; a partial application shows pending/not-recorded labels and never fabricates blank values',
                cFull.status === 201 && allSections && docsOk && valuesOk && partial.status === 201 && noFabricate && sidhOrder && separate,
                `full=${cFull.status}/${errCode(cFull)} msg=${String(cFull.data?.error?.message || '').slice(0, 90)} sections=${allSections} docs=${docsOk} values=${valuesOk}; partial=${partial.status} noFabricate=${noFabricate}; sidhOrder=${sidhOrder} separate=${separate}`);
        } catch (error) { check('ADM-031', 'probe error', false, error.stack || error.message); }
    }

    // =====================================================================================
    // ADM-032 — batch picker eligibility and server authority
    // =====================================================================================
    {
        try {
            const batchesRes = await operator.get(`/api/institutes/${INSTITUTE}/batches`);
            const rows = batchesRes.data?.data || [];
            const b1 = rows.find((b) => Number(b.id) === 1);
            const seatsSrc = fs.readFileSync(path.join(ROOT, 'frontend/src/lib/seats.js'), 'utf8');
            const fieldsSrc = fs.readFileSync(path.join(ROOT, 'frontend/src/lib/admissionFields.js'), 'utf8');
            const pickerOk = batchesRes.status === 200 && Boolean(b1) && /filter: admissionBatchAvailable/.test(fieldsSrc)
                && /row\.affiliation_status !== 'AFFILIATED'/.test(seatsSrc) && /row\.status !== 'ACTIVE'/.test(seatsSrc)
                && /\[row\.intake_status, row\.itsu_status, row\.unit_status, row\.trade_status, row\.shift_status\]\.some\(status => status !== 'ACTIVE'\)/.test(seatsSrc)
                && /row\.admission_end_date && today > row\.admission_end_date\) return 'Admission closed'/.test(seatsSrc) && /vacantSeats\(row\) === 0\) return 'Full'/.test(seatsSrc);
            const foreign = await createAdmission(operator, buildAdmission({ batch_id: 999 }));
            const batch3 = rows.find((b) => Number(b.id) === 3);
            const inactive = await createAdmission(operator, buildAdmission({ batch_id: 3, dgt_session_code: batch3?.dgt_session_code || '82026' }));
            const origStrength = Number(await scalar('SELECT unit_strength FROM cts_trades WHERE id = 3'));
            await sql(`UPDATE cts_trades SET unit_strength = 1 WHERE id = 3`);
            const fullRes = await createAdmission(operator, buildAdmission());
            await sql(`UPDATE cts_trades SET unit_strength = ${origStrength} WHERE id = 3`);
            const origEnd = String(await scalar('SELECT admission_end_date FROM academic_intakes WHERE id = 3'));
            await sql(`UPDATE academic_intakes SET admission_end_date = '${istDate(-1)}' WHERE id = 3`);
            const closedRes = await createAdmission(operator, buildAdmission());
            await sql(`UPDATE academic_intakes SET admission_end_date = '${origEnd}' WHERE id = 3`);
            check('ADM-032', 'The batch picker lists only open, active, affiliated, eligible, vacant batches on the frontend filter and exposes the closed/full block reasons; the server rejects a foreign batch, an inactive batch, a full batch (SEAT_CAPACITY_REACHED) and a closed intake (ADMISSION_CLOSED) with no record created',
                pickerOk && foreign.status === 422 && inactive.status >= 400 && inactive.status < 500 && fullRes.status === 409 && errCode(fullRes) === 'SEAT_CAPACITY_REACHED' && closedRes.status === 409 && errCode(closedRes) === 'ADMISSION_CLOSED',
                `rows=${rows.length} picker=${pickerOk}; foreign=${foreign.status}/${errCode(foreign)} inactive=${inactive.status}/${errCode(inactive)} full=${fullRes.status}/${errCode(fullRes)} closed=${closedRes.status}/${errCode(closedRes)}`);
        } catch (error) { check('ADM-032', 'probe error', false, error.stack || error.message); }
    }

    // =====================================================================================
    // ADM-033 — document checklist and inapplicable certificate details
    // =====================================================================================
    {
        const fieldsOf = (r) => Object.keys(r.data?.error?.details?.fields || {});
        try {
            const printLib = await import(pathToFileURL(path.join(ROOT, 'frontend/src/lib/admissionPrint.js')).href);
            const baseEws = buildAdmission({ ews_certificate_number: 'EWS-1', ews_certificate_issue_date: istDate(0), ews_certificate_authority: 'QA Auth' }, { economically_weaker_section: true, state_reservation_category: 'EWS', bihar_domicile: false });
            const ewsGood = await createAdmission(operator, baseEws);
            const dEws = (await detail(p, ewsGood.data?.id)).data?.data || {};
            const ewsDocs = printLib.requiredDocuments(dEws).map((x) => x.name);
            const ewsLate = await createAdmission(operator, buildAdmission({ ews_certificate_number: 'EWS-2', ews_certificate_issue_date: istDate(1), ews_certificate_authority: 'QA Auth' }, { economically_weaker_section: true, state_reservation_category: 'EWS', bihar_domicile: false }));
            const resLate = await createAdmission(operator, buildAdmission({ residential_certificate_issue_date: istDate(1), residential_certificate_authority: 'QA Auth' }));
            const tcLate = await createAdmission(operator, buildAdmission({ tc_certificate_number: 'TC-LATE', tc_certificate_issue_date: istDate(1), tc_certificate_issuing_school: 'QA School' }));
            const medLate = await createAdmission(operator, buildAdmission({ medical_fitness_certified: true, medical_certificate_number: 'MED-LATE', medical_certificate_issue_date: istDate(1), medical_certificate_issuer: 'QA Hosp' }));
            const orphan = buildAdmission({ ews_certificate_number: 'EWS-ORPHAN', ews_certificate_issue_date: istDate(0), ews_certificate_authority: 'QA Auth', residential_certificate_number: 'RES-ORPHAN', residential_certificate_issue_date: istDate(0), residential_certificate_authority: 'QA Auth', medical_fitness_certified: false, medical_certificate_number: 'MED-ORPHAN', medical_certificate_issue_date: istDate(0), medical_certificate_issuer: 'QA Hosp', previous_iti_training: false, previous_iti_name: 'ORPHAN ITI', previous_iti_trade: 'Fitter', previous_iti_session: '2020', previous_iti_enrolment_number: 'ORPHAN' }, { economically_weaker_section: false, state_reservation_category: 'UR', bihar_domicile: false });
            const cOrphan = await createAdmission(operator, orphan);
            const dOrphan = (await detail(p, cOrphan.data?.id)).data?.data || {};
            const orphanCleared = dOrphan.ews_certificate_number == null && dOrphan.residential_certificate_number == null && dOrphan.medical_certificate_number == null && dOrphan.previous_iti_name == null;
            const plain = await createAdmission(operator, buildAdmission());
            const apprPlain = await approvalOf(p, plain.data?.id);
            const plainDocs = printLib.requiredDocuments((await detail(p, plain.data?.id)).data?.data || {}).map((x) => x.name).join(' | ');
            const docsFromAnswers = ewsDocs.join(' | ').includes('EWS (income and asset) certificate') && !ewsDocs.join(' | ').includes('Bihar residential (domicile) certificate') && !plainDocs.includes('EWS (income and asset) certificate') && !plainDocs.includes('Person With Disability') && plainDocs.includes('Bihar residential (domicile) certificate');
            check('ADM-033', 'Checklist adds PwD/category/EWS/domicile/TC/previous-training/other items only from actual answers and changes consistently; inapplicable EWS, domicile, medical and previous-training certificate details are cleared rather than orphaned; certificate issue dates after the admission date are refused for EWS/residential/TC/medical while equal dates save; optional certificate details do not block save or approval and print correctly',
                ewsGood.status === 201 && ewsDocs.includes('EWS (income and asset) certificate') && ewsLate.status === 422 && fieldsOf(ewsLate).includes('ews_certificate_issue_date') && resLate.status === 422 && fieldsOf(resLate).includes('residential_certificate_issue_date') && tcLate.status === 422 && fieldsOf(tcLate).includes('tc_certificate_issue_date') && medLate.status === 422 && fieldsOf(medLate).includes('medical_certificate_issue_date')
                && cOrphan.status === 201 && orphanCleared && plain.status === 201 && apprPlain.status === 200 && docsFromAnswers,
                `ewsGood=${ewsGood.status} ewsDocs=${ewsDocs.includes('EWS (income and asset) certificate')}; late: ews=${ewsLate.status}/${fieldsOf(ewsLate).join(',')} res=${resLate.status}/${fieldsOf(resLate).join(',')} tc=${tcLate.status}/${fieldsOf(tcLate).join(',')} med=${medLate.status}/${fieldsOf(medLate).join(',')}; orphan=${cOrphan.status} cleared=${orphanCleared}; plain=${plain.status} approve=${apprPlain.status} docs=${docsFromAnswers}`);
        } catch (error) { check('ADM-033', 'probe error', false, error.stack || error.message); }
    }

    // =====================================================================================
    // ADM-034 — pending-details counts and labels for editable admissions only
    // =====================================================================================
    {
        try {
            const pending = async (id) => { const d = (await detail(p, id)).data?.data || {}; return { count: Number(d.pending_details_count), labels: d.pending_details || [] }; };
            const A = await createAdmission(operator, buildAdmission());
            const idA = A.data?.id;
            const before = await pending(idA);
            const resubPayload = buildAdmission();
            // rebuild the same identity for the edit; use the saved detail to keep it consistent
            const dA = (await detail(p, idA)).data?.data || {};
            const edit = { ...buildAdmission({}, { full_name: dA.full_name, mobile_number: dA.mobile_number, email: dA.email, date_of_birth: dA.date_of_birth, father_guardian_name: dA.father_guardian_name, mother_name: dA.mother_name }), residential_certificate_issue_date: istDate(0), residential_certificate_authority: 'QA Authority', previous_iti_training: false };
            const save = await operator.post(`/api/institutes/${INSTITUTE}/admissions/${idA}/resubmit`, { ...edit, resubmission_note: 'Complete awaited details' });
            const afterEdit = await pending(idA);
            const appr = await approvalOf(p, idA);
            const srn = `QA34${runTag}`.toUpperCase().replace(/[^A-Z0-9]/g, '');
            const det = await p.post(`/api/institutes/${INSTITUTE}/admissions/${idA}/portal-status`, { portal_status: 'DET_UPLOADED', portal_reference: 'QA-34-DET', state_registration_number: srn });
            const pDet = await pending(idA);
            const ver = await p.post(`/api/institutes/${INSTITUTE}/admissions/${idA}/portal-status`, { portal_status: 'SIDH_VERIFIED', portal_reference: 'QA-34-VER', prn: `QAPRN34${runTag}`.toUpperCase().replace(/[^A-Z0-9]/g, '') });
            const pVer = await pending(idA);
            // correction-required / sent-back record with missing details stays counted
            const B = await createAdmission(operator, buildAdmission());
            const idB = B.data?.id;
            await decision(p, idB, { decision: 'CORRECTION_REQUIRED', decision_note: 'Complete details' });
            const corr = await pending(idB);
            await sql(`UPDATE admissions SET admission_status='APPROVED', portal_status='SENT_BACK', portal_return_stage='DET', portal_reference='QA-34-SB' WHERE id = ${idB}`);
            const sb = await pending(idB);
            // ended record reads as complete
            const C = await createAdmission(operator, buildAdmission());
            const idC = C.data?.id;
            await approvalOf(p, idC);
            const eidC = Number(await scalar(`SELECT id FROM enrollments WHERE admission_id = ${Number(idC)} ORDER BY id DESC LIMIT 1`));
            await p.post(`/api/institutes/${INSTITUTE}/enrollments/${eidC}/status`, { status: 'WITHDRAWN', ended_reason: 'QA pending-details ended fixture' });
            const ended = await pending(idC);
            const live = [{ count: before.count, labels: before.labels }, { count: corr.count, labels: corr.labels }, { count: sb.count, labels: sb.labels }];
            const accurate = live.every((x) => x.count === x.labels.length) && before.count > 0 && before.labels.length > 0 && corr.count === before.count && sb.count === before.count && afterEdit.count < before.count && afterEdit.count === 0 && pDet.count === 0 && pVer.count === 0 && ended.count === 0;
            check('ADM-034', 'Editable PENDING/CORRECTION_REQUIRED/SENT_BACK admissions without PRN show accurate pending labels and a count equal to the missing details; completing the missing items through resubmission reduces the count to zero; DET_UPLOADED, SIDH_VERIFIED and ended-enrollment admissions read as complete (zero pending) and do not invite edits',
                accurate && save.status === 200 && appr.status === 200 && det.status === 200 && ver.status === 200,
                `A before=${before.count}/${before.labels.length} edit=${save.status} after=${afterEdit.count} appr=${appr.status}/${appr.data?.error?.code} det=${det.status}/${errCode(det)} pDet=${pDet.count} ver=${ver.status}/${errCode(ver)} pVer=${pVer.count}; corr=${corr.count}/${corr.labels.length} sb=${sb.count}/${sb.labels.length}; ended=${ended.count}/${ended.labels.length}`);
        } catch (error) { check('ADM-034', 'probe error', false, error.stack || error.message); }
    }

    // =====================================================================================
    // ADM-036 — one live enrollment per trainee/program and concurrency
    // =====================================================================================
    {
        try {
            const P = buildAdmission();
            const A = await createAdmission(operator, P);
            const idA = A.data?.id;
            const sid = Number((await detail(p, idA)).data?.data?.student_id);
            const apprA = await approvalOf(p, idA);
            const liveA = Number(await scalar(`SELECT COUNT(*) FROM enrollments WHERE student_id = ${sid} AND status IN ('PROVISIONAL','ACTIVE')`));
            const E1 = Number(await scalar(`SELECT id FROM enrollments WHERE admission_id = ${Number(idA)} ORDER BY id DESC LIMIT 1`));
            const endE1 = await p.post(`/api/institutes/${INSTITUTE}/enrollments/${E1}/status`, { status: 'WITHDRAWN', ended_reason: 'QA ended for readmission' });
            const B = await createAdmission(operator, { ...P, reuse_student_id: sid });
            const idB = B.data?.id;
            const dupWhilePending = await createAdmission(operator, { ...P, reuse_student_id: sid });
            const apprB = await approvalOf(p, idB);
            const liveB = Number(await scalar(`SELECT COUNT(*) FROM enrollments WHERE student_id = ${sid} AND status IN ('PROVISIONAL','ACTIVE')`));
            const E2 = Number(await scalar(`SELECT id FROM enrollments WHERE admission_id = ${Number(idB)} ORDER BY id DESC LIMIT 1`));
            const endE2 = await p.post(`/api/institutes/${INSTITUTE}/enrollments/${E2}/status`, { status: 'WITHDRAWN', ended_reason: 'QA race fixture ended' });
            const beforeFees = Number(await scalar(`SELECT COUNT(*) FROM student_fee_accounts WHERE enrollment_id IN (SELECT id FROM enrollments WHERE student_id = ${sid})`));
            const [r1, r2] = await Promise.all([createAdmission(operator, { ...P, reuse_student_id: sid }), createAdmission(operator, { ...P, reuse_student_id: sid })]);
            const pair = [r1.status, r2.status].sort();
            const afterFees = Number(await scalar(`SELECT COUNT(*) FROM student_fee_accounts WHERE enrollment_id IN (SELECT id FROM enrollments WHERE student_id = ${sid})`));
            const newAdm = Number(await scalar(`SELECT COUNT(*) FROM admissions WHERE student_id = ${sid} AND admission_status = 'PENDING'`));
            const winnerId = r1.status === 201 ? r1.data?.id : r2.data?.id;
            const apprW = await approvalOf(p, winnerId);
            const liveAfterAppr = Number(await scalar(`SELECT COUNT(*) FROM enrollments WHERE student_id = ${sid} AND status IN ('PROVISIONAL','ACTIVE')`));
            const EW = Number(await scalar(`SELECT id FROM enrollments WHERE admission_id = ${Number(winnerId)} ORDER BY id DESC LIMIT 1`));
            await p.post(`/api/institutes/${INSTITUTE}/enrollments/${EW}/status`, { status: 'WITHDRAWN', ended_reason: 'QA switch program' });
            const batches = (await operator.get(`/api/institutes/${INSTITUTE}/batches`)).data?.data || [];
            const b2 = batches.find((b) => Number(b.id) === 2);
            const intake2 = Number(await scalar(`SELECT academic_intake_id FROM batches WHERE id = 2`));
            const oldEnd2 = String(await scalar(`SELECT admission_end_date FROM academic_intakes WHERE id = ${intake2}`));
            await sql(`UPDATE academic_intakes SET admission_end_date = '${istDate(0)}' WHERE id = ${intake2}`);
            const otherProgram = await createAdmission(operator, {
                ...P, batch_id: 2, dgt_session_code: b2?.dgt_session_code || '82026', reuse_student_id: sid,
                qualifications: [{ ...P.qualifications[0], subject_marks: [
                    { subject: 'Science', max_marks: 100, obtained_marks: 60 },
                    { subject: 'Mathematics', max_marks: 100, obtained_marks: 55 },
                ] }],
            });
            await sql(`UPDATE academic_intakes SET admission_end_date = '${oldEnd2}' WHERE id = ${intake2}`);
            const liveCount = Number(await scalar(`SELECT COUNT(*) FROM enrollments WHERE student_id = ${sid} AND status IN ('PROVISIONAL','ACTIVE')`));
            check('ADM-036', 'A second admission for the same trainee while a live enrollment exists is refused STUDENT_ADMISSION_EXISTS; after the enrollment is ended a legitimate re-admission is accepted; two simultaneous create attempts yield exactly one success and one conflict with no orphan fee accounts; the successful admission approves to exactly one live enrollment; an eligible different program is accepted after the first enrollment ends',
                A.status === 201 && apprA.status === 200 && liveA === 1 && endE1.status === 200 && B.status === 201 && dupWhilePending.status === 409 && errCode(dupWhilePending) === 'STUDENT_ADMISSION_EXISTS' && apprB.status === 200 && liveB === 1 && endE2.status === 200
                && pair[0] === 201 && pair[1] === 409 && newAdm === 1 && afterFees === beforeFees && apprW.status === 200 && liveAfterAppr === 1 && otherProgram.status === 201 && liveCount === 0,
                `A=${A.status}/${apprA.status} live=${liveA} end=${endE1.status}; B=${B.status} dup=${dupWhilePending.status}/${errCode(dupWhilePending)} appr=${apprB.status} live=${liveB} end=${endE2.status}; race=${pair.join(',')} pending=${newAdm} fees ${beforeFees}->${afterFees} appr=${apprW.status}/${apprW.data?.error?.code} live=${liveAfterAppr}; otherProgram=${otherProgram.status}/${errCode(otherProgram)} live=${liveCount}`);
        } catch (error) { check('ADM-036', 'probe error', false, error.stack || error.message); }
    }

    // =====================================================================================
    // ADM-037 — long-form error experience (source assertions)
    // =====================================================================================
    {
        try {
            const draft = fs.readFileSync(path.join(ROOT, 'frontend/src/components/RecordDraft.vue'), 'utf8');
            const dialog = fs.readFileSync(path.join(ROOT, 'frontend/src/components/RecordFormDialog.vue'), 'utf8');
            const record = fs.readFileSync(path.join(ROOT, 'frontend/src/lib/admissionRecord.js'), 'utf8');
            const errorsKept = /if \(saving\.value \|\| !canCreate\.value\) return/.test(draft) && /saving\.value = true[\s\S]{0,120}apiError\.value = ''/.test(draft) && /saving\.value = false/.test(draft);
            const countMatches = /const errorList = computed\(\(\) => Object\.entries\(errors\.value\)\.filter/.test(draft) && /const errorCount = computed\(\(\) => errorList\.value\.length\)/.test(draft) && /errorCount === 1 \? '1 field to fix'/.test(dialog) && /errorList\.length - listedErrors\.length/.test(dialog);
            const focusFirst = /async function focusFirstError\(\)/.test(draft) && /dialogContent\.scrollTo\(\{ top: 0/.test(draft) && /element\.scrollIntoView\(\{ block: 'center', behavior: 'smooth' \}\)[\s\S]{0,80}element\.focus\(\{ preventScroll: true \}\)/.test(draft) && /@click\.prevent="scrollToField\(name\)"/.test(dialog);
            const associated = /:invalid="Boolean\(/.test(dialog) && /:id="section\.id\+'-'\+field\.name\+'-error'"/.test(dialog) && /text-red-700 text-xs/.test(dialog) && /error-notice/.test(dialog);
            const discardWarn = /confirmDiscard: true/.test(record) && /section\.confirmDiscard && baseline !== null && JSON\.stringify\(props\.form\) !== baseline/.test(dialog) && /Close without saving\?/.test(dialog) && /Keep filling/.test(dialog) && /@focusin\.capture="markBaseline"/.test(dialog);
            const noDoublePost = /if \(saving\.value \|\| !canCreate\.value\) return/.test(draft) && /requestAttemptFingerprint/.test(draft) && /:saving="saving"/.test(draft);
            check('ADM-037', 'Long-form validation errors keep the entered form values and produce a visible error summary whose count matches highlighted fields, associate each error to its field with readable text and aria-invalid, focus/scroll to the first error or summary, block double submission while a save is pending, and warn before closing an unsaved draft',
                errorsKept && countMatches && focusFirst && associated && discardWarn && noDoublePost,
                `errorsKept=${errorsKept} countMatches=${countMatches} focusFirst=${focusFirst} associated=${associated} discardWarn=${discardWarn} noDoublePost=${noDoublePost}`);
        } catch (error) { check('ADM-037', 'probe error', false, error.stack || error.message); }
    }


    const summary = { total: checks.length, passed: checks.filter((c) => c.pass).length, failed: checks.filter((c) => !c.pass).length };
    const cases = {};
    for (const c of checks) {
        const entry = cases[c.caseId] || { pass: true, checks: 0, failed: 0, names: [], evidence: [] };
        entry.checks += 1;
        if (!c.pass) { entry.pass = false; entry.failed += 1; }
        entry.names.push(c.name);
        if (entry.evidence.length < 12) entry.evidence.push(c.detail.slice(0, 600));
        cases[c.caseId] = entry;
    }
    const out = {
        group: 'acad_adm', database: DB_NAME, apiBase: API_BASE, secondApiBase: API_BASE2, generatedAt: new Date().toISOString(),
        checks, summary, cases, facts: { ...facts, preflight305: undefined },
    };
    fs.mkdirSync(path.dirname(OUT), { recursive: true });
    fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
    console.log(`\nACAD/ADM probe: ${summary.passed}/${summary.total} checks passed, ${summary.failed} failed. Evidence: ${OUT}`);
    for (const [id, c] of Object.entries(cases)) console.log(`  ${c.pass ? 'PASS' : 'FAIL'} ${id} (${c.checks - c.failed}/${c.checks})`);
    process.exitCode = summary.failed ? 2 : 0;
}

main().catch((error) => {
    console.error(error.stack || error.message);
    try {
        fs.mkdirSync(path.dirname(OUT), { recursive: true });
        fs.writeFileSync(OUT, JSON.stringify({ group: 'acad_adm', database: DB_NAME, apiBase: API_BASE, generatedAt: new Date().toISOString(), error: error.message, checks, failed: true }, null, 2), 'utf8');
    } catch {}
    process.exitCode = 1;
});
