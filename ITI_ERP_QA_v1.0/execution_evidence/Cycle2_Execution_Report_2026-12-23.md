# ITI ERP - QA Cycle 2 Execution Report

**Cycle:** CYC-02 - remaining 74 P1/P2 cases (62 P1 + 12 P2) from the Cycle 1 conditional-closure handoff  
**Date:** 23 December 2026 (Asia/Kolkata)  
**Candidate:** the first five groups ran on `b362565` plus the fixes later committed in `c60289e`; the four UX groups ran on `c60289e` plus the screen fixes committed in `482c9a7`; UX-005 and UX-006 also with the numbering fix committed in `df837e4`  
**Environment:** isolated disposable databases on MariaDB 10.4.32 (port 3307), PHP 8.3.33, separate local QA API processes per group; synthetic data only  
**Prepared by:** QA Cycle 2 (automated probe execution and evidence review)

## 1. Result

**Cycle 2 scope: 74 of 74 cases Pass, 0 Fail, 0 Not Run.**

**Cumulative pack: 212 Pass / 0 Fail / 0 Not Run out of 212 cases (P0 115/115, P1 82/82, P2 15/15). Controls: 33/33 Met.**

The browser matrix and the performance limits were decided by Claude under the user's delegation, 23-Dec-2026 IST, before the measurements; they are not a signed Product Owner approval.

**Production Go/No-Go remains NOT APPROVED.** Cycle 2 has no production sign-off; the Cycle 1 user-supplied conditional approvals covered Cycle 1 closure only. The required human sign-offs, the production operational rehearsal and the production-master pre-check are still open before a separate production decision.

## 2. Evidence executed

All checks reported below passed directly from the probe evidence; no case was inferred Pass from its title. Every probe ran against a disposable clone of the controlled QA baseline with synthetic records.

| Evidence file | Group | Database | Generated (UTC) | Cases | Checks |
|---|---|---|---|---:|---:|
| `cycle2_acad_adm_run2.json` | acad_adm | `iti_erp_test_qa2212zacad` | 2026-12-22T19:43:08.376Z | 21 | 41 / 41 |
| `cycle2_core_run1.json` | core | `iti_erp_test_qa2212zcore` | 2026-12-22T14:57:21.500Z | 14 | 29 / 29 |
| `cycle2_exam_run1.json` | exam_sidh_cert | `iti_erp_test_qa2212zexam` | 2026-12-22T18:07:24.899Z | 11 | 11 / 11 |
| `cycle2_fees_run1.json` | fees | `iti_erp_test_qa2212zfees` | 2026-12-22T14:01:12.605Z | 11 | 92 / 92 |
| `cycle2_student_ops_run1.json` | student_ops | `iti_erp_test_qa2212zstu` | 2026-12-22T16:47:15.872Z | 13 | 15 / 15 |
| `cycle2_ux_keyboard_run1.json` | ux_keyboard | `iti_erp_test_qa2212zux` | 2026-12-22T23:30:41.409Z | 1 | 47 / 47 |
| `cycle2_ux_reflow_run1.json` | ux_reflow | `iti_erp_test_qa2212zuxdev` | 2026-12-22T22:31:39.517Z | 1 | 115 / 115 |
| `cycle2_ux_browsers_run1.json` | ux_browsers | `iti_erp_test_qa2212zuxb` | 2026-12-22T23:04:08.040Z | 1 | 49 / 49 |
| `cycle2_ux_performance_run1.json` | ux_performance | `iti_erp_test_qa2212zup` | 2026-12-22T23:27:31.143Z | 1 | 13 / 13 |
| **Total** |  |  |  | **74 unique** | **412 / 412** |

### Module coverage (Cycle 2 remaining scope)

| Module | Executed Pass | Remaining |
|---|---:|---:|
| Academic intake, batch & course year | 10 | 0 |
| Admission & enrollment | 11 | 0 |
| Authentication & access | 2 | 0 |
| Certificate / NTC tracking | 2 | 0 |
| DET / SIDH tracking | 5 | 0 |
| Examination | 4 | 0 |
| Fee management | 11 | 0 |
| Institute & core masters | 12 | 0 |
| Operations, backup & recovery | 3 | 0 |
| Registers, reports & audit | 2 | 0 |
| Security & privacy | 3 | 0 |
| Student portal | 5 | 0 |
| Usability, accessibility & NFR | 4 | 0 |
| **Total** | **74** | **0** |

