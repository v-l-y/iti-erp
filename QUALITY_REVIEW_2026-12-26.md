# ITI ERP — Independent End-to-End Quality Review (Phase 1–16)

**Review dates:** 26–27 December 2026 (Asia/Kolkata)
**Baseline commit:** `67159a5` (`main`); review fixes working tree me hain aur commit nahi kiye gaye.
**Environment:** Windows, PHP 8.3.33, MariaDB 10.4.32 (isolated port 3308), MySQL 8.0.43 (isolated port 3309), Node 24.20.0, npm 11.19.0, Vite 6.4.6 production build, Playwright Chromium.
**Final verdict:** **NOT READY for production — controlled staging/UAT ke liye conditionally acceptable**, migration 0024, actual CI run, live-integration smoke aur operator/regulatory gates ke baad.

No CRITICAL code defect confirm hua. 37/37 confirmed findings (2 HIGH, 25 MEDIUM, 10 LOW) technical scope me address aur regression-verified hain; koi open confirmed code defect nahi hai. Ye policy questions (#13 reopening precedence, #14 direct SIDH verification after `SENT_BACK`) explicit behaviour/documentation ke saath `docs/OPEN_DECISIONS.md` me open hain; baaki regulatory decisions bhi owner/DET/NCVET response ke bina open hain. Isliye production verdict production deployment, live providers, production backup/restore rehearsal aur written regulatory decisions par depend karta hai.

---

## 1. Executive Summary

- **Issue totals:** 0 CRITICAL, 2 HIGH, 25 MEDIUM, 10 LOW confirmed; **37/37 addressed**. Earlier review me 2 HIGH + 14 MEDIUM + 2 LOW fix hue; follow-up me remaining 11 MEDIUM + 8 LOW fix hue.
- **Main follow-up fixes:** academic lock order aur explicit concurrency errors (`409 CONCURRENT_UPDATE`), re-admission vs result-reopen conflict (`409 ENROLLMENT_REOPEN_CONFLICT`), admission-date fee-date invariant (`409 ADMISSION_DATE_FEE_DATES_MISMATCH`), malformed nested JSON ke liye `422 VALIDATION_FAILED`, plus nine UX/accessibility items (dialogs, errors/focus, headings, mobile sticky header, disclosure/tablist ARIA, institute-switch feedback, progress bars).
- **Fresh verification (both supported databases):** API 787/787, auth-security 65/65, permission-policy 245/245, student 114/114, outbox 26/26, Playwright UI 57/57 (production build), academic concurrency 55/55, admission-review DB checks 10/10, fee-reminder checks all pass, session-fee DB checks 40/40, schema parity 1,680 definitions (MariaDB) / 1,672 (MySQL 8), migration 0024 rehearsal passed.
- **Other checks:** PHP lint 221 files clean; Node syntax checks clean; frontend build passed; Aadhaar vault 31/31; environment guard 21/21; API error-handler 5/5; admission-client 144/144; `npm audit` 0 vulnerabilities; Composer audit no advisories; `git diff --check` clean.
- **Honest note:** Parallel Vite-dev UI runs me do single-test transient failures aaye (`Fee heads list and create`, `Password confirmation`). Root cause conclusively prove nahi hua (Vite dev-server timing/optimization reload ka suspicion hai). Iske baad isolated fresh database run aur production-build preview dono databases par **57/57** pass hue; final product assertion koi fail nahi hua.
- **Production blockers:** written DET/SIDH/NCVET/owner decisions, live SMTP/SMS/WhatsApp/SIDH verification, Hostinger/Apache/TLS/cron deployment, production backup copy + restore drill, actual GitHub Actions remote run, migration 0024 production-copy rehearsal.

---

## 2. Phase 1–16 Coverage

**Legend:** **PASSED** = final code/tests/evidence par execute aur verify hua; **BLOCKED** = environment/access/decision ne rok diya; **NOT RUN** = attempt nahi kiya.

| Phase | Scope | Result | Evidence / notes |
|---:|---|---|---|
| 1 | Repository, architecture, module map | **PASSED** | 78 backend PHP source files, 18 Vue views, 66-table schema, router/API modules, frontend shell/components audited. |
| 2 | Documentation vs implementation | **PASSED** | Schema counts (66), auth/recovery flow, key rotation, admission edit policy, fee rules, open decisions, test counts corrected; historical changelog preserved. |
| 3 | Database schema, constraints & migrations | **PASSED** (local); production apply **NOT RUN** | 66 InnoDB tables, composite tenant FKs/CHECKs/indexes; baseline+migrations parity; migration 0024 rehearsal on pre-0024 schema passed both DBs. |
| 4 | Authentication, session, password recovery & step-up | **PASSED** | Login/invite/activation/forgot/reset/temp-password change, CSRF/origin/cookies/rate limits, reset-token invalidation, step-up confirmation. |
| 5 | Authorization, permissions & multi-tenant isolation | **PASSED** | `PermissionPolicy`/`InstituteAuthorizer`, role ceilings, manage-vs-view read gaps fixed, cross-institute reads/writes tested. |
| 6 | Institute setup, memberships, roles & handover | **PASSED** | Bootstrap, invite/activate, Admin/Principal lifecycle, role changes, institute switch error handling, permission edits. |
| 7 | Academic setup (intakes, batches, course years) | **PASSED** | Dates/session/seat rules, batch lifecycle, course-year plans, lock order and validation; malformed input handling verified. |
| 8 | Admission lifecycle & eligibility | **PASSED** | Create/edit/resubmit/approve/reject/correct/withdraw/cancel, qualifications/eligibility, seat capacity, admission-date/fee-date invariant verified. |
| 9 | DET/SIDH observation & enrollment lifecycle | **PASSED** (local); live SIDH **NOT RUN** | Portal transitions, PRN confirmation, withdrawal/cancellation; SIDH confirmation vs withdrawal race passed 55/55 both DBs; policy decisions #13/#14 open. |
| 10 | Bulk imports & bulk fee operations | **PASSED** | Excel/template validation, all-or-nothing imports, history/items, batch payments/waivers/refunds, cancellation dialog. |
| 11 | Examination & NTC certificate | **PASSED** | AITT results, pass-mark/attendance/relaxation rules, correction presence semantics, reopen conflict rollback, certificate draft/issue/correction. |
| 12 | Fees, ledger, waivers, refunds & cash | **PASSED** (local); production migration/backup **NOT RUN** | Structures/accounts/charges, idempotent payments, receipts, waiver reservation ordering, due-date snapshot (0024), reminders, refunds/reversals, cash drawer. |
| 13 | Messaging, outbox worker & notifications | **PASSED** (stub local); live providers **NOT RUN** | SMTP/SMS/WhatsApp settings, templates, recipient directory permissions, history membership filter, outbox worker delivery/erasure 26/26. |
| 14 | Reports, dashboard, audit & student portal | **PASSED** | Dashboard counts, fee/admission/academic/audit reports, URL-persisted tabs, role-aware audit, student-scoped views and permission boundaries. |
| 15 | Frontend UX, responsive layout & accessibility | **PASSED** (targeted Chromium) | Build passed; 57 Playwright checks both DBs; contrast/accessible names/headings/focus/dialogs/ARIA/sticky offset verified; full manual screen-reader audit **NOT RUN**. |
| 16 | CI, deployment & operations | **PASSED** (local equivalent); remote/deploy **BLOCKED / NOT RUN** | CI workflow updated for both DBs + new tests; local equivalent run passed. Actual GitHub Actions run, Hostinger/Apache/TLS/cron, live backup restore and production env **NOT RUN**. |

---

## 3. Findings and Resolution (37/37)

### 3.1 Summary

| Severity | Confirmed | Addressed | Open code defect |
|---|---:|---:|---:|
| CRITICAL | 0 | 0 | 0 |
| HIGH | 2 | 2 | 0 |
| MEDIUM | 25 | 25 | 0 |
| LOW | 10 | 10 | 0 |
| **TOTAL** | **37** | **37** | **0** |

### 3.2 HIGH (2/2 resolved)

| ID | Issue | Fix and verification | Status |
|---|---|---|---|
| **UX-01** | Five filter comboboxes (Admission Report, Bulk Operations) had no accessible names. | Label ids + `aria-labelledby`; Chromium role/name checks passed; UI suite passed. | **RESOLVED** |
| **UX-02** | 500-level text/border utilities failed WCAG AA contrast on white. | Replaced with 700-level tokens across 12 Vue files; computed ratios 5.02:1–6.70:1; no raw 500 text/border utilities remain. | **RESOLVED** (colour-only semantic indicators still a LOW enhancement note) |

### 3.3 MEDIUM (25/25 resolved)

**Earlier review fixes (14):**

| ID | Issue | Fix / verification | Status |
|---|---|---|---|
| **SEC-01** | Fee-reminder preview readable with manage-only grant. | Now requires `fees.view` + `fees.manage`; permission regression passed (245/245). | **RESOLVED** |
| **SEC-02** | Message templates/recipient directory readable with manage-only grant. | Now requires `admission.view` + `admission.manage`; permission regression passed. | **RESOLVED** |
| **SEC-03** | Docs falsely claimed `AUTH_HMAC_KEY` rotation signs out sessions. | Docs corrected; separate operator session-revocation SQL documented. No code change; drill not run. | **RESOLVED (docs)** |
| **FEE-01** | Reverse waiver approval ignored earlier pending request reservation. | Approval loads earlier pending waivers' reservations; reverse-order E2E passed. | **RESOLVED** |
| **FEE-02** | Same-second payments misattributed due date in reminders. | Added `fee_payments.agreed_due_date` + migration `0024`; reminder prefers snapshot, legacy fallback; same-second test + rehearsal passed. | **RESOLVED** |
| **FEE-03** | Future-year reminder lookup included zero-balance years. | `HAVING amount > 0` filter added; fee-reminder suite passed. Dedicated 36-month fixture still not added (test gap noted). | **RESOLVED (test gap)** |
| **FEE-04** | Fee account opening raced structure withdrawal to DRAFT. | Structure row locked `FOR UPDATE` and active/activated state rechecked; `FEE_STRUCTURE_NOT_APPLICABLE` 409 path added. Existing flows passed; dedicated two-session race test not added (test gap noted). | **RESOLVED (test gap)** |
| **ACA-03** | Exam correction omitted marks parsed as null and skipped pass-mark validation. | Presence-aware marks: absent keeps value, explicit null clears, ABSENT clears obtained marks; effective values validated; API tests passed. | **RESOLVED** |
| **ACA-07** | Exam UI showed correction action to `examination.manage` users. | UI gated by `examination.correct`; backend already enforced; source + UI checks passed. | **RESOLVED** |
| **DOC-01** | Schema documentation counts/lists stale. | Corrected to 66 tables and missing global-fee/concession/migration tables listed. | **RESOLVED** |
| **DOC-03** | Forgot-password docs described CLI-only recovery. | Docs updated to public queue flow + CLI fallback. | **RESOLVED** |
| **DOC-04** | Removed `recorded_admission_reference` still advertised. | Removed from current docs/instructions. | **RESOLVED** |
| **DOC-05** | Admission edit policy contradicted code. | Docs aligned to implemented `SENT_BACK` / `OFFICIAL_ADMISSION_LOCKED` behaviour. | **RESOLVED** |
| **DOC-06** | Test README counts stale. | Counts and run notes updated (further updated in follow-up). | **RESOLVED** |

**Follow-up review fixes (11):**

| ID | Issue | Fix / verification | Status |
|---|---|---|---|
| **ACA-01** | Failing correction on COMPLETED enrollment could auto-reopen beside a live re-admission, yielding generic conflict. | Explicit `409 ENROLLMENT_REOPEN_CONFLICT` with full rollback; E2E verifies status/marks/attempt unchanged. Precedence policy remains open decision #13. | **RESOLVED (policy #13 open)** |
| **ACA-02** | Academic writes used inconsistent lock order; deadlocks surfaced as 500. | Canonical lock order (batch → admission → enrollment or enrollment → children), row locks, post-lock rechecks; deadlock/lock-timeout → `409 CONCURRENT_UPDATE`. Two-session SIDH-confirm vs withdrawal regression 55/55 both DBs. | **RESOLVED** |
| **UX-03** | Dialog closed/lost input when request failed; detail load had no retry. | Dialog-owned pending/error state; stays open with values and inline alert; detail retry; UI regressions passed. | **RESOLVED** |
| **UX-04** | Login mode switch dropped keyboard focus and announcement. | Focus moves to new first field; mode heading live-announced; UI test passed. | **RESOLVED** |
| **UX-05** | Row async actions lacked busy/disable state. | Per-row pending state, disabled/loading trigger, duplicate-click ignored; UI tests passed. | **RESOLVED** |
| **UX-06** | Field errors not linked to inputs; error summary not focused. | Shared error ids/`aria-describedby`/`aria-invalid`, summary focus; UI tests passed. | **RESOLVED** |
| **UX-07** | Card/portal/login heading structure skipped or missing. | Semantic headings and mobile login `h1`; portal heading levels fixed; UI tests passed. | **RESOLVED** |
| **UX-08** | Hard-coded `scroll-padding-top` failed when header wrapped. | Header measured and CSS variable updated; 320px test passed. | **RESOLVED** |
| **UX-09** | Disclosure triggers/tablists lacked ARIA state/names. | `aria-expanded`/`aria-controls`, named tablists; UI tests passed. | **RESOLVED** |
| **UX-10** | Institute-switch failure/denied redirect was silent. | Visible announced failure and denied-route notice; UI test passed. | **RESOLVED** |
| **UX-11** | Progress/funnel bars unnamed. | Stage-specific `aria-label`s; UI tests passed. | **RESOLVED** |

### 3.4 LOW (10/10 resolved)

| ID | Issue | Fix / verification | Status |
|---|---|---|---|
| **AUTH-01** | Temp-password change left reset tokens/pending reset emails valid. | Same transaction invalidates tokens and cancels pending reset emails; auth-security 65/65. | **RESOLVED** |
| **AUTH-02** | Account-email history included former members. | Filter active membership (`m.status = 'ACTIVE'`); existing API suite passed. Dedicated regression test not added (test gap noted). | **RESOLVED (test gap)** |
| **ACA-04** | Direct `SENT_BACK → SIDH_VERIFIED` behaviour ambiguity. | Current conservative policy explicitly documented; open decision #14 tracks DET/SIDH confirmation. | **RESOLVED (policy #14 open)** |
| **ACA-05** | Admission-date edit could leave payments/due dates before fee-date floor. | Refuses with `409 ADMISSION_DATE_FEE_DATES_MISMATCH` naming offending date/payment; E2E passed. | **RESOLVED** |
| **ACA-06** | Malformed nested JSON produced 500. | Non-string nested fields return `422 VALIDATION_FAILED` with field errors; API checks across qualification/exam/enrollment/certificate/course-year passed. | **RESOLVED** |
| **DOC-02** | Fee blueprint/workflow retained legacy V1 contradictions. | Current implemented rules rewritten; schema inventory updated. | **RESOLVED** |
| **UX-12** | Mixed native `alert`/`confirm` and branded dialogs. | Native calls replaced with branded dialogs/inline messages; UI tests passed. | **RESOLVED** |
| **UX-13** | 404 had button nested inside link. | Single interactive element; UI test passed. | **RESOLVED** |
| **UX-14** | Header showed raw role enum. | Shared readable role formatter; UI test passed. | **RESOLVED** |
| **UX-15** | Report tabs not persisted in URL. | Route-query tab state across fee/admission/academic/bulk reports; deep-link/reload/Back test passed. | **RESOLVED** |

**Residual test/UX notes:** `FEE-03` focused 3-year fixture, `FEE-04` dedicated two-session fee-structure race and `AUTH-02` dedicated former-member history regression add nahi hue; code paths existing/related suites se verify hue. Colour-only good/bad indicators (WCAG 1.4.1 enhancement) remain for product choice.

---

## 4. Implementation Summary

- **Working tree:** 72 tracked files modified (+2,156 / −559 lines), plus new migration `backend/database/migrations/0024_payment_agreed_due_date.php`, new tests `backend/tests/api-error-handler-test.php`, `backend/tests/migration-0024-rehearsal-test.php`, `frontend/tests/academic-concurrency.mjs`, and this report. **Koi commit nahi kiya gaya.**
- **Backend:** `ApiErrorHandler` (deadlock/timeout mapping), academic lock-order/portal/resubmission/application checks, exam correction/reopen handling, fee reminder/agreed-due-date/structure lock changes, authorization read fixes, temp-password token invalidation, message-history membership filter, schema update and migration 0024.
- **Frontend:** shared dialog/form/tab/ARIA/UX fixes across views/components, branded dialogs, URL-persisted report tabs, focus/error/heading/contrast fixes, optional `API_PROXY_TARGET` for isolated Vite runs (default unchanged).
- **Tests:** new API regressions, permission/auth checks, UI regressions (57 total), concurrency suite, API error-handler test, migration rehearsal, admission-review DB compatibility with MariaDB/MySQL 8.
- **Docs/CI:** `CHANGELOG.md`, `DATABASE.md`, `API_CONTRACT.md`, `ERROR_CODES.md`, `OPEN_DECISIONS.md` (#13 + #14), fee/admission/auth docs, `DEPLOYMENT.md`, `frontend/tests/README.md`; CI workflow updated for new tests and both-DB matrix. Historical changelog entries preserved; no production data changed.

---

## 5. Validation Results

### 5.1 Final fresh checks (PASSED)

All mutating runs disposable `iti_erp_test_*` databases par kiye gaye; `iti_erp_local` aur pre-existing `8080`/`5173` services ko touch nahi kiya gaya. Evidence logs `.qa_work/final/f27-*.log` me hain (gitignored).

| Check | MariaDB 10.4.32 | MySQL 8.0.43 | Status |
|---|---|---:|---|
| PHP lint (`php -l`, 221 files) | 0 failures | 0 failures | **PASSED** |
| Node syntax check (changed JS/MJS files) | clean | clean | **PASSED** |
| Frontend production build (`npm run build`) | 350 modules, built | same build | **PASSED** |
| API E2E (`tests/e2e-api.mjs`) | 787/787 | 787/787 | **PASSED** |
| Auth security (`tests/auth-security.mjs`) | 65/65 | 65/65 | **PASSED** |
| Permission policy (`tests/permission-policy.mjs`) | 245/245 | 245/245 | **PASSED** |
| Student role (`tests/student-test.mjs`) | 114/114 | 114/114 | **PASSED** |
| Outbox worker (`tests/outbox-worker-test.mjs`, local SMTP/SMS stubs) | 26/26 | 26/26 | **PASSED** |
| Playwright UI (`tests/e2e-ui.spec.mjs`, production preview build) | 57/57 | 57/57 | **PASSED** |
| Academic concurrency (`tests/academic-concurrency.mjs`) | 55/55 | 55/55 | **PASSED** |
| Admission review DB (`backend/tests/admission-review-db-tests.php`) | 10/10 | 10/10 | **PASSED** |
| Fee reminder rules (`backend/tests/fee-reminder-db-tests.php`) | all 24 checks pass | all 24 checks pass | **PASSED** |
| Session fee DB (`backend/tests/session-fee-db-tests.php`) | 40/40 | 40/40 | **PASSED** |
| Schema parity (`schema-parity-test.php`) | 1,680 definitions match | 1,672 definitions match | **PASSED** |
| Migration 0024 rehearsal (`migration-0024-rehearsal-test.php`) | passed, 65 table counts/sentinel unchanged, rerun clean | passed, same | **PASSED** |
| API error handler (`api-error-handler-test.php`) | 5/5 (no DB) | — (no DB) | **PASSED** |
| Aadhaar vault (`aadhaar-vault-test.php`) | 31/31 (no DB) | — (no DB) | **PASSED** |
| Environment guard (`env-guard-test.php`) | 21/21 (no DB) | — (no DB) | **PASSED** |
| Admission client (`npm run test:admission-client`) | 144/144 (no DB) | — (no DB) | **PASSED** |
| `npm audit --omit=dev --audit-level=high` | 0 vulnerabilities | — | **PASSED** |
| `composer audit --locked` (backend) | no security advisories | — | **PASSED** |
| `git diff --check` | clean (CRLF conversion warnings only) | — | **PASSED** |

### 5.2 Failed / transient runs investigated

- **FAILED (transient, resolved):** Parallel Vite-dev UI runs me MariaDB side par do single-test failures aaye — `Fees › Fee heads list and create` (tab click ke baad 5s me button visible nahi; dev server timing suspected) aur rerun me `Password confirmation › Sensitive action asks for the password in a masked dialog`. Same code par fresh isolated DB run 57/57 aur production-build preview 57/57 dono databases par pass hua; final product assertion fail nahi hua. Root cause conclusively prove nahi hua, isliye production build validation ko primary evidence mana gaya.
- **Earlier review runs:** sandbox child-process `EPERM`, one waiver-test fixture missing `next_due_date`, wrong relative env path for outbox test — sab test/environment setup issues the, product defects nahi; corrected aur fresh rerun pass.
- **No final suite failed or skipped.**

### 5.3 BLOCKED / NOT RUN

- **BLOCKED (access/decision):** official DET/SIDH/NCVET/owner responses for open decisions (#1–#7, #9–#14) aur clarification draft; production credentials/live portal access.
- **BLOCKED (environment):** actual GitHub Actions remote run (local equivalent both DBs par run hua; YAML parser install nahi hai), Hostinger deployment/Apache/mod_rewrite/TLS/real cron.
- **NOT RUN:** live SMTP/SMS/WhatsApp delivery, live DET/SIDH OAuth/upload/sync, production backup off-server copy + restore drill, migration 0024 production copy application, `PTR`/full manual screen-reader audit, axe-core automated scan, load/soak/performance profiling, Windows high-DPI/scaling beyond tested viewports, PHPStan/Psalm/coverage (configured nahi).
- **Note:** `.env.production` locally deployment-like values ke saath gitignored/outside docroot/packaging-rejected hai; values report me include nahi; share hua ho to credentials rotate karein. `AUTH_HMAC_KEY` rotate karne se sessions revoke nahi hote — documented operator SQL/drill use karein.

---

## 6. Open Product / Regulatory Decisions

`docs/OPEN_DECISIONS.md` me owner/DET/NCVET ke written answer ka intezaar hai:

- **Item #13 (new):** corrected result se completed enrollment reopen vs existing live re-admission ki precedence — abhi explicit `409 ENROLLMENT_REOPEN_CONFLICT` se rollback hota hai; policy decide karni hai.
- **Item #14 (new):** `SENT_BACK` ke baad direct `SIDH_VERIFIED` allowed hai (current documented policy); DET re-upload mandatory hai ya nahi, written confirmation chahiye.
- **Other open items:** SIDH 22-vs-23 field mapping, late data entry, admission-type mapping, official exam identifiers, mandatory NTC fields, cross-institute Aadhaar handling, APAAR minor consent, non-domicile reservation treatment for private admissions, trade-wise PwD mapping, export automation, future session cut-offs/seat matrix. In guesses implement nahi kiye gaye; clarification letter draft `OPEN_DECISIONS.md` me ready hai.

---

## 7. Production Readiness

**Verdict: NOT READY for production; conditionally acceptable for controlled staging/UAT.**

**Why conditionally acceptable:** 37/37 findings addressed; fresh code, both DB engines, production frontend build, auth/permission/fee/admission/exam/concurrency/UI regressions pass; schema parity + migration 0024 rehearsal pass; no critical tenant/financial/data-loss defect found.

**Production exit conditions:**

1. Product owner decisions #13/#14 aur applicable regulatory open items resolve karein; clarification letter bhejein aur written reply record karein.
2. Migration 0024 production copy par rehearse karein, backup + checksum verify karke apply karein, `schema-upgrade-check.php`/parity verify karein; `schema.sql` populated DB par import na karein.
3. Actual GitHub Actions workflow MariaDB 10.4 + MySQL 8.0 matrix par green ho (including naye tests).
4. Hostinger/Apache/TLS/real cron deploy verify karein; outbox worker cron schedule karein; production-like build par UI smoke + live SMTP/SMS/WhatsApp/DET/SIDH integration smoke karein.
5. Operator off-server backup copy, restore drill, encryption-key custody/rotation aur session-revocation procedure confirm karein.
6. Product/security owner residual test gaps (`FEE-03`, `FEE-04`, `AUTH-02`) aur colour-only semantic indicators ko accept ya schedule karein.

---

*Evidence logs disposable review runs ke `.qa_work/final/` me hain; report me koi secrets ya production data nahi. Isolated review DB servers/test databases verification ke baad cleanup kiye gaye; local pre-existing `8080`/`5173` services untouched rahe.*
