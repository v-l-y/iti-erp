# ITI ERP - QA Cycle 1 Execution Report

> **Post-Cycle-2 update (23-Dec-2026):** This file is the historical Cycle 1 snapshot dated 22-Dec-2026 (138 Pass / 0 Fail / 74 Not Run; 2/33 controls Met). Cycle 2 subsequently executed 70 of those 74 P1/P2 cases (70 Pass, 0 Fail, 4 UX Not Run), updating the cumulative status to 208 Pass / 0 Fail / 4 Not Run and 31/33 controls Met / 2 Partial. See `Cycle2_Execution_Report_2026-12-23.md`, `ITI_ERP_Execution_Record_Cycle2_2026-12-23.xlsx` and `Cycle2_Case_Outcomes_2026-12-23.csv`. Production remains NOT APPROVED.

**Cycle:** CYC-01 — smoke/access gate + P0 tranches 1–15 + P1/P2 evidence tranches + operational rehearsal (Cycle 1 conditional closure)  
**Date:** 22 December 2026 (Asia/Kolkata)  
**Candidate:** `4373cb9` baseline plus committed QA fixes `67c8a2a` (API transition contract), `79d23a5` (inclusive age boundary), `2c219e4` (QA seed trade code) and `b362565` (QA-C1-004 DB-aware health).  
**Environment:** local isolated QA databases on MariaDB 10.4.32 (port 3307), PHP 8.3.33, Vite 127.0.0.1:5173  
**Prepared by:** QA Cycle 1 (automated execution and evidence review)

## 1. Decision

## **CYCLE 1 CLOSURE: CONDITIONALLY APPROVED (user-supplied sole-owner sign-off, 22-Dec-2026) — PRODUCTION GO REMAINS NOT APPROVED.**

The smoke/access gate and every executed existing automated suite are green; after signed Compliance/Product rule cards were recorded, the former Blocked P0 cases were executed and two new defects found, fixed and retested. On 22-Dec-2026 the user supplied typed conditional approvals naming **Varun Lal Yadav as stated sole owner** for QA Lead, Security/Privacy Reviewer, Engineering/Release Manager and UAT Representative, and conditionally accepted residual risks RR-01..RR-09 for **Cycle 1 closure only**, deferring the remaining 74 P1/P2 cases and QA-C1-004 to Cycle 2 / pre-production. QA subsequently fixed QA-C1-004 in `b362565` and retested it; that defect is now Closed on QA evidence, while the remaining 74 cases stay deferred. QA recorded those approvals as supplied; it did not self-sign or independently verify authority. Cycle 1 may close conditionally, but production deployment is **NOT approved** because:

1. Compliance/Product approvals for RCARD-01..05 remain recorded from the user-supplied signed ITIERP-QA-RC-001 register. The later user-supplied conditional role approvals are recorded in the Sign-off & Residual-Risk Packet and workbook `11 Sign-off`; all four name Varun Lal Yadav (stated sole owner). They are conditional for Cycle 1 closure, not production authorisation.
2. **All 115 P0 cases are Pass: 115 Pass, 0 Blocked, 0 Not Run.** Overall is **138 Pass / 0 Fail / 74 Not Run**. QA-C1-001 S4, QA-C1-002 S2 and QA-C1-003 S3 were fixed/retested. **QA-C1-004 S3/P2 was also fixed in `b362565` and retested**: `/api/health` now returns sanitized `503 SERVICE_UNAVAILABLE` during DB outage and `200 status ok` when DB is healthy; fresh-fixture API regression **494/494**. QA-C1-004 is Closed on QA evidence. User-supplied approvals were earlier given while it was open/deferred; QA's subsequent fix satisfies that item on evidence.
3. **2/33 controls are fully Met (RC-08, RC-10), 31 Partial.** Operational rehearsal passed its 15 technical checks on disposable copies. User-supplied residual-risk acceptance remains conditional for Cycle 1 closure only. The remaining **74 Not Run P1/P2 cases**, full control coverage, production rehearsal and production-master pre-check are still deferred to Cycle 2/pre-production before a separate production Go/No-Go.

No production data was used and no production system/portal was modified. No real trainee/Aadhaar data or official portal was accessed.

## 2. Work completed in the requested order

### Step 1 — Compliance/Product rule cards approved (user-supplied signed register)

Deliverable: [Rule Card and Decision Pack v1.0](Rule_Card_and_Decision_Pack_v1.0.md) (document ITIERP-QA-RC-001).

| Rule card | Topic | Status | QA consequence |
|---|---|---|---|
| RCARD-01 | Current DGT circulars / drift | **APPROVED by Compliance & Product Owner (22-Dec-2026)** | 09-Oct-2026 closing extension is baseline; other live circulars deferred to change request per supplied disposition. |
| RCARD-02 | Trade curriculum edition — CTS 2.0 vs DGT-hosted Electrician CTS 3.0 | **APPROVED — Option A (CTS 2.0 Jan-2024 governs 2026 batch/active trades; CTS 3.0 prospective)** | Enabled CORE-012 and ADM-014 execution. |
| RCARD-03 | Age wording/date — trade gate vs SIDH checklist | **APPROVED — minimum 14 completed years inclusive (`>=14`) at 2026-08-17** | Exact boundary: 2012-08-16 PASS, 2012-08-17 PASS, 2012-08-18 FAIL. Enabled ADM-017. |
| RCARD-04 | SIDH field mapping / TraineeType | **APPROVED — observation-only** | No export/upload, no 23rd-field claim, no guessed TraineeType. |
| RCARD-05 | Time-bound oracle / test-only seed window | **APPROVED — test-only seed for Cycle 1** | Local smoke used the explicitly synthetic `BATCH_I` window; no claim about real CTS 2026-27 dates. |
| RCARD-06 | Synthetic data / no portal use | **Acknowledged by QA execution policy** | Synthetic data only; no DET/SIDH/NCVT MIS login or upload. |

The pack records the Compliance/Product approvals supplied by the user on 22-Dec-2026. QA did not self-sign them. Later user-supplied conditional role approvals are recorded in the Sign-off & Residual-Risk Packet and workbook; [OPEN_DECISIONS](../../docs/OPEN_DECISIONS.md) remains the project's unresolved-decision register.

### Step 2 — isolated QA environment prepared

- Created fresh disposable databases `iti_erp_test_qa2212a` to `f` only; the final evidence sets are `b` (API/auth/security/admission DB checks/fee/exam flow), `c` (permission policy), `d` (student/outbox), `e` (fresh UI fixture), `f` (post-fix API regression).
- `a` was an initial bootstrap attempt invalidated before product evidence by the documented Windows sandbox `spawnSync php EPERM` boundary; it is not counted as a product failure.
- Each successful suite database was initialized from the consolidated schema (59 tables) plus `backend/database/seed-test-data.sql` — synthetic trades, shifts, sessions/intakes and a clearly test-only `BATCH_I` window around the run date.
- API health returned `{"status":"ok","test_database":"iti_erp_test_qa2212b"}` (and the exact target name for each other server). No production database name was used.
- Test SMTP was a local/placeholder sink; outbox worker tests ran against a local in-process SMTP capture server and sent only synthetic messages.
- Default fixture credentials were synthetic, used only on disposable databases, and are **not** recorded in this report or evidence logs.