Per-case evidence is in the nine probe JSON files in this folder; the integrated per-case outcome extract is `Cycle2_Case_Outcomes_2026-12-23.csv`, and the cumulative workbook is `ITI_ERP_Execution_Record_Cycle2_2026-12-23.xlsx`.

## 3. Probe corrections and candidate fixes validated

Every assertion in the final evidence files passed. The defects found by the UX cases are in section 4. During integration two probe-fixture issues in the ACA/ADM probe were corrected and the complete suite was rerun from a fresh clone:

- **ADM-031:** the check compared an unescaped `&` against HTML where `&` is escaped as `&amp;`; the probe now compares decoded HTML text. All nine sections and print values were present.
- **ADM-036:** the "eligible different program" fixture created a second admission in the Electrician batch, whose trade requires Science and Mathematics marks; the fixture now supplies the required subject marks. The API correctly returned `422 SUBJECT_MARKS_REQUIRED` before the fixture fix.

The earlier incomplete 30-check ACA-only file was retired and replaced by `cycle2_acad_adm_run2.json` (21 cases / 41 checks).

Earlier QA code fixes validated by these probes:

- **ADM-004:** malformed mobile numbers return a field-specific `422` (`mobile_number`) with no record created.
- **SIDH-011:** adding an email after DET upload / PRN lock returns `409 OFFICIAL_ADMISSION_LOCKED`.
- **CERT-009:** future certificate issue dates return `422 CERTIFICATE_DATE_INVALID`; equal/later valid dates and ordering rules passed.

## 4. Usability, browser and performance cases

Each case ran on its own fresh clone behind a private Apache (production build and API on one origin); the XAMPP configuration was not changed.

| Case | Result | Evidence |
|---|---|---|
| UX-001 keyboard only | Pass, 47/47 | Sign-in, admission, approval, payment and exam entry with key presses only (1635 presses); focus visible, in order, never trapped, given back after closing and after errors; skip link and landmarks. |
| UX-003 small screens and zoom | Pass, 115/115 | 320 and 400 CSS px, tablet 768 x 1024 and 200% zoom (measured as a 683 x 384 CSS px viewport at scale 2). |
| UX-005 browsers | Pass, 49/49 | Extra: older Chromium already on this computer 151.0.7922.34; Edge (installed) 159.0.4402.78; Chrome (installed), tablet 768 x 1024 with touch 159.0.8154.108; Chrome (installed) 159.0.8154.108. |
| UX-006 performance | Pass, 13/13 | Limits fixed before measuring: API P95 under 1 s, critical page ready under 3 s (P95), 20 users for 15 minutes without 5xx, deadlock, timeout or data corruption. |

**Not covered, stated as limits of this evidence:** Previous stable major of branded Chrome and Edge: not installed on this computer and not downloaded. Firefox and Safari: not supported and not tested. A physical tablet: the tablet run is a Chrome viewport with touch. The installed browsers ran in headless mode with an empty profile. No screen reader was used. The "show password" eye icon of the sign-in page is not a Tab stop. UX-006 ran on one local computer (Intel(R) Core(TM) i5-1035G1 CPU @ 1.00GHz, 8 threads, 8 GB RAM, Windows 10 Home Single Language) that also carried the load generator, without network delay: it is not a measurement of the live hosting.

### UX-006 measurements

8223 requests in 15.05 minutes (9.1 per second), 0 errors (0%), 0 deadlocks, 0 lock timeouts. Saved during the load: 684 admission, 59 approval, 582 payment, 307 result; every one was found exactly once in the database and all integrity queries returned 0.

