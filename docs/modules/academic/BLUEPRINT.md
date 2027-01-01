# Batch, Academic Intake and Course Year — Blueprint

## Scope

This module covers the shared CTS calendar references and the institute's academic structure:

- `academic_sessions` — the official DGT session year and session code.
- `academic_intakes` — one intake cycle per session and training pattern.
- `academic_intake_date_history` — append-only calendar amendments.
- `batches` — an institute batch linked to one ITSU and one compatible intake.
- `batch_course_years` — the training plan for each course year.
- `batch_course_year_date_history` — append-only training-date changes.

Admissions, examinations and fees consume these records; they are not defined here.

## Training patterns

| Pattern | Applies to | Duration |
|---|---|---|
| `REGULAR` | One-year and two-year trades | 12 or 24 months |
| `BATCH_I` | Eligible six-month trades, session I | 6 months |
| `BATCH_II` | Eligible six-month trades, session II | 6 months |

A session can have all three patterns; they are distinct intake cycles. A batch's training pattern is derived from its intake, not entered a second time.

## Business rules

### Academic sessions

- `academic_sessions` stores each official `session_year` and `session_code` exactly once.
- Codes are entered from the official source and are never generated from the year.
- The master stores the session's **start year**, not a course-end range. For 2026, the code is 82026 for the academic session. The display helper `courseSession()` shows one-year/six-month candidates as **2026-2027** and a two-year candidate as **2026-2028**, following DGT's AITT/SCAA cohort usage. A two-year trainee's original admission remains in the 2026 session; only Course Year 2 links to the next session's calendar. Do not create a 2026-2028 session row. Sources and the full rule are in [CTS session nomenclature](../../SESSION_NOMENCLATURE.md).
- The trusted CLI `backend/bin/academic-session.php` supports `create`, `list`, `birth-date` and `verification-end-date`; the year and code cannot be edited and nothing is deleted.
- `latest_birth_date` is the SIDH age limit of the session: the cut-off date in the DGT calendar checklist (Annexure-II, row 6) less 14 years. While it is empty, only the trade's minimum age applies. Record it with `birth-date` when the calendar is published; the admission form and the server both read it.
- `verification_end_date` is the last date for SIDH trainee verification fixed for that session by a DGT order; it is NULL until notified and is never carried forward. DGT's order dated 16.12.2026 fixes **2027-01-08** for CTS 2026-27 (the 31.12.2026 extension keeps it unchanged while extending migration/instructor mapping to 04.01.2027). Migration 0036 sets that date for session year 2026; later sessions are set with `verification-end-date <year> <YYYY-MM-DD>`. The API exposes it on `GET /api/institutes/{id}/academic-sessions`, and the Overview warns about approved trainees still awaiting SIDH verification in that session. The warning does not alter enrollment or invent a PRN.
- Institute users read sessions through the API under `institute.view`; HTTP writes are not available.

### Academic intakes

- An intake belongs to one academic session and one training pattern; `(academic_session_id, training_pattern)` is unique.
- Required: effective `admission_end_date`, `training_start_date`, `training_period_end_date` and `source_order_reference`.
- `admission_start_date` is nullable. The DGT calendar may publish a cutoff without a common opening date; the ERP preserves `NULL` and records the actual trainee admission date instead of inventing a global opening.
- Optional `expected_aitt_period` is informational. Actual exam dates belong to the Examination module.
- Status is `PLANNED`, `ACTIVE` or `COMPLETED`. Activation makes the intake selectable for new batches; only active intakes can be used.
- A new intake's admission closing date cannot be after its training period end; `academic-intake.php create` refuses it. A revision of an existing intake with such a closing date is saved with a warning (owner decision, 17 December 2026). `schema-upgrade-check.php` reports existing violations.
- One intake is one course-year calendar: `academic-intake.php` refuses a training period longer than one year (create and update), and `schema-upgrade-check.php` reports existing longer spans.
- Calendar amendments are applied by updating the intake, preserving old/new dates, reason and order reference in `academic_intake_date_history`. An extension is never applied per trainee.
- The trusted CLI is `backend/bin/academic-intake.php` (`list`, `create`, `update`, `status`). Institutes only select intakes; they do not create or amend them.

### Batches