### Step 3 — smoke and access gate: PASS

| Evidence ID | Suite | Result | Notes |
|---|---|---:|---|
| EVID-API-01 | `e2e-api.mjs` — full API workflow | **494 / 494 passed** | Auth, institute, trade unit/ITSU, academic, admission regulatory flow, exam/certificate, fees, bulk fees, permission boundaries, reports. |
| EVID-SEC-01 | `auth-security.mjs` | **42 / 42 passed** | Origin/CSRF negatives, logout/expired session, invitation/reset replay/expiry, reset revokes sessions. |
| EVID-DB-01 | `admission-review-db-tests.php` | **10 / 10 passed** | DB constraints and trusted SIDH observation/provisional→active checks. |
| EVID-PERM-01 | `permission-policy.mjs` | **210 / 210 passed** | Principal/Admin boundary, injected Principal-only grants filtered, cross-institute reads/writes denied across domains, permission revoke/restore. |
| EVID-STU-01 | `student-test.mjs` | **102 / 102 passed** | Student activation/role, explicit per-read grants, own-data boundary, staff-write denials, shared-mobile sign-in guard. |
| EVID-UI-01 | Playwright `e2e-ui.spec.mjs` | **32 / 32 passed** | Login/navigation/forms/role UI, password-confirm step-up, masked dialog, IST rendering; no unexpected console/API 5xx. |
| EVID-AADHAAR-01 | `aadhaar-vault-test.php` | **25 / 25 passed** | Aadhaar vault/key-version/encryption tests; no database. |
| EVID-ENV-01 | `env-guard-test.php` | **19 / 19 passed** | Local-only relaxations and production test-database hiding. |
| EVID-CLIENT-01 | `admission-review-client.test.mjs` | **140 / 140 passed** | Admission-review client-side validation. |
| EVID-OUTBOX-01 | `outbox-worker-test.mjs` | **19 / 19 passed** | Valid/legacy reset mail delivered and token erased; superseded/consumed rows cancelled; local SMTP capture only. |
| **Total existing checks** | **10 suites** | **1,093 / 1,093 passed** | Check counts are assertions reported by the existing test runners, not a count of the QA-pack 212 cases. |

**Important interpretation:** these are strong supplemental regression results for the current candidate. They do **not** equal execution of all 212 QA-pack cases. All 115 P0 cases have direct QA-pack evidence after the signed-rule re-execution, while 74 P1/P2 cases remain Not Run; OPS-009 was fixed in b362565 and retested Pass.

**P1/P2 tranches 1-2 credited (direct evidence):** Tranche 1: `AUTH-002`, `AUTH-017` from the auth-security log; `OPS-006` from the existing 19/19 outbox-worker test plus the operational retry/dead-letter rehearsal. Tranche 2: `AUTH-014` (Admin Principal-only denials/self-grant refused) and `AUTH-016` (cross-institute membership/resource isolation) from the permission-policy suite. Tranche 3: `AUTH-006` (generic invalid-login response, repeated failures throttled) and `RPT-003` (report counts reconciled to enrollment state) from the final API regression. Tranche 4: `SEC-011` (recorded Aadhaar not silently clearable; explicit replacement allowed) and `EXAM-017` (exam before admission date refused) from the final API regression. Tranche 5: `ADM-008` (disability Yes can be saved while PwD category awaited; pending-details lists the gap) from the final API regression. Tranche 6: `ADM-002` (unique sequential application-number series) from final API regression and `CERT-011` (competing issue attempts create exactly one ISSUED result) from exam-depth probe. Tranche 7: `UX-004` (filled-form close confirmation and masked password confirmation for sensitive actions) from the passing UI suite. Tranche 8: `UX-002` (explicit bilingual labels, aria-labeled dynamic fields and listed validation errors) from the same passing UI suite. Tranche 9: `RPT-006` (history with previous/new values, reason, actor and timestamps; correction snapshots preserved) from API and exam-depth evidence. Tranche 10: `RPT-002` (register/list omits sensitive identity/contact/address fields and raw Aadhaar) from admission-depth evidence. Tranche 11: `CERT-002` (authorised staff saved NTC draft as NOT_ISSUED without official issue fields) from final API regression. Tranche 12: `OPS-001` (clean repeated fresh installs/parity/preflight) and `OPS-005` (backup restore 59 tables/379 rows zero mismatch, restored app usable; observed ~20.5s, no approved RPO/RTO target recorded). Tranche 13: `SEC-005` (generic 401 x5 then 429 LOGIN_RATE_LIMITED for throwaway identifier; subsequent Principal/workflow requests unaffected) from final API regression. Tranche 14: `EXAM-021` (undeclared PENDING outcome refused RESULT_NOT_DECLARED; stored attempt identifiers are system-only). Tranche 15: `OPS-003` (new disposable baseline: preview-only, apply, idempotent rerun pending0/Nothing to do, wrong-target refused exit1, post-preflight pass; existing data-preservation/backup evidence). Tranche 16: `OPS-009` was initially Fail (QA-C1-004 S3/P2), then fixed in b362565 and retested Pass: DB-down health/logging return sanitized503, healthy returns200 ok, API regression494/494 on fresh y DB.

#### UI fixture note — not a product defect

The first Playwright run on database `b` reported 31 passed / 1 failed in the "Create Administrator" step-up test with HTTP 403/409 responses. The cause was a fixture-state precondition: the preceding API suite had already created the single permitted active Administrator, so a second Administrator creation was correctly refused. On fresh database `e` with only the Principal and empty institute, the same UI suite passed **32/32**. Both logs are retained (`ui-suite-run1.log`, `ui-suite-run2-fresh-fixture.log`); the first run is treated as invalidated environment precondition, not a defect.

### Step 4 — P0 execution: directly-evidenced tranches 1–15

The execution copy is [ITI_ERP_Execution_Record_Cycle1_2026-12-22.xlsx](../ITI_ERP_Execution_Record_Cycle1_2026-12-22.xlsx). It preserves the baseline workbook unchanged.

**P0 status: 115 Pass · 0 Blocked · 0 Not Run (115 total).**

#### P0 Pass (directly evidenced — 115)

