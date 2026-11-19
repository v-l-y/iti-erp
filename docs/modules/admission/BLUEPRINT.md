# Admission - Blueprint

## Scope
Institute-owned CTS admission capture, verification, decision and enrollment linkage. Protected admission forms are connected to the API; `/ui` remains a local preview. Proposed `academic_years`, `batches`, `students`, `admissions` and `enrollments` tables are present in `schema.sql`; fee accounts reference enrollments. This DDL is not a migration.

## Core policy
- Common Academic Year across all institutes.
- Every batch belongs to an institute and an ITSU. Original admission batch and its admission Academic Year are permanently retained.
- One-year and six-month trades have Course Year 1 only. Two-year trades have Course Years 1 and 2.
- Six-month trades: BATCH_I or BATCH_II. One-/two-year trades: REGULAR.
- Course Year 1 belongs to admission Academic Year; Course Year 2 belongs to the next applicable Academic Year.
- The institute records training start and expected completion dates for each batch Course Year. A future year may remain PLANNED with NULL dates until the institute has those dates. The ERP does not administer or publish DGT calendars.
- Do not introduce a Final Seat Matrix prerequisite. Admission follows an authorized ITSU-linked batch.
- The DGT CTS-2026 State Upload checklist has 22 fields; all are required except UID/Aadhaar. Mobile number and email must be unique per trainee. Treat the checklist as the DGT upload contract, not proof that every State uses an identical applicant-facing form. Session-specific values and date rules must come from the applicable DGT calendar.
- Optional APAAR ID is an extension beyond the 22 upload fields; obtain required trainee/guardian consent before creation or use, and do not make admission verification depend on it.

## Current DDL and pending records
- Present: `academic_years`, ITSU-linked `batches`, `batch_course_years` with institute-managed training dates, date-change history, institute-scoped `students`, `admissions` with DGT 2026 upload fields and post-verification PRN, admission review history, and one enrollment row per admission. Fee accounts reference the enrollment.
- Institute MIS code, trade, shift and unit are resolved through institute/batch/ITSU relationships rather than duplicated in `admissions`.
- Each ITSU stores whether its approved affiliation is under DST. The dual-mode admission answer must match this value; enforce the cross-record rule in admission workflow/API.
- Pending: cross-institute identity matching remains open; admission, course-year plan/date-history, and enrollment status endpoints are connected. Ended enrollments retain their end status, date, actor and reason.

## Validation and safety
No cross-institute references; no duplicate active enrollment for the same intended program; immutable origin batch/year after approval; explicit rejected/withdrawn/cancelled histories; permissions for review/approval; official data minimization, access limits and audit retention.

## Dependencies
Authentication for authorization; core institute/ITSU/trade masters; governing calendar publication; approved enrollment before Fee Management account opening.