- A batch belongs to one institute, one active ITSU backed by an active, affiliated trade unit, and one compatible `ACTIVE` intake.
- Shift 3 is allowed only for a DST-affiliated ITSU. Creating or activating a batch, and admitting into an active batch, refuses a legacy non-DST shift-3 mapping (`THIRD_SHIFT_DST_ONLY`). DGT Affiliation Norms 2025 is the source; the base-unit cap and MoU rules are not yet enforced.
- Batch creation requires `batch.manage`. A batch created directly as `ACTIVE` requires the Principal's `batch.status`; otherwise it is created `PLANNED` and the Principal activates it.
- The batch code is generated and institute-unique (`BATCH_EXISTS`).
- Lifecycle transitions: `PLANNED -> ACTIVE` or `CANCELLED`; `ACTIVE -> COMPLETED` or `CANCELLED`. No other transition is allowed (`INVALID_BATCH_TRANSITION`).
- A batch cannot be completed or cancelled while it has pending admissions or active enrollments (`BATCH_HAS_OPEN_TRAINEES`).
- Capacity equals the linked CTS trade unit strength. There is no batch-specific seat limit, seat-matrix record or instructor IPRN field.
- A two-year trade's ITSU stays with its batch for both course years; a second batch cannot start on an ITSU whose earlier batch is still training (`ITSU_OCCUPIED`).
- Batches and course years are never deleted; they are completed or cancelled and retained.

### Course years

- One course-year row for a one-year or six-month trade; two for a two-year trade. Rows are created with the batch.
- Course Year 1 links to the batch's original intake for every pattern. Course Year 2 links to the next session's `REGULAR` intake when it exists, otherwise `academic_intake_id` stays `NULL`.
- The original `batches.academic_intake_id` remains the admission intake; a Course Year 2 link never changes it.
- Course-year training dates are institute-effective plans, distinct from the shared intake reference dates. Authorised changes require a reason and write `batch_course_year_date_history`.
- A future year may remain `PLANNED` with `NULL` dates until the institute knows them.
- Activation of a later calendar initializes dates only on untouched `PLANNED` rows with both dates `NULL`, no manual date-change history, and an `ACTIVE`/`PLANNED` batch. It never overwrites institute dates.
- `Course Year 2` is valid only for a two-year trade (`INVALID_TRAINING_PATTERN`, `COURSE_YEAR_NOT_FOUND`).

## API routes

| Method | Path | Permission |
|---|---|---|
| GET | `/api/institutes/{id}/academic-sessions` | `institute.view` |
| GET | `/api/institutes/{id}/academic-intakes` | `institute.view` |
| GET | `/api/institutes/{id}/academic-intake-date-history` | `institute.view` |
| GET/POST | `/api/institutes/{id}/batches` | `institute.view` / `batch.manage` |
| POST | `/api/institutes/{id}/batches/{batchId}/status` | `batch.status` (Principal-only) |
| GET | `/api/institutes/{id}/course-years` | `institute.view` (course-year rows are created with the batch) |
| POST | `/api/institutes/{id}/course-years/{courseYearId}/dates` | `batch.manage` |
| GET | `/api/institutes/{id}/course-year-date-history` | `institute.view` |

## Trusted CLI

```sh
php backend/bin/academic-session.php list
php backend/bin/academic-session.php create <year> <official-session-code>
php backend/bin/academic-session.php birth-date <year> <latest-birth-date>
php backend/bin/academic-session.php verification-end-date <year> <last-SIDH-verification-date YYYY-MM-DD>
php backend/bin/academic-intake.php list
php backend/bin/academic-intake.php create <session> <REGULAR|BATCH_I|BATCH_II> <admission-start|-> <admission-end> <training-start> <training-end> "<official-order-reference>" ["<expected-AITT-period>"]
php backend/bin/academic-intake.php update <id> <admission-start|-> <admission-end> <training-start> <training-end> "<new-order-reference>" "<reason>"
php backend/bin/academic-intake.php status <id> <PLANNED|ACTIVE|COMPLETED> "<reason>"
```

Use only verified DGT calendar dates and official order references. Do not guess dates.

## Failure and control paths

- `INTAKE_NOT_ACTIVE`, `INVALID_TRAINING_PATTERN`, `INVALID_INTAKE_SHIFT` for incompatible intake/ITSU combinations.
- `BATCH_NOT_READY`, `BATCH_NOT_FOUND`, `BATCH_EXISTS` for batch creation and activation.
- `COURSE_YEAR_DATES_REQUIRED`, `COURSE_YEAR_FINALIZED`, `COURSE_YEAR_EXAM_CONFLICT`, `COURSE_YEAR_PLAN_REQUIRED` for course-year dates and exam linkage.
- `ITSU_OCCUPIED` when course-year dates overlap on the same ITSU.

## Open items

- Entry of trainees admitted before the last date (late data entry) is not provided; see `docs/OPEN_DECISIONS.md`.
- The session-code and age cut-offs for sessions other than 2025/2026 use the trade minimum age on the session start date; new official cut-offs must be entered as verified master data, not guessed. The 2026-27 session is closed (final admission date 15.10.2026); no 2027-28 cut-off or seat matrix is loaded until the DGT calendar is notified, and previous-year numbers are never carried forward (project decision 6 December 2026).