`AUTH-001, AUTH-003, AUTH-004, AUTH-005, AUTH-007, AUTH-008, AUTH-010, AUTH-011, AUTH-013, AUTH-015, CORE-002, CORE-005, CORE-010, CORE-012, ACA-005, ACA-007, ACA-009, ACA-011, ACA-012, ACA-013, ACA-014, ACA-017, ADM-001, ADM-003, ADM-005, ADM-006, ADM-009, ADM-010, ADM-012, ADM-013, ADM-014, ADM-015, ADM-016, ADM-017, ADM-018, ADM-019, ADM-020, ADM-021, ADM-022, ADM-024, ADM-025, ADM-026, ADM-028, ADM-029, ADM-030, ADM-035, ADM-038, SIDH-001, SIDH-002, SIDH-003, SIDH-004, SIDH-005, SIDH-006, SIDH-007, SIDH-009, SIDH-010, FEE-002, FEE-004, FEE-005, FEE-006, FEE-007, FEE-009, FEE-011, FEE-012, FEE-013, FEE-014, FEE-017, FEE-018, FEE-019, FEE-020, FEE-021, FEE-023, FEE-024, FEE-025, FEE-026, FEE-027, FEE-028, FEE-030, FEE-033, FEE-034, EXAM-001, EXAM-003, EXAM-004, EXAM-005, EXAM-006, EXAM-007, EXAM-008, EXAM-009, EXAM-010, EXAM-012, EXAM-013, EXAM-014, EXAM-015, EXAM-016, EXAM-018, EXAM-019, CERT-001, CERT-003, CERT-004, CERT-005, CERT-006, CERT-007, CERT-008, STU-002, STU-003, STU-004, SEC-001, SEC-002, SEC-003, SEC-004, SEC-008, SEC-010, SEC-012, RPT-005, OPS-002`

Evidence locations for each Pass are in the workbook's `Actual Result / Evidence Ref` and `Notes / Blockers` columns and trace to the logs above or targeted probes below.

#### P0 Blocked / remaining Not Run (0)

After the user-supplied signed rule cards were recorded, the former Blocked cases CORE-012, ADM-014 and ADM-017 were executed and passed after two fixes. No P0 case is Blocked or Not Run. The 74 Not Run cases are P1/P2 scope. P2 case OPS-009 initially failed QA-C1-004, then was fixed b362565 and retested Pass. No P0 case is Blocked or Not Run.

#### Targeted probes (supplemental to existing suites)

Evidence: `p0-targeted-probes-run1.json`, `p0-targeted-probes-run2.json`, `p0-targeted-probes-run3-postfix.json`.

| Case | Probe result |
|---|---|
| AUTH-004 | PASS — second first-institute setup refused HTTP 403 `BOOTSTRAP_NOT_AUTHORIZED`; no second institute. |
| CORE-005 | PASS — newly created PENDING unit could not create ITSU: HTTP 422 `TRADE_UNIT_NOT_ELIGIBLE`. |
| ACA-012 | PASS — cancel of ACTIVE batch with open trainees refused HTTP 409 `BATCH_HAS_OPEN_TRAINEES`; batch stayed ACTIVE. |
| ACA-011 | First returned 422 `VALIDATION_FAILED` (safe refusal, but lower-specificity error than documented). Logged as QA-C1-001, fixed and retested: now HTTP 409 `INVALID_BATCH_TRANSITION`, batch unchanged. |

`OPS-002` was also directly executed outside the Node probes: `apply-schema.php --yes` on populated `iti_erp_test_qa2212b` exited 2 and left 59 tables unchanged (EVID-OPS-01); read-only `schema-upgrade-check.php` exited 0 with expected definitions present (EVID-OPS-02).

#### Tranche 2 — fee depth and privacy probes

Evidence: `fee-depth-run1.json` (EVID-FEE-01), `security-privacy-run4.json` (EVID-SEC-02).

- **Fee depth: 14/14 checks passed**, adding direct Pass evidence for **13 P0 cases**: `FEE-006, FEE-009, FEE-011, FEE-012, FEE-013, FEE-017, FEE-018, FEE-019, FEE-020, FEE-023, FEE-025, FEE-026, FEE-034`.
- Verified on synthetic isolated accounts: admission-date pinned structure/charges; partial cash payment allocation/receipt/ledger/due date; exact idempotent replay (`replayed=true`) and same-key changed-payload `409 IDEMPOTENCY_CONFLICT`; over-total/mismatch/over-charge refusal with no side effect; final settlement + `SETTLEMENT`; whole-account 50% waiver split (500+500) and `NEXT_DUE_DATE_REQUIRED`; controlled credit adjustment and over-cap `ADJUSTMENT_EXCEEDS_BALANCE`; refund only from verified net credit, approval gating, ledger/drawer on pay, duplicate-pay refusal; non-cash reversal (payment REVERSED, receipt VOID, counter-ledger, second execute refused); drawer movement formula, manual adjustment, difference-note closure and closed-drawer rejection; two concurrent 1000.00 payments against 1980.00 yielded one 201 plus one safely refused 422 and balance 980.00.
- **Privacy/security: 3/3 checks passed.** `SEC-010` is Pass: Admin full-Aadhaar read denied 403; Principal read required fresh step-up, returned 12 digits only after authorisation and wrote `AADHAAR_VIEWED` audit (1→2 in the repeated evidence run); list/detail did not expose the raw value and detail was masked; DB held a 56-character non-plaintext cipher with matching last-four/hash. `SEC-008` has partial supporting evidence (Argon2id password hash, SHA-256 session-token lookup, no raw session ID stored) but remains **Not Run** as a P0 case because exhaustive logs/other-secret review is still outstanding.
- The first fee-depth harness attempt stopped on a test-script bug after 11 passed checks; it was corrected and rerun on a fresh database. The first privacy probes were corrected for missing GET step-up header and hash-prefix assertion. These were test-harness issues, not application failures or defects.

#### Tranche 3 — examination, correction and NTC controls

Evidence: `exam-depth-run2.json` (EVID-EXAM-01).

- **17/17 checks passed**, adding direct Pass evidence for **14 P0 cases**: `EXAM-003, EXAM-004, EXAM-005, EXAM-008, EXAM-009, EXAM-010, EXAM-012, EXAM-013, EXAM-014, CERT-001, CERT-005, CERT-006, CERT-007, FEE-028`.
- Verified: four-subject non-engineering set and six-subject Science-and-Mathematics set (missing/unknown/duplicate refusals); pass marks below 60%/33% with PASS refused and exact boundaries accepted; overall PASS/FAIL/PENDING mismatch refusals; Admin attendance gate and Principal-only relaxation at 79.99%, plus 80.00% accepted; server-numbered MAIN then three SUPPLEMENTARY attempts, early supplementary refused, fourth supplementary refused; full attempt/subject history retained; corrections refused for old/provisional/issued records, while a latest-attempt correction requires a reason, recalculates outcome and stores before/after snapshots; completion auto-created one NOT_ISSUED NTC row; `2000.00` outstanding fees did not block exam, completion or issue; issued NTC was immutable; duplicate number across enrollments refused; two competing issue requests produced one 201 and one 409.
- The isolated S&M subject branch was exercised by temporarily toggling the synthetic fixture trade flag to `SCIENCE_MATHEMATICS`, verifying six-subject requirement, and restoring `ANY`; no production/shared master was touched.
- The first attempt returned 16/17 because the probe's second competing issue request used an invalid pre-result issue date (422); the test harness was corrected to a valid date and rerun on a fresh database with **17/17 Pass**. This was not a product defect.