| API path (ms) | One user P50 / P95 / P99 | 20 users P50 / P95 / P99 |
|---|---|---|
| admission list | 180 / 221 / 227 | 218 / 329 / 403 |
| admission search | 122 / 156 / 174 | 173 / 258 / 340 |
| admission detail | 105 / 131 / 140 | 123 / 174 / 215 |
| fee-account list | 121 / 154 / 173 | 166 / 255 / 311 |
| fee-account detail | 118 / 155 / 161 | 156 / 233 / 335 |
| receipt list | 114 / 142 / 162 | 160 / 232 / 324 |
| enrollment list | 139 / 163 / 177 | 192 / 292 / 356 |
| exam records | 130 / 161 / 165 | 195 / 271 / 340 |
| batch list | 115 / 153 / 162 | 157 / 229 / 305 |
| dashboard | 146 / 180 / 202 | 214 / 313 / 448 |
| admission save | 114 / 131 / 161 | 155 / 227 / 335 |
| approval | 108 / 142 / 146 | 137 / 215 / 308 |
| payment UPI | 104 / 150 / 179 | 154 / 240 / 313 |
| payment cash | 114 / 138 / 161 | 157 / 225 / 305 |
| result entry | 97 / 135 / 149 | 130 / 185 / 212 |

| Page ready (ms) | One user P50 / P95 / P99 | During the load P50 / P95 |
|---|---|---|
| Overview | 672 / 773 / 822 | 910 / 1194 |
| Admission register | 1086 / 1166 / 1265 | 1226 / 1662 |
| Admission review | 982 / 1117 / 1133 | 1146 / 1601 |
| Enrollment register | 1054 / 1167 / 1300 | 1306 / 1717 |
| Fee accounts | 901 / 1017 / 1034 | 1041 / 1481 |
| Receipt register | 1067 / 1398 / 1401 | 1298 / 1765 |
| Exam register | 1034 / 1316 / 1344 | 1203 / 1503 |
| Admission details dialog | 243 / 359 / 491 | - |

The first full run failed: 9 of 8,254 requests answered 500 because of 9 deadlocks (QA-C2-011). The figures here are from the complete repeat after the fix, with unchanged limits. An earlier start was stopped because one Overview opening did not become ready within 30 s; the server had answered it in 0.2 s, the cause was not found, it did not recur in 119 further openings or in the later full runs, and the probe now records such an opening as a failure.

**Bottlenecks to know:**

- Sign-ins from one address are checked one after the other (563 ms each here) and wait at most 5 s. With 8 sign-ins at the same moment 8 succeeded; with 20 at the same moment 11 succeeded and 9 got "Too many login attempts" although no password was wrong. This is the present password-guessing protection and was not changed; a class signing in together from one institute connection would meet it.
- The enrollment and exam-record lists answer with every record of the institute in one response.

### Product defects found and fixed

QA-C2-001 to 010 were fixed in `482c9a7` (frontend), QA-C2-011 in `df837e4` (backend numbering); all were retested. Before the fixes the keyboard probe passed 32/43, the small-screen probe 98/115 and the performance probe 11/13 (`cycle2_ux_keyboard_before.json`, `cycle2_ux_reflow_before.json`, `cycle2_ux_performance_before.json`).

