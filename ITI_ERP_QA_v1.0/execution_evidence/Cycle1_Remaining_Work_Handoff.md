# Cycle 1 - Remaining Work Handoff (22 December 2026)

> **Post-Cycle-2 update (23-Dec-2026):** This handoff is the historical Cycle 1 snapshot. Cycle 2 completed 70 of the 74 remaining P1/P2 cases (70 Pass, 0 Fail) and left 4 UX cases Not Run (UX-001, UX-003, UX-005, UX-006); cumulative status is 208 Pass / 0 Fail / 4 Not Run and 31/33 controls Met (2 Partial; RC-23, RC-32). Current report: `Cycle2_Execution_Report_2026-12-23.md`; current gap matrix: `remaining-scope-and-control-gaps.json`; archived Cycle 1 gap snapshot: `Cycle1_Remaining_Scope_and_Control_Gaps.json`. Production remains NOT APPROVED.

**Candidate:** `4373cb9` + `67c8a2a` + `79d23a5` + `2c219e4` + `b362565`  
**QA evidence:** execution workbook and evidence manifest in this folder. All disposable QA DBs/APIs are stopped; no production data/system accessed.  
**Status: CYCLE 1 CLOSURE CONDITIONALLY APPROVED (user-supplied sole-owner approval, 22-Dec-2026) — PRODUCTION NOT APPROVED; remaining items deferred to Cycle 2 / pre-production.** QA subsequently fixed/retested QA-C1-004; that item is closed on QA evidence.

## 1. Verified status snapshot

| Item | Result |
|---|---|
| P0 | **115 / 115 Pass**, 0 Blocked, 0 Not Run |
| Overall scope | **138 Pass**, **0 Fail**, **74 Not Run** (62 P1 + 12 P2) |
| Regulatory controls | **2/33 fully Met** (RC-08, RC-10), **31 Partial** — current gap matrix |
| Operational rehearsal | 15/15 technical checks in `ops-readiness-summary.json`; DB outage/recovery retested after fix |
| QA-C1-004 | **Fixed `b362565`, retested, Closed on QA evidence** — `/api/health` is DB-aware: sanitized503 when DB unreachable, 200 ok when healthy; fresh-fixture API regression **494/494** |
| Human sign-offs | User-supplied typed conditional approvals 22-Dec-2026: QA Lead, Security/Privacy Reviewer, Engineering/Release Manager, UAT Representative — **Varun Lal Yadav, stated sole owner**, recorded as supplied |
| Residual-risk acceptance | RR-01…RR-09 **conditionally accepted** by user-supplied sole-owner approval 22-Dec-2026 for **Cycle 1 closure only**; RR-07 QA-C1-004 now closed by fix/retest; remaining 74 P1/P2 and production rehearsals deferred to Cycle 2 / pre-production |
| Decision | **Cycle 1 closure: conditional; production Go/No-Go: NOT APPROVED / deferred** |

## 2. QA-C1-004 — closed on QA evidence

Before fix, liveness-only `GET /api/health` returned `200 {"status":"ok"}` while the DB was unreachable; `/api/auth/login` correctly returned sanitized `503 SERVICE_UNAVAILABLE` with request_id. On a fresh isolated fixture (`iti_erp_test_qa2212y`), QA added a `SELECT 1` readiness check in `HealthController` (commit `b362565`, `fix(health): report data-service readiness during DB outage`). Retest evidence: `ops-db-outage-run2-healthfix.json` and `api-suite-run20-healthfix-y.log`.

- Healthy DB: `GET /api/health` -> 200 `{"status":"ok","test_database":"iti_erp_test_qa2212y"}`
- DB unreachable (closed port 3399): `/api/health` -> **503 SERVICE_UNAVAILABLE**, request_id present, no stack/path/SQLSTATE/secret/cookie leak; `/api/auth/login` -> sanitized503
- Same-port recovery with restored DB: health200 / login200 / admissions list200
- Fresh-fixture full API regression after fix: **494/494 Pass**
- Disposable API stopped and `iti_erp_test_qa2212y` dropped; no QA ports listening

Residual note: client response takes about 2.3s to fail when DB port is closed (observed). No approved latency SLA is recorded for health. Defect remains closed on QA evidence; human closure acknowledgement pending.

## 3. Highest-leverage remaining QA work (Cycle 2 / pre-production)

Full machine-readable list: `remaining-scope-and-control-gaps.json` (74 Not Run cases, priorities, modules, controls). Controls closest to complete (one linked case each):

- RC-16 -> `EXAM-002` (course-year must exist/valid for trade duration)
- RC-20 -> `CERT-009` (NTC issue-date lower/upper boundaries incl latest result and IST date)
- RC-19 -> `EXAM-022` (attempt/subject save atomic incl correction transactions)
- RC-02 -> `CORE-011`
- RC-06 -> includes `ADM-032` (plus ACA-018)
- RC-07 -> includes `ADM-033` (plus CORE-015)

Other remaining modules: Fee management, Academic intake/batch, Core masters, Auth-009/012, SIDH tracking/history, Student portal, Reports, UX keyboard/zoom/browser/performance. These need targeted execution on a fresh isolated fixture before any status change. Existing logs did not contain direct assertions for them; they were deliberately left Not Run rather than inferred Pass.

## 4. Sign-offs and residual-risk decisions

User supplied typed entries on 22-Dec-2026 naming **Varun Lal Yadav as stated sole owner** for every role: QA Lead, Security/Privacy Reviewer, Engineering/Release Manager and UAT Representative each **Approved (Conditional)**; residual-risk acceptance ☑ Conditional — "Accepted by sole owner Varun Lal Yadav for Cycle 1 closure; remaining 74 P1/P2 cases and QA-C1-004 deferred to Cycle 2 / pre-production check". QA recorded these in `Cycle1_Signoff_and_Residual_Risk_Packet.md` and workbook `11 Sign-off`. QA did not self-sign and has not independently verified identity/authority; approval is for Cycle 1 closure only, not production authorisation. QA subsequently fixed/retested QA-C1-004, so that deferred item is now closed on QA evidence; remaining74 and production rehearsals still deferred.

## 5. Re-run / evidence commands

- QA workbook builder: `docs/qa/_source/apply_execution_results.py` (requires openpyxl); output is the execution workbook.
- Ops scripts (`EVID-OPS-*`): `docs/qa/_source/ops_backup_restore_probe.mjs`, `ops_outbox_retry_probe.mjs`, `ops_outage_probe.mjs`, `ops_preupgrade_backup_probe.cjs`; each uses only disposable `iti_erp_test_qa2212*` DBs and local capture/closed ports. Run with QA env (`DB_PORT=3307`, `APP_ENV=testing`) and restore/upgrade fixtures as needed; never point at production.
- Before any fresh status: verify candidate commit, fresh disposable DB, direct evidence record, then rebuild workbook/recalc/manifest. Never mark Pass from titles or assumptions.

## 6. Final honesty notes

- QA-C1-004 initial Fail is preserved in `ops-db-outage-run1.json`; post-fix evidence is `ops-db-outage-run2-healthfix.json`. Workbook defect log row 8 shows closed on QA evidence with fixed build.
- Observed backup+restore+smoke duration ~20.5s is **not** proof of a target RTO because no approved target is documented; RR-06/08 track it.
- No real trainee/Aadhaar data, production DB, production backup, external SMTP or government portal was accessed.