#### Tranche 4 — admission boundaries, identity/reservation matrix and last-seat concurrency

Evidence: `admission-depth-run3.json` (EVID-ADM-01).

- **14/14 checks passed**, adding direct Pass evidence for **14 P0 cases**: `ADM-003, ADM-005, ADM-006, ADM-009, ADM-010, ADM-012, ADM-016, ADM-018, ADM-019, ADM-021, ADM-024, ADM-029, ADM-030, ADM-035`.
- Verified: six missing core-field variants refused while optional/awaited details may save; mobile/email globally duplicate-refused, duplicate Aadhaar resolved to reuse-required, SRN reuse at DET-upload refused `SRN_IN_USE`; valid Aadhaar masked and invalid Verhoeff checksum refused; EWS/category and Bihar reservation/domicile matrix rules incl. RCG, SC/ST, EWS and OBC≠BC; highest qualification cannot exceed recorded cards; before-opening/future dates refused and approval rechecks a closed-window date with no enrollment; closed intake refuses new capture but an in-window pending application remains editable; admission-date fee-version mismatch refused; approved pre-upload edit preserved admission/enrollment/fee-account state; withdrawn enrollment cannot reactivate, fee account stays OPEN and exam is refused; admission lists omit sensitive keys and detail masks Aadhaar.
- **Last-seat concurrency** used a synthetic capacity-one trade/batch: two PENDING eligible applicants were approved in the same submission; exactly one returned 200, the other 409 `SEAT_CAPACITY_REACHED`, only one enrollment existed, and batch approved/occupied/capacity all reconciled to 1. The isolated capacity trade intake window was temporarily changed/restored only inside the disposable QA database; synthetic fixture state was verified restored.
- Two earlier probe runs failed on test-harness assumptions (closed-window edit used an applicant whose recorded date was allowed to fall outside the closed window; invalid enum/code expectations and fee-account lookup used the wrong response field). Those were corrected; the clean final run is **14/14 Pass**. No product defect was confirmed from those probe failures.

#### Tranche 5 — SIDH immutability/state machine, authorization and bootstrap identity

Evidence: `sidh-auth-core-run2.json` (EVID-SIDH-01).

- **5/5 checks passed**, adding direct Pass evidence for **5 P0 cases**: `AUTH-015, CORE-010, SIDH-002, SIDH-004, SIDH-006`.
- `EXAM-015` is also credited from the existing exam-depth evidence (`exam-depth-run2.json`), which directly exercised both of its requirements (correction after certificate issue and non-latest attempt refused). No new rerun was needed.
- Verified: portal skip from NOT_TRACKED to SIDH_VERIFIED, early SENT_BACK before DET upload, backward transition from SIDH_VERIFIED and invalid status refused; recorded SRN immutable (`OFFICIAL_SRN_LOCKED`) and reuse refused (`SRN_IN_USE`); PRN mandatory/unique/immutable (`PRN_CONFLICT`, `OFFICIAL_PRN_LOCKED`) and only SIDH verification activates PROVISIONAL→ACTIVE; Admin with fees.manage but no fees.view denied (403); only institute.view/role alone denied fee reads; original grants restored; malformed MIS code refused at bootstrap, valid code created, later MIS change refused `MIS_CODE_READ_ONLY`.
- The clean run used a separate synthetic bootstrap Principal for the MIS-code path. Its username login gives one part of AUTH-005 evidence; email login (API/student suites) and a unique student 10-digit mobile login (student-role suite) complete the three identifier paths, so AUTH-005 is now Pass.
- Fixture setup filled three portal-pending fields on one synthetic approved sample inside the disposable QA DB so the SRN/PRN tests could run. Initial probe attempts were corrected for this fixture readiness; the final clean run is **5/5 Pass**. No product defect was confirmed.

#### Tranche 6 — session expiry, trade-rule prerequisite, calendar and closing-time seat policy

Evidence: `misc-extra-run2.json` (EVID-MISC-01); existing API/student/SIDH evidence as referenced below.

- **5/5 new checks passed**, adding direct Pass evidence for **5 P0 cases**: `AUTH-007, CORE-002, ACA-005, ACA-009, ADM-028`; plus `AUTH-005` credited by combining existing email/username/mobile login evidence from the API, student-role and SIDH/auth probe runs.
- Verified: idle-expired session rejected 401 and a long-lived session at the absolute-expiry boundary rejected 401; trade with entry qualification temporarily NULL refused admission `TRADE_ENTRY_RULES_MISSING` (no row) and rule restored; intake opening date kept NULL through API and valid dated admission still succeeded, with the earlier API-suite refusal of an impossible closing-after-training date; 24-month Electrician ITSU paired with 6-month BATCH_I intake refused `INVALID_TRAINING_PATTERN`; after-closing withdrawal kept seat occupied (`seat_released=0`, counts unchanged), whereas open-window release had already passed in the API suite.
- The session probe initially attempted an expiry row that violated the DB check (`expires_at > created_at`, `absolute_expires_at >= expires_at`); the fixture was corrected to satisfy constraints and both expired-session paths were re-executed cleanly. No product defect was confirmed.

#### Tranche 7 — fee structure versioning, due-date authority and drawer-shortfall control

Evidence: `fee-lifecycle-run2.json` (EVID-FEELIFE-01).

- **5/5 checks passed**, adding direct Pass evidence for **5 P0 cases**: `FEE-002, FEE-004, FEE-005, FEE-014, FEE-024`.
- Verified: expired draft activation refused `FEE_STRUCTURE_NOT_EFFECTIVE`; a future-dated structure activated as scheduled and withdrawn back to DRAFT before effectiveness; activating a version for a trade left exactly one ACTIVE version and retired the previous; existing account1 stayed pinned to v1 with identical charges while a new approval received the new version's 1500+1500 charges; due dates before opening / beyond five years refused and Admin could not move an existing due date via payment; a 3000.00 settled account with an approved 500.00 credit adjustment (balance -500.00) could not pay a 500.00 cash refund from a zero-balance Admin drawer — `422 CASH_DRAWER_INSUFFICIENT`, refund stayed APPROVED, balance unchanged and no refund ledger/drawer movement posted.
- One prior probe attempt used an account that still had a positive overall balance after a 1000.00 credit adjustment, so the refund request was refused as `REFUND_CREDIT_EXCEEDED`; the fixture was corrected to settle first and then create a verified credit. Clean rerun **5/5 Pass**. No product defect was confirmed.

#### Tranche 8 — audit domain visibility and atomic Principal handover

Evidence: `handover-audit-run3.json` (EVID-HO-01).

