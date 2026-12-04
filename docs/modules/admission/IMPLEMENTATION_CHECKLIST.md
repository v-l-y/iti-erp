# Admission Form - Phase 2 Implementation Readiness Checklist

Status: **planning only (4 December 2026)**. No code, schema or data change is made by this document.
Scope: Section 5 (Educational Qualification), Section 6 undertaking, Section 8 document checklist, and the
backend eligibility checks they feed. The nine-section form structure is kept.

Each item below was checked against the code on branch `main` at commit `494a23a`.

## 1. Owner decisions required before implementation

These items reverse or extend a decision already recorded in `docs/MASTER_BLUEPRINT.md` /
`docs/modules/admission/BLUEPRINT.md`. They must be approved (and the blueprint updated) first.

| # | Decision | Conflicting record | Needed for |
|---|----------|--------------------|------------|
| D1 | Capture Mathematics and Science pass status per qualification record | Admission BLUEPRINT, 3 Dec 2026: "The subject condition (for example Science and Mathematics) is verified by staff from the certificate, because the admission form holds only the 22 SIDH fields." (The form already stores `subject_basis`, so this rule is partly superseded.) | ADM-02, ADM-03 |
| D2 | Require a signed APAAR consent form in the printed checklist when an APAAR ID is given | MASTER_BLUEPRINT second review, 4 Dec 2026: signed APAAR consent form "not changed without an official source or an owner decision". Official DGT source must be cited. | ADM-10 |
| D3 | Allowed roll-number exception (which boards/cases, what is stored instead) | None; new rule. No fabricated value may be stored. | ADM-06 |
| D4 | Highest-qualification ordering between 12th and Diploma (and whether a trade's entry level can be Diploma) | `QUALIFICATION_RANK` gives both rank 3; `cts_trades.entry_qualification_level` allows only 8TH/10TH/12TH. | ADM-01, ADM-05 |
| D5 | Exact undertaking wording | Wording must come from the DGT calendar text (no active CTS admission elsewhere). | ADM-09 |

## 2. Checklist with current state

### 2.1 Educational qualification

| ID | Change | Priority | Current state (verified) | Blocked by |
|----|--------|----------|--------------------------|------------|
| ADM-01 | Highest qualification must equal the highest recorded qualification | P1 | Gap. `validateQualifications()` only refuses a record *above* the declared highest (`QUALIFICATION_ABOVE_HIGHEST`). Highest = 10th with only an 8th record is accepted. | D4 |
| ADM-02 | Mathematics status per qualification record | P1 | Gap. Only `subject_basis` (SCIENCE_MATHEMATICS / VOCATIONAL_SAME_SECTOR / EQUIVALENT / OTHER) is stored. | D1 |
| ADM-03 | Science status per qualification record | P1 | Gap. Same as ADM-02. | D1 |
| ADM-04 | Subject requirement driven by CTS Trade Master | P1 | Present. `cts_trades.entry_subject_rule` (ANY / SCIENCE_MATHEMATICS) drives `TRADE_SUBJECTS_NOT_MET`. Subject fields must show only when the trade's rule needs them. | - |
| ADM-05 | Separate 12th and Diploma classification | P2 | Gap. `QUALIFICATION_RANK['12TH'] = QUALIFICATION_RANK['DIPLOMA'] = 3`. | D4 |
| ADM-06 | Roll-number exception handling | P2 | Gap. Board, roll number and passing year are mandatory for every record. | D3 |
| ADM-07 | Qualification removal/change history | P1 | **Done.** Records are never deleted; additions, corrections, removals and restorations are kept in `student_qualification_history` and shown under View application. Only regression tests are needed. | - |
| ADM-08 | Clear UI error when the eligibility record is removed or changed | P1 | Backend done (`eligibility_qualification` must be one of the saved levels). UI message to be checked in the browser test. | - |

### 2.2 Trade eligibility (backend decides; frontend only mirrors)

Electrician (syllabus: 10th passed with Science and Mathematics, or with a vocational subject in the same sector, or its equivalent):

| Rule | Source | Current state |
|------|--------|---------------|
| Entry level 10th | `entry_qualification_level` | Enforced (`TRADE_QUALIFICATION_NOT_MET`) |
| Mathematics and Science passed | `entry_subject_rule = SCIENCE_MATHEMATICS` | Enforced only through `subject_basis`; per-subject evidence pending D1 |
| Same-sector vocational | `subject_basis` | Accepted; Principal certificate check at approval (`ELIGIBILITY_VERIFICATION_REQUIRED`) |
| Equivalent | `subject_basis` + `equivalence_basis` | Accepted; Principal certificate check at approval |
| Minimum age | `minimum_age_years` | Enforced (`TRADE_MINIMUM_AGE_NOT_MET`) |
| Maximum age | `maximum_age_years` (NULL = none) | Enforced only when set (`TRADE_MAXIMUM_AGE_EXCEEDED`) |

### 2.3 Undertaking and documents

| ID | Change | Priority | Current state |
|----|--------|----------|---------------|
| ADM-09 | Undertaking text names: no undisclosed active CTS admission elsewhere; documents genuine; details correct; institute and CTS rules accepted | P1 | Partial. One Yes/No field "Signed admission undertaking on file"; approval refuses without it (`APPLICATION_INCOMPLETE`). The four points are not stated on the form or print. Blocked by D5. |
| ADM-10 | Signed APAAR consent form in print checklist when APAAR ID given | P2 | Gap in print (`admissionPrint.js` has no APAAR item); consent flag is stored. Blocked by D2. |
| ADM-11 | Original certificate verification by authorized staff | P1 | Partial. Recorded (who/when) only for vocational/equivalent bases. |
| ADM-12 | Mobile layout of the qualification table | P2 | To be checked in the browser test. |
| ADM-13 | Future-session age cut-off from calendar configuration | P3 | 2025/2026 cut-offs are hard-coded calendar dates; other sessions use session start date. |

## 3. Backend and database constraints

- Keep the existing API contract; new fields are optional on read and validated on write.
- Qualification records stay in `student_qualifications`; no new table for subjects unless D1 requires more than two columns.
- `admissions.eligibility_qualification_id` foreign key stays valid; corrections keep releasing and re-linking it as now.
- Any new column ships with an upgrade script under `backend/bin/` (preview, then `--apply` after backup), as earlier changes did. Existing admissions must remain readable without the new values.
- Institute scoping (`institute_id` on every query) and no permanent deletion are kept.
- Principal approval re-runs every eligibility check under the batch lock.

## 4. Mandatory tests

The blueprint cites API and browser test runs, but no test files are present in this repository; their location must be confirmed before Phase E.

| Test | Expected |
|------|----------|
| Electrician, 10th with Science + Maths | Accepted |
| Electrician, Maths not passed | `TRADE_SUBJECTS_NOT_MET` |
| Electrician, Science not passed | `TRADE_SUBJECTS_NOT_MET` |
| Electrician, 8th only | `TRADE_QUALIFICATION_NOT_MET` |
| Same-sector vocational | Accepted; approval needs `eligibility_verified` |
| Equivalent qualification | Accepted; approval needs `eligibility_verified` |
| Highest = 10th, records 8th only | Rejected (new code, ADM-01) |
| Record above declared highest | `QUALIFICATION_ABOVE_HIGHEST` |
| Duplicate level | `DUPLICATE_QUALIFICATION` |
| No marks | Accepted |
| Obtained > total | `VALIDATION_FAILED` |
| Age below trade minimum | `TRADE_MINIMUM_AGE_NOT_MET` |
| Undertaking not recorded | `UNDERTAKING_REQUIRED` on save; `APPLICATION_INCOMPLETE` on approval |
| Trade with `entry_subject_rule = ANY` | Subject fields hidden and not required |
| Existing admission without new fields | Opens, prints and approves as before |
| Non-Principal role approving | Refused (permission) |

## 5. Sequence

1. **A - Decisions:** settle D1-D5; update the blueprints.
2. **B - Trade Master:** confirm `entry_qualification_level` / `entry_subject_rule` for each active trade against its DGT syllabus.
3. **C - Backend:** ADM-01, 02, 03, 05, 06, 09 validation; approval rechecks.
4. **D - Database:** only the columns D1/D3/D4 require, with an upgrade script.
5. **E - UI and print:** Section 5 fields conditional on the trade; undertaking text; APAAR checklist item.
6. **F - Tests:** section 4 table, permissions, mobile view.
7. **G - Final review:** admission to enrollment to fee account flow.

## 6. Acceptance criteria (0 blockers)

No duplicate data storage; no unnecessary new tables; no breaking change to existing admission records;
no bypass of CTS eligibility or Principal approval; no unrelated ERP changes.