| Defect | Case | Problem | Severity / priority | Before and after |
|---|---|---|---|---|
| QA-C2-001 | UX-001 | No skip link: the keyboard had to pass the whole side menu on every page | S4 / P3 | Before: first Tab stop was the menu. After: first Tab stop is a visible 'Skip to main content' link and Enter moves the focus into the page. |
| QA-C2-002 | UX-001 | Keyboard focus was lost after 'Close without saving' on a long form | S3 / P2 | Before: focus on BODY. After: focus on 'New admission'. |
| QA-C2-003 | UX-001 | Keyboard focus was lost when a form opened from a list row was cancelled or saved | S3 / P2 | Before: focus on BODY because the list is loaded again and its buttons are replaced. After: focus on the same place in the same row, also when the server is slow. |
| QA-C2-004 | UX-001 | Keyboard focus was lost when the server refused a save | S3 / P2 | Before: focus on BODY because the busy save button is switched off. After: the message in the form has the focus and is in view. |
| QA-C2-005 | UX-001 | A focused control could stand hidden under the fixed top bar | S4 / P3 | Before: 'Refresh' was under the top bar. After: the page scrolls so that the control stands below the bar. |
| QA-C2-006 | UX-003 | Exam form: the marks fields overlapped each other on tablet and desktop widths | S3 / P2 | Before: the right part of each marks field was covered by the next field. After: every field keeps to its own column and the paper names have more room. |
| QA-C2-007 | UX-003 | Registers: the fixed Actions column covered most of the table on phones and tablets | S3 / P2 | Before: only a strip of 50-110 px was left beside Actions, so names and numbers could not be read. After: below 992 px Actions scrolls with the other columns. |
| QA-C2-008 | UX-003 | Admission form: a long button made the form wider than a phone screen | S4 / P3 | Before: 'Add higher qualification (optional)' and the error summary were cut at the right edge. After: the button text wraps and the form fits. |
| QA-C2-009 | UX-001 | A searched list could show all records although the search box still held the search text | S3 / P2 | Before: with the whole-list answer arriving last, 6 fee accounts were shown under the search 'Payment Ready Trainee' and the focus was lost. After: only the searched trainee, focus back on the row's button, in both answer orders. |
| QA-C2-010 | UX-001 | Payment form: posting before the charges had loaded showed a false error | S3 / P2 | Before: 'The amount is more than the outstanding charges' although the balance was higher, and the message stayed after the charges had loaded. After: saving waits for the charges and the payment is posted once. |
| QA-C2-011 | UX-006 | Payments, results and approvals sometimes failed with a server error while an admission was being saved | S2 / P1 | Before: 9 of 8,254 requests answered 500, each from a deadlock (9 deadlocks); nothing was saved wrongly. In a writes-only stress test 189 deadlocks in 37 seconds. After: 0 deadlocks in the same stress test and in the repeated 15-minute load. Cause: finding the next number locked every record of the institute. |

### Regression on fresh disposable databases

API suite 500/500, authentication security 42/42, permission policy 210/210, student role 102/102, outbox worker 19/19, browser UI suite 32/32, admission client 140/140; production build and `node --check` / `php -l` of the changed files clean.

Control status after Cycle 2: **33 Met, 0 Partial.** RC-23 was closed by UX-006; RC-32 by UX-001, UX-003, UX-005 and UX-006. The machine-readable matrix is `remaining-scope-and-control-gaps.json`; the Cycle 1 74-case snapshot is preserved as `Cycle1_Remaining_Scope_and_Control_Gaps.json`.

## 5. Decision and next steps

- **Cycle 2 evidence status:** complete, 74 of 74 cases Pass; no open Cycle 2 defect.
- **Production status:** **NOT APPROVED**. A complete test cycle does not authorise production.
- **Open for people, not for tests:** acknowledgement of the delegated browser matrix and performance limits, QA/Product closure of the defects, the production operational rehearsal, the production-master pre-check, and the separate production Go/No-Go.

## 6. Re-run and rebuild commands

- Run individual Cycle 2 probe runners in `docs/qa/_source/` (`cycle2_acad_adm_run.ps1`, `cycle2_core_run.ps1`, `cycle2_exam_run.ps1`, `cycle2_fees_run.ps1`, `cycle2_student_ops_run.ps1`); each resets its disposable `iti_erp_test_qa2212z*` clone from `.qa_work/base-z.sql` when present and writes to `ITI_ERP_QA_v1.0/execution_evidence/`.
- UX probes: `powershell -File docs/qa/_source/cycle2_ux_run.ps1 -Case keyboard|reflow|browsers|performance` (one at a time; the performance case needs the computer to itself for about 25 minutes).
- Rebuild the cumulative workbook, outcome CSV and gap matrix after evidence changes: `python docs/qa/_source/apply_cycle2_results.py` (requires `openpyxl`; reads the Cycle 1 workbook and archived Cycle 1 gap snapshot, never modifies the baseline).
- Safety: only synthetic records; never point these scripts at production or use real trainee/Aadhaar data.