- **2/2 checks passed**, adding direct Pass evidence for **2 P0 cases**: `AUTH-013, RPT-005`.
- `RPT-005`: Admin without users.manage was denied (403 `INSTITUTE_ACCESS_DENIED`). A limited Principal fixture holding only institute.view+users.manage (temporary revoke of 19 other permission rows in the disposable DB, restored after) received the report (54 rows): zero fee/exam/certificate domain events in logs or summary; `event_code=FEE_PAYMENT_POSTED` returned zero rows; allowed `ADMISSION_APPROVED` query returned 9; sensitive sections empty. Full Principal baseline contained 20 fee events.
- `AUTH-013`: trusted change-principal invitation left old Principal active and replacement INVITED with pending change/permission rows. Invalid token returned 400 `INVALID_INVITATION` and changed nothing. Valid acceptance returned 200: exactly one active Principal (new), old membership REVOKED, pending change cleared, old session denied institute access (403), new Principal login 200.
- Two prior audit probe attempts failed on an invalid attempt to grant `users.manage` to an Administrator (PRINCIPAL_ONLY) and then on a too-strict array-type assertion in the harness. The fixture was changed to a limited Principal and the assertion corrected; final clean run **2/2 Pass**. No product defect was confirmed.

#### Tranche 9 — versioned calendar amendment and occupied ITSU overlap for two-year training

Evidence: `calendar-itsu-run1.json` (EVID-CAL-01).

- **2/2 checks passed**, adding direct Pass evidence for **2 P0 cases**: `ACA-007, ACA-017`.
- `ACA-007`: API-suite had amended 2026 BATCH_II admission dates twice. History returned both old/new versions with reason and changer; only one distinct intake had history (id 4), no other intake/session-pattern had a history row, and current dates matched the newest version. No unrelated intake was rewritten.
- `ACA-017`: created a synthetic 2027 REGULAR intake (year-1 2027-08-17..2028-05-29) and tried to create another batch on the already occupied Electrician ITSU, whose active two-year batch has a planned second course-year. Creation was refused **409 ITSU_OCCUPIED**; candidate batch count stayed 0.

#### Tranche 10 — two-year NTC eligibility waits for both course years

Evidence: `ntc-two-year-run1.json` (EVID-NTC-01).

- **1/1 check passed**, adding direct Pass evidence for **CERT-008**.
- On the disposable DB, a seeded synthetic SIDH-verified trainee's fixture trade was temporarily simulated as 24 months/two-year cohort and a second course-year plan added (trade duration restored afterward). With only year 1 PASS: completion refused `409 COURSE_RESULTS_INCOMPLETE`, enrollment stayed ACTIVE, no certificate row, and certificate issue refused `ENROLLMENT_NOT_COMPLETED`. Year 2 PASS then completion 200 created a NOT_ISSUED certificate; issue before completion still refused; final certificate issue 201 returned ISSUED with both course years PASS.
- No product defect was confirmed. This is a synthetic fixture simulation of the generic two-year rule, not a claim about a live two-year trade cohort.

#### Tranche 11 — missing structure, deferred account and admission-date rate recovery

Evidence: `fee-recovery-run1.json` (EVID-REC-01).

- **1/1 check passed**, adding direct Pass evidence for **FEE-007**.
- On a synthetic no-structure trade/batch/application in the disposable DB: approval succeeded with provisional enrollment, `fee_account.status=PENDING_STRUCTURE`, no fee-account row. Later two activated structures existed for the trade: old effective 2026-12-01 at 1000.00 per head, newer current effective 2026-12-20 at 1500.00. Recovery on the admission dated 2026-12-10 opened exactly one account pinned to the old structure, charges 1000.00+1000.00, balance 2000.00; a repeat recovery was refused `FEE_ACCOUNT_EXISTS`.
- This confirmed the original admission-date rate is used, not the newer currently active rate. No product defect was confirmed.

#### Tranche 12 — refund-then-reversal integrity and fee-report reconciliation

Evidence: `fee-reversal-refund-run1.json` (EVID-REVREF-01), `fee-report-reconcile-run2.json` (EVID-REPORT-01).

- **2/2 checks passed**, adding direct Pass evidence for **2 P0 cases**: `FEE-021, FEE-030`.
- `FEE-021`: settled a synthetic 2000.00 UPI payment, created 500.00 verified credit by approved adjustment, paid a 500.00 CASH refund, then requested and approved reversal of the original payment. Executing without a due date was refused `NEXT_DUE_DATE_REQUIRED` and left reversal APPROVED/payment POSTED/receipt ISSUED/balance 0.00. With new due date 2027-03-01: reversal EXECUTED, payment REVERSED, receipt VOID, ledger REVERSAL debit 2000.00, balance 2000.00 and due date set. Refund stayed PAID, adjustment APPROVED; a fresh refund request was refused `REFUND_CREDIT_EXCEEDED` and no refund row was added.
- `FEE-030`: independent SQL sums reconciled the fee report and registers exactly (paise-level): 5 accounts each matched their ledger; report outstanding 9980.00/credit 0.00; head charged 10000.00 and head outstanding 9980.00; payments REVERSED 2@4000.00 + POSTED 2@20.00, receipts VOID 2@4000.00 + ISSUED 2@20.00; posted allocations 20.00 with no unallocated posted payment; refunds paid 1@500.00; reversals executed 2@4000.00; monthly collections 2@20.00; pending-structure 5. Closed drawer expected closings (3000.00 and 0.00) equalled opening + signed movements, actual/difference tied, and open drawer live expected 500.00. Recent register retained VOID receipts; two payment-register pages were disjoint (2+2 = 4 records).
- The first reconciliation harness attempt used an unsupported `limit=500` and therefore read empty registers; changed to supported `limit=100`, clean rerun **1/1 Pass**. No product defect was confirmed. Dataset is one synthetic cycle-day with current-month transactions; multi-FY date-boundary slicing was not separately exercised.

#### Tranche 13 — failed-approval side effects and secrets-at-rest/log review

Evidence: `approval-failures-run1.json` (EVID-ADM026-01), `secrets-log-run1.json` (EVID-SEC008-01).

- **2/2 checks passed**, adding direct Pass evidence for **2 P0 cases**: `ADM-026, SEC-008`.
- `ADM-026`: dedicated synthetic pending application. Admin approval attempt 403, invalid decision choice 422, unknown admission 404 all left PENDING applicant with zero enrollments/fee accounts/certificates and unchanged global and batch counts. Control approval created exactly one enrollment and one fee account. Duplicate approval on the already-approved admission returned 409 `INVALID_ADMISSION_TRANSITION` and ended-enrollment approval returned the same, both with no count changes. Earlier direct evidence also covers closed-date approval refusal (PENDING/no enrollment) and last-seat capacity refusal (one winner only).
- `SEC-008`: active users' password hashes use Argon2 and not raw passwords. A live session cookie token matched only its 32-byte `token_hash`; a fresh CLI invitation token matched its SHA-256 `token_hash` only; forgot-password created a reset hash and a v1-encrypted outbox token that decrypted only in-process and matched the reset hash. A checksum-valid synthetic Aadhaar was stored as 56-char ciphertext + 64-hex keyed hash + last4, API detail masked it, raw value absent. A full QA database dump and both application runtime logs contained **zero** occurrences of the six raw secret values (principal/admin passwords, session token, invitation token, reset token, Aadhaar).

