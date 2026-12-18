# Admission Form - Phase 2 Implementation Checklist

Status: **implemented (4 December 2026)**, except ADM-11 and ADM-13 (left for a later phase).
Scope: Section 5 (Educational Qualification), Section 6 undertaking, Section 8 document checklist, and the
backend eligibility checks they feed. The nine-section form structure is kept.

## 1. Decisions taken (owner instruction "fix as per the implementation sequence", 4 December 2026)

| # | Decision |
|---|----------|
| D1 | A Science-and-Mathematics qualification record carries Mathematics and Science as Passed / Not passed, from the marksheet. The form asks for them only when the batch's CTS trade has `entry_subject_rule = SCIENCE_MATHEMATICS`. Supersedes the 3 December rule (certificate check only). |
| D2 | The printed checklist asks for the signed APAAR consent form whenever an APAAR ID is given. |
| D3 | A roll number may be left blank only with the reason the certificate has none (`roll_number_absent_reason`, up to 200 characters). |
| D4 | The highest qualification must be one of the records. 12th and Diploma keep one rank for ordering only; a Diploma counts for a 12th-entry trade only when recorded as an equivalent qualification. Trade entry levels stay 8th / 10th / 12th. |
| D5 | Undertaking points: no active admission in another CTS course or ITI (none hidden); documents genuine; details correct; institute and CTS/DGT rules accepted. One stored flag (signed undertaking on file), as before. |

## 2. Checklist

| ID | Change | Priority | Status | Where |
|----|--------|----------|--------|-------|
| ADM-01 | Highest qualification equals the highest recorded qualification | P1 | Superseded 12 December 2026: highest qualification is optional; left blank, the highest recorded qualification is saved. `HIGHEST_QUALIFICATION_NOT_RECORDED` is retired; only `QUALIFICATION_ABOVE_HIGHEST` remains. | API `validateQualifications()`; form `qualificationError()` |
| ADM-02 | Mathematics result per qualification record | P1 | Done: `student_qualifications.mathematics_passed` | schema, API, form, view, print |
| ADM-03 | Science result per qualification record | P1 | Done: `student_qualifications.science_passed` | as ADM-02 |
| ADM-04 | Subject requirement from the CTS Trade Master | P1 | Done: fields shown and enforced only for `SCIENCE_MATHEMATICS` trades; `SUBJECT_RESULT_REQUIRED` / `TRADE_SUBJECTS_NOT_MET` on capture, correction and approval | API `requireTradeEntry()` |
| ADM-05 | 12th and Diploma not interchangeable | P2 | Done: Diploma for a 12th-entry trade only as an equivalent qualification | API `requireTradeEntry()`; form `eligibilityError()` |
| ADM-06 | Roll-number exception | P2 | Done: `roll_number` nullable with `roll_number_absent_reason`; DB check keeps exactly one of them | schema, API, form |
| ADM-07 | Qualification change history | P1 | Already in place; the new fields are included in the before/after values | `saveQualifications()` |
| ADM-08 | Clear error when the eligibility record is removed or changed | P1 | Already in place (server and form) | - |
| ADM-09 | Undertaking states its points | P1 | Done: points listed on the form and printed under Section 6 | `UNDERTAKING_POINTS` in `admissionPrint.js` |
| ADM-10 | Signed APAAR consent form in the print checklist | P2 | Done | `requiredDocuments()` |
| ADM-11 | Original-certificate verification for every applicant | P1 | **Not done.** The Principal check is recorded for equivalent qualifications (any trade) and same-sector vocational subjects (Science-and-Mathematics trades) | later phase |
| ADM-12 | Qualification table on mobile | P2 | Done: each cell shows its column name on narrow screens | `RecordFormDialog.vue`, `styles.css` |
| ADM-13 | Future-session age cut-off from calendar configuration | P3 | **Not done** | later phase |

## 3. Trade eligibility (backend decides; the form mirrors it)

Electrician (syllabus: 10th passed with Science and Mathematics, or with a vocational subject in the same sector, or its equivalent):

| Case | Result |
|------|--------|
| 10th, Science & Maths basis, both passed | Accepted |
| Mathematics or Science not passed | `TRADE_SUBJECTS_NOT_MET` |
| Results not recorded (for example an older pending application) | `SUBJECT_RESULT_REQUIRED` (complete it through Edit admission) |
| Other subjects | `TRADE_SUBJECTS_NOT_MET` |
| 8th only | `TRADE_QUALIFICATION_NOT_MET` |
| Same-sector vocational | Accepted; approval needs the Principal's certificate check |
| Equivalent qualification | Accepted; approval needs the Principal's certificate check |
| Minimum / maximum age | Trade master (`TRADE_MINIMUM_AGE_NOT_MET`, `TRADE_MAXIMUM_AGE_EXCEEDED`) |

## 4. Database

- `student_qualifications`: `roll_number` nullable; new `roll_number_absent_reason`, `mathematics_passed`, `science_passed`;
  checks `chk_student_qualification_roll` and `chk_student_qualification_subjects`. No new table.
- Existing databases: `php backend/bin/upgrade-admission-qualification-evidence.php --database=<name>` (preview), then `--apply`
  after a backup. It lists pending applications that need the Mathematics/Science result. `schema-upgrade-check.php` reports it.
- Existing rows keep their values; their Mathematics/Science result stays NULL (not recorded). Approved admissions are not affected.

## 5. Verification (4 December 2026, local MariaDB 10.11 test database)

- API, 34/34: every case in section 3; highest-qualification mismatch, record above highest, duplicate level; Diploma rejected
  and accepted as equivalent; marks omitted; obtained above total; roll number with and without reason; under-age; missing
  undertaking; stored values and detail; Principal check for vocational, equivalent and Diploma-as-equivalent; a correction
  to Mathematics not passed refused; history keeps Mathematics/Science before and after; an older pending application without
  results cannot be approved.
- Browser, 13/13: Mathematics/Science asked for Electrician and not for a trade without a subject rule; roll-number reason
  shown only when the roll number is blank; undertaking points shown; APAAR consent form listed; Mathematics-not-passed and
  highest-qualification errors shown; mobile column names; printed undertaking, APAAR item and results; no console errors.
- Upgrade script on the previous schema produces the same `student_qualifications` definition as `schema.sql`.
- Not run: the full earlier API/browser suites (not kept in the repository) and the permission-policy suite; permission
  rules were not changed.
