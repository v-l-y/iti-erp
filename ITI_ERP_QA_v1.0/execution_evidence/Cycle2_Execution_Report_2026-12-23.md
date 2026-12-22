# ITI ERP - QA Cycle 2 Execution Report

**Cycle:** CYC-02 - remaining 74 P1/P2 cases (62 P1 + 12 P2) from the Cycle 1 conditional-closure handoff  
**Date:** 23 December 2026 (Asia/Kolkata)  
**Candidate:** `b362565` baseline + QA working-tree fixes awaiting commit (`AdmissionForm.php`, `AdmissionReview.php`, `ExaminationApi.php`; regression assertions in `frontend/tests/e2e-api.mjs`)  
**Environment:** isolated disposable databases on MariaDB 10.4.32 (port 3307), PHP 8.3.33, separate local QA API processes per group; synthetic data only  
**Prepared by:** QA Cycle 2 (automated probe execution and evidence review)

## 1. Result

**Cycle 2 scope: 70 of 74 cases Pass, 0 Fail, 4 Not Run (UX-001 P1, UX-003 P2, UX-005 P2, UX-006 P2).**

**Cumulative pack: 208 Pass / 0 Fail / 4 Not Run out of 212 cases (P0 115/115, P1 81/82, P2 12/15). Controls: 31/33 fully Met, 2 Partial (RC-23, RC-32).**

**Production Go/No-Go remains NOT APPROVED.** Cycle 2 has no production sign-off; the Cycle 1 user-supplied conditional approvals covered Cycle 1 closure only. The four remaining UX cases, any required sign-off, and the production pre-production rehearsal/master pre-check still need closure before a separate production decision.

## 2. Evidence executed

All checks reported below passed directly from the probe evidence; no case was inferred Pass from its title. Every probe ran against a disposable clone of the controlled QA baseline with synthetic records.

| Evidence file | Group | Database | Generated (UTC) | Cases | Checks |
|---|---|---|---|---:|---:|
| `cycle2_acad_adm_run2.json` | acad_adm | `iti_erp_test_qa2212zacad` | 2026-12-22T19:43:08.376Z | 21 | 41 / 41 |
| `cycle2_core_run1.json` | core | `iti_erp_test_qa2212zcore` | 2026-12-22T14:57:21.500Z | 14 | 29 / 29 |
| `cycle2_exam_run1.json` | exam_sidh_cert | `iti_erp_test_qa2212zexam` | 2026-12-22T18:07:24.899Z | 11 | 11 / 11 |
| `cycle2_fees_run1.json` | fees | `iti_erp_test_qa2212zfees` | 2026-12-22T14:01:12.605Z | 11 | 92 / 92 |
| `cycle2_student_ops_run1.json` | student_ops | `iti_erp_test_qa2212zstu` | 2026-12-22T16:47:15.872Z | 13 | 15 / 15 |
| **Total** |  |  |  | **70 unique** | **188 / 188** |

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
| Usability, accessibility & NFR | 0 | 4 |
| **Total** | **70** | **4** |

Per-case evidence is in the five probe JSON files in this folder; the integrated per-case outcome extract is `Cycle2_Case_Outcomes_2026-12-23.csv`, and the cumulative workbook is `ITI_ERP_Execution_Record_Cycle2_2026-12-23.xlsx`.

## 3. Probe corrections and candidate fixes validated

No Cycle 2 product defect was opened; every assertion in the final evidence files passed. During integration two probe-fixture issues in the ACA/ADM probe were corrected and the complete suite was rerun from a fresh clone:

- **ADM-031:** the check compared an unescaped `&` against HTML where `&` is escaped as `&amp;`; the probe now compares decoded HTML text. All nine sections and print values were present.
- **ADM-036:** the "eligible different program" fixture created a second admission in the Electrician batch, whose trade requires Science and Mathematics marks; the fixture now supplies the required subject marks. The API correctly returned `422 SUBJECT_MARKS_REQUIRED` before the fixture fix.

The earlier incomplete 30-check ACA-only file was retired and replaced by `cycle2_acad_adm_run2.json` (21 cases / 41 checks).

Earlier QA code fixes validated by these probes:

- **ADM-004:** malformed mobile numbers return a field-specific `422` (`mobile_number`) with no record created.
- **SIDH-011:** adding an email after DET upload / PRN lock returns `409 OFFICIAL_ADMISSION_LOCKED`.
- **CERT-009:** future certificate issue dates return `422 CERTIFICATE_DATE_INVALID`; equal/later valid dates and ordering rules passed.

## 4. Remaining work

Only four remaining cases in the 212-case suite were not executed in Cycle 2:

| Case | Priority | Module | Reason not run |
|---|---|---|---|
| UX-001 | P1 | Usability, accessibility & NFR | Needs manual/automated browser keyboard and visible-focus evidence. |
| UX-003 | P2 | Usability, accessibility & NFR | Needs 200% zoom / narrow viewport reflow evidence. |
| UX-005 | P2 | Usability, accessibility & NFR | Needs the agreed supported browser/device matrix. |
| UX-006 | P2 | Usability, accessibility & NFR | Needs controlled performance/stability measurements against agreed service targets. |

Control status after Cycle 2: **31 Met** (all controls fully covered by passing linked cases), **2 Partial**:

- **RC-23** remains Partial pending **UX-006**.
- **RC-32** remains Partial pending **UX-001, UX-003, UX-005, UX-006**.

The machine-readable current gap matrix is `remaining-scope-and-control-gaps.json`; the Cycle 1 74-case snapshot is preserved as `Cycle1_Remaining_Scope_and_Control_Gaps.json`.

## 5. Decision and next steps

- **Cycle 2 evidence status:** complete for the 70 executed cases; 4 UX cases remain Not Run; no Cycle 2 failures or open defects.
- **Production status:** **NOT APPROVED**. Completion of the remaining UX cases does not itself authorise production; production operational rehearsal, production-master pre-check and the separate production Go/No-Go remain required.
- **Next QA actions:** execute UX-001/003/005/006 on the agreed browser/device and performance baseline; rebuild the cumulative workbook/gap matrix from the new evidence; then re-run exit criteria and issue a separate production decision.

## 6. Re-run and rebuild commands

- Run individual Cycle 2 probe runners in `docs/qa/_source/` (`cycle2_acad_adm_run.ps1`, `cycle2_core_run.ps1`, `cycle2_exam_run.ps1`, `cycle2_fees_run.ps1`, `cycle2_student_ops_run.ps1`); each resets its disposable `iti_erp_test_qa2212z*` clone from `.qa_work/base-z.sql` when present and writes to `ITI_ERP_QA_v1.0/execution_evidence/`.
- Rebuild the cumulative workbook, outcome CSV and gap matrix after evidence changes: `python docs/qa/_source/apply_cycle2_results.py` (requires `openpyxl`; reads the Cycle 1 workbook and archived Cycle 1 gap snapshot, never modifies the baseline).
- Safety: only synthetic records; never point these scripts at production or use real trainee/Aadhaar data.