#### Tranche 14 — SQL injection/search and stored payload rendering in Chromium

Evidence: `sec004-run2.json` (EVID-SEC004-01), `sec004-charge-adjustments-rendered.png`, `sec004-admission-detail-rendered.png`.

- **1/1 check passed**, adding direct Pass evidence for the final executable P0 **SEC-004**.
- SQL injection probes: three quote/boolean payloads on unauthenticated login returned **401 with no session cookie** and no SQL/stack text. Five SQL-meta/HTML payloads used in authenticated admissions search `q` returned **200, total 0** each; no SQLSTATE/query text. An overlong `q` returned 422. The admissions row count stayed 23→23.
- Stored XSS probes: HTML/JS event payloads with benign global markers were stored exactly in a synthetic fee-adjustment `reason` and an admission address. In real Chromium the Fees → Charge adjustments admin table and the Admission → View application detail rendered the payload as **literal text**: markers visible, no injected `<img src=x>` element, no `window.__sec004_*` handler global, console errors 0. Screenshots are retained as evidence.
- **Initial observation investigated and cleared:** a bare `q=_` first returned 23/23 admissions. Root-cause rerun on a fresh fixture: all 23 rows have a searchable `portal_status` containing a literal underscore (`NOT_TRACKED`, `DET_UPLOADED`, `SIDH_VERIFIED`); `q=__` and `q=_T_` returned 0, confirming underscore is escaped to literal and is not acting as a wildcard. Root-cause evidence: `wildcard-search-rootcause-check.json` / `api-suite-run17-wildcard-t.log` (494 checks). No product defect; earlier wildcard note is withdrawn.
- First probe attempt was corrected for a harness mistake: the synthetic name included digits, which correctly failed the documented DGT name rule (422), and the benign search baseline used "QA" while fixture application numbers contain "TEST001". Corrected to a letters-only name and existing baseline; clean rerun **1/1 Pass**. No product defect was confirmed.

#### Tranche 15 — signed rule cards recorded; formerly Blocked P0 re-executed

Evidence: `approved-rule-cards-run4.json` (EVID-RULE-01), `api-suite-run19-post-rulefix-u.log` (EVID-REG-03), and the updated `Rule_Card_and_Decision_Pack_v1.0.md`.

- The user supplied the signed ITIERP-QA-RC-001 register dated 22-Dec-2026 (Compliance/Product Owner approvals recorded; QA Lead and Security/Privacy Reviewer signatures remain pending). The QA pack was updated without inventing those pending signatures.
- Baseline execution against the approved oracle found two new defects:
  - **QA-C1-002 (S2/P1, fixed 79d23a5/retested):** DOB `2012-08-17` (exact 14 completed years) was refused `422 DGT_SESSION_ELIGIBILITY_FAILED` because the session gate used exclusive `>= cutoff`. Approved RCARD-03 requires inclusive `>=14` on 2026-08-17.
  - **QA-C1-003 (S3/P2, fixed 2c219e4/retested):** QA seed `cts_trades` held Data Entry Operator `DGT/2001` / trade code `2001` instead of verified CTS 2.0 source `DGT/2015` / `2015`.
- Final clean fixture (fresh schema + corrected seed, full API regression **494/494** before targeted run) results: **4/4 checks Pass**.
  - **CORE-012 Pass:** all active QA trades (Electrician, Fitter, Data Entry Operator) matched approved code, duration, unit strength, entry level/wording/subjects and min/max age; no mismatches or missing trades.
  - **ADM-014 Pass:** both-passed S&M accepted and approved; math-fail, science-fail, unknown answers and unsupported OTHER basis refused `TRADE_SUBJECTS_NOT_MET`; missing Science/Maths marks refused `SUBJECT_MARKS_REQUIRED`; appearing saved then approval refused `RESULT_AWAITED`; no invalid submission created a row.
  - **ADM-017 Pass:** on the 2026-08-17 training start, DOB `2012-08-16` saved201/approved200 and exact `2012-08-17` saved201/approved200 after fix; `2012-08-18` refused `422 DGT_SESSION_ELIGIBILITY_FAILED`; older control approved. Temporary max-age25 config refused older DOB1990 with `TRADE_MAXIMUM_AGE_EXCEEDED`; temporary intake/max-age test state restored.
  - Test-harness corrections during diagnosis (missing DOB option, qualification passing-year too old for a 14-year-old, wrong `.code` property) were corrected; they were not product defects. The clean final run is `approved-rule-cards-run4.json` 4/4 Pass.
- Result: the three former Blocked P0 cases are **Pass** on direct evidence; P0 total is now **115 Pass / 0 Blocked / 0 Not Run**.

### Step 5 — defects fixed, retested and regression passed

#### QA-C1-001 — S4 / P3 — fixed and closed on QA evidence

- **Title:** Invalid `ACTIVE → PLANNED` batch transition returned `422 VALIDATION_FAILED` rather than documented `409 INVALID_BATCH_TRANSITION`.
- **Impact:** Low. Request was refused and no data changed. API error-code contract/specificity only; no regulatory or financial impact.
- **Fix:** `backend/src/Modules/Academic/AcademicAdmissionApi.php` — include `PLANNED` in the request-status allow-list so the lifecycle transition table handles it, instead of rejecting it as a malformed target. `php -l` passed.
- **Commit:** `67c8a2a` - `fix(academic): return invalid transition for ACTIVE to PLANNED batch` (product file only; QA evidence folders are now tracked).
- **Retest:** `ACTIVE → PLANNED` now returns **409 INVALID_BATCH_TRANSITION** with batch still ACTIVE (`p0-targeted-probes-run3-postfix.json`).
- **Regression:** Full API suite rerun post-fix on fresh database `f`: **494/494 passed** (EVID-REG-02, `api-suite-run2-postfix.log`).
- **Defect Log:** entered in the execution workbook `10 Defect Log` row 5; status Closed; fix/retest evidence referenced. Human Product/QA Lead closure acknowledgement remains a governance step.

#### QA-C1-002 — S2 / P1 — fixed and retested on QA evidence

- **Title:** Exact 14th-birthday applicant (DOB `2012-08-17`) was refused `422 DGT_SESSION_ELIGIBILITY_FAILED` although signed RCARD-03 makes age `>=14` inclusive on 2026-08-17.
- **Impact:** Signed mandatory age-eligibility rule rejected an otherwise eligible applicant at the exact boundary; no legitimate workaround because DOB is fixed. Scope is the one-day boundary cohort.
- **Fix:** `backend/src/Modules/Academic/AdmissionEligibility.php` — SIDH session gate now compares `birthDate > cutoff` (reject later dates only), with inclusive message; trade minimum-age gate already used inclusive age arithmetic.
- **Commit:** `79d23a5` — `fix(academic): allow exact 14-year boundary per signed rule card`.
- **Retest:** baseline DOB17 refused422; after fix DOB2012-08-16 and DOB2012-08-17 both saved201/approved200, DOB2012-08-18 still422; older control approved; temporary max-age config test passed and restored. Evidence `approved-rule-cards-run4.json` 4/4 Pass and `api-suite-run19-post-rulefix-u.log` 494/494.
- **Defect Log:** execution workbook `10 Defect Log` row 6, Closed on QA evidence; human QA/Product closure acknowledgement pending.

#### QA-C1-003 — S3 / P2 — fixed and retested on QA evidence

- **Title:** QA seed `cts_trades` used `DGT/2001` / trade code `2001` for Data Entry Operator instead of the verified CTS 2.0 source `DGT/2015` / trade code `2015`.
- **Impact:** Test-only QA seed mismatch; could flow an incorrect DGT trade code into six-month batch identifiers/reports. Production master was not accessed or changed; DEO is not in the documented production master set.
- **Fix:** `backend/database/seed-test-data.sql` — corrected the DEO DGT trade code and trade code to `DGT/2015` / `2015`.
- **Commit:** `2c219e4` — `fix(seed): align Data Entry Operator DGT code with CTS 2.0 source`.
- **Retest:** fresh schema with corrected seed produced `DGT/2015` / `2015`; CORE-012 master comparison found no mismatches; full API suite on that fixture 494/494.
- **Defect Log:** execution workbook `10 Defect Log` row 7, Closed on QA evidence; human QA/Product closure acknowledgement pending.

**QA-C1-004 S3/P2 was found, fixed in b362565 and retested on QA evidence.** Before fix, liveness-only `/api/health` returned 200 ok while DB was unreachable and login returned sanitized503. After fix, `/api/health` returns sanitized503 during DB outage and 200 ok when healthy; fresh-fixture API regression 494/494. QA-C1-001 (S4), QA-C1-002 (S2) and QA-C1-003 (S3) were also fixed and retested. The 74 P1/P2 cases not yet run may contain further defects.

### Step 6 — operational readiness rehearsal on isolated disposable copies: PASS for executed scope

Evidence: `ops-readiness-summary.json` (15/15 checks), EVID-OPS-03..06. No production database, production backup, SMTP credentials or external mail were used.

- **Prior-schema upgrade:** frozen `baseline.sql` DB was created on a disposable server, baseline recorded, seed rows loaded, migrations previewed (`pending 2`) and applied (`0001_widen_application_number`, `0002_bulk_operation_cancelled`); post-upgrade `schema-upgrade-check.php` reported all expected definitions present. On a separate baseline comparand, 58 tables compared semantically (volatile timestamps/auto counters excluded): all 5 non-empty seed tables matched with zero differences. `schema-parity-test.php` independently reported **1515 definitions match** between fresh schema and baseline+migrations.
- **Upgraded application regression:** on the upgraded disposable DB, after the normal synthetic Principal bootstrap, the full guarded API suite passed **494/494** (`ops-upgraded-api-run1.log`), covering all workflow sections; no production data involved.
- **Backup/restore:** `mysqldump --single-transaction --routines --triggers --no-tablespaces` → gzip backup (24,438 bytes, SHA-256 `c105051c...d83d8c`) restored into a separate empty disposable DB. All **59 tables / 379 rows** matched source row counts and `CHECKSUM TABLE` with **zero mismatches**; restored schema preflight passed and a local API on port 8081 logged in and read admissions (200). Temporary backup file deleted after verification.
- **Backup before upgrade:** separate fresh baseline copy was backed up with gzip immediately before applying its two migrations; gzip decompression and base-table SQL verified and SHA-256 recorded; migration then completed and post-preflight passed. Temporary backup file deleted; hash/sizes retained in `ops-upgrade-w-prebackup.json`.
- **Outbox retry/dead-letter:** with a real local SMTP capture/closed-port server: first failure left row PENDING, attempts1, token retained and retry scheduled ~59s; after availability second attempt delivered once, SENT, token erased. Persistent failure produced backoff ~59/119/239/479s, fifth attempt marked FAILED, token erased, last_error retained; sixth worker run ignored the FAILED row. No real email sent.
- **DB outage/recovery:** API pointed at an unreachable DB port returned HTTP **503 `SERVICE_UNAVAILABLE`** for login with a request_id and generic message, no session cookie, no stack/path/SQLSTATE/secret text; driver context logged server-side only. Same API port recovered against restored DB (health200/login200/admissions list200).
- **Monitoring observation:** `GET /api/health` is liveness-only and returned `{"status":"ok"}` while `/api/auth/login` correctly returned 503 because the DB was unreachable. Monitoring must not treat `/api/health` as database readiness; use a data-path probe or add a documented readiness endpoint. This is an operational observation, not counted as a failed rehearsal check.

## 3. Exit criteria assessment

| Exit criterion | Status | Evidence/gap |
|---|---|---|
| Smoke/access/health gate | **Met** | EVID-API-01, SEC-01, PERM-01, UI-01, etc. |
| Zero open S1/S2 defect in executed scope | **Met for executed scope** | QA-C1-002 S2 and QA-C1-001 S4 fixed/retested; QA-C1-003 S3 fixed/retested; no open S1-S3. Not proof for unexecuted scope. |
| 100% P0 executed and Pass | **Met** | 115/115 P0 Pass; 0 Blocked; 0 Not Run. After signed rule cards, CORE-012/ADM-014/ADM-017 executed and passed following QA-C1-002/003 fixes. |
| Rule cards signed/current | **Met for Cycle1 conditional closure** | RCARD-01..05 approved by Compliance & Product Owner 22-Dec-2026; QA Lead and Security/Privacy Reviewer conditional sign-offs recorded from user-supplied packet 22-Dec-2026. |
| Full controls/regulatory evidence | **NOT MET** | All 33 controls designed, but only subset executed directly; 2/33 fully Met, 31 Partial, 74 P1/P2 cases Not Run. |
| Fee ledger zero unexplained difference | **Met for executed synthetic scope** | Fee P0 depth, versioning, recovery, reversal/refund and report reconciliation passed; multi-FY boundary/upgrade not separately rehearsed. |
| Upgrade/backup/restore/outbox rehearsals | **Met for executed scope** | Prior baseline->current migrations, 1515-definition parity, 494/494 upgraded API regression, pre-upgrade backup, 59-table/379-row backup+restore zero-mismatch, outbox retry/dead-letter and DB outage/recovery passed on disposable copies (EVID-OPS-03..06). |
| UAT and authorised sign-off | **Met — conditional Cycle1 closure** | User-supplied conditional signatures for QA Lead, Security/Privacy Reviewer, Engineering/Release Manager and UAT Representative (Varun Lal Yadav, stated sole owner, 22-Dec-2026) recorded; RR-01..RR-09 conditionally accepted for Cycle1 closure only; production not approved. |

## 4. Controls and data-safety notes

- The test-only `BATCH_I` window is a fixture (seed-test-data.sql), not an official DGT admission window; no official CTS 2026-27 opening claim is made.
- Do not treat real DGT circulars/eligibility values as validated merely because smoke tests passed on the fixture.
- No full Aadhaar/real personal data was included in logs/report. The disposable databases and runtime artefacts will be removed after evidence is archived.
- The initial confined sandbox limitation (`spawnSync php EPERM`) and initial UI active-Administrator fixture conflict are execution-environment issues; neither is logged as a product defect.

## 5. Required next actions

1. **Compliance/Product:** approvals for RCARD-01..05 are recorded from the supplied signed register. Conditional Cycle 1 closure signatures/RR acceptance are recorded as supplied; keep them with evidence. They do not approve production.
2. **QA/Engineering:** all 115 P0 cases are Pass on QA evidence; no P0 execution action remains. Engineering has committed the three QA fixes (`67c8a2a`, `79d23a5`, `2c219e4`).
3. **DBA/DevOps:** operational rehearsal passed on disposable copies. Before go-live, use a real backup immediately before any future migration and monitor `/api/health` as the readiness probe (DB-aware after the `b362565` fix: sanitized 503 during a DB outage, 200 when healthy).
4. **QA Lead / Engineering / Security:** execute Cycle 2/pre-production conditions: fix/retest or formally dispose QA-C1-004, complete the 74 remaining P1/P2 cases and control coverage, rehearse production operations and re-issue a separate production Go/No-Go. Cycle1 conditional closure is not production deployment authorisation.

## 6. Evidence index

| Evidence ID | File |
|---|---|
| EVID-API-01 | `api-suite-run1.log`; `api-suite-run1-check-index.txt` |
| EVID-SEC-01 | `auth-security-run1.log` |
| EVID-DB-01 | `admission-review-db-run1.log` |
| EVID-PERM-01 | `permission-policy-run1.log` |
| EVID-STU-01 | `student-role-run1.log` |
| EVID-UI-01 | `ui-suite-run2-fresh-fixture.log` (invalidated precondition run: `ui-suite-run1.log`) |
| EVID-AADHAAR-01 | `aadhaar-vault-run1.log` |
| EVID-ENV-01 | `env-guard-run1.log` |
| EVID-CLIENT-01 | `admission-client-run1.log` |
| EVID-OUTBOX-01 | `outbox-worker-run1.log` |
| EVID-PROBE-01/02/03 | `p0-targeted-probes-run1.json` (initial observation), `p0-targeted-probes-run2.json` (accepted layered refusal), `p0-targeted-probes-run3-postfix.json` (exact post-fix pass) |
| EVID-OPS-01/02 | `ops-002-apply-schema-refusal.log`; `ops-002-schema-preflight.log` |
| EVID-OPS-03 | `ops-readiness-summary.json`; `ops-schema-parity.log`; `ops-upgrade-preflight-baseline.log`; `ops-upgrade-migrate-preview.log`; `ops-upgrade-migrate-apply.log`; `ops-upgrade-preflight-after.log`; `ops-upgrade-w-prebackup.json`; `ops-upgrade-w-migrate.log`; `ops-upgrade-w-after.log`; `ops-upgrade-data-preservation.json`; `ops-upgraded-api-run1.log` |
| EVID-OPS-04 | `ops-backup-restore-run1.json`; `ops-restore-schema-preflight.log` |
| EVID-OPS-05 | `ops-outbox-retry-run1.json` (transient retry/success + max-attempt dead-letter) |
| EVID-OPS-06 | `ops-db-outage-run1.json` (pre-fix baseline: login503 sanitized, no session, same-port recovery; liveness-only /api/health returned200 -> QA-C1-004 S3/P2) |
| EVID-OPS-08 | `ops-db-outage-run2-healthfix.json`; `api-suite-run20-healthfix-y.log` (post-fix b362565: DB-down /api/health and login sanitized503, healthy200 ok, recovery200; fresh-fixture API regression 494/494) |
| EVID-REG-02 | `api-suite-run2-postfix.log` |
| EVID-FEE-01 | `fee-depth-run1.json` |
| EVID-SEC-02 | `security-privacy-run4.json` (Aadhaar access/audit/at-rest + secret-storage checks; SEC-008 completed separately in EVID-SEC008-01) |
| EVID-EXAM-01 | `exam-depth-run2.json` (17/17 exam, correction and NTC checks) |
| EVID-ADM-01 | `admission-depth-run3.json` (14/14 admission boundary, privacy and last-seat checks) |
| EVID-SIDH-01 | `sidh-auth-core-run2.json` (5/5 SIDH immutability, authorization and MIS bootstrap checks) |
| EVID-MISC-01 | `misc-extra-run2.json` (5/5 session expiry, trade-rule prerequisite, calendar and closing-seat checks) |
| EVID-FEELIFE-01 | `fee-lifecycle-run2.json` (5/5 fee versioning, due-date and drawer-shortfall checks) |
| EVID-HO-01 | `handover-audit-run3.json` (2/2 audit-domain visibility and atomic Principal handover checks) |
| EVID-CAL-01 | `calendar-itsu-run1.json` (2/2 versioned calendar and occupied-ITSU overlap checks) |
| EVID-NTC-01 | `ntc-two-year-run1.json` (1/1 two-year NTC/completion eligibility check) |
| EVID-REC-01 | `fee-recovery-run1.json` (1/1 deferred fee-account admission-date rate recovery check) |
| EVID-REVREF-01 | `fee-reversal-refund-run1.json` (1/1 reversal-after-paid-refund ledger/due check) |
| EVID-REPORT-01 | `fee-report-reconcile-run2.json` (1/1 independent fee report/register/drawer reconciliation) |
| EVID-ADM026-01 | `approval-failures-run1.json` (1/1 failed-approval side-effect sweep) |
| EVID-SEC008-01 | `secrets-log-run1.json` (1/1 at-rest hashing/encryption and DB/log leak scan) |
| EVID-SEC004-01 | `sec004-run2.json`; `sec004-charge-adjustments-rendered.png`; `sec004-admission-detail-rendered.png` (SQLi/search + Chromium stored-payload checks) |
| EVID-SEC004-02 | `wildcard-search-rootcause-check.json`; `api-suite-run17-wildcard-t.log` (underscore search observation investigated and cleared) |
| EVID-RULE-01 | `approved-rule-cards-run4.json` (CORE-012/ADM-014/ADM-017 4/4 after signed rule-card approvals and QA-C1-002/003 fixes) |
| EVID-REG-03 | `api-suite-run19-post-rulefix-u.log` (494/494 full API regression on fresh corrected-seed fixture) |
| Rule cards | [Rule Card and Decision Pack v1.0](Rule_Card_and_Decision_Pack_v1.0.md) |
| Per-case record | [ITI_ERP_Execution_Record_Cycle1_2026-12-22.xlsx](../ITI_ERP_Execution_Record_Cycle1_2026-12-22.xlsx) |
