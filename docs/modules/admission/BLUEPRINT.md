# Admission — Blueprint

## Scope
Institute-owned CTS admission capture, verification, decision and enrollment linkage. The UI remains a local preview. Proposed `academic_years`, `batches`, `students` and `admissions` tables are now present in `schema.sql`; this DDL is not a migration or proof of runtime implementation.

## Core policy
- Common Academic Year across all institutes.
- Every batch belongs to an institute and an ITSU. Original admission batch and its admission Academic Year are permanently retained.
- One-year and six-month trades have Course Year 1 only. Two-year trades have Course Years 1 and 2.
- Six-month trades: BATCH_I or BATCH_II. One-/two-year trades: REGULAR.
- Course Year 1 belongs to admission Academic Year; Course Year 2 belongs to the next applicable Academic Year.
- Training start and expected completion dates come from the governing DGT training calendar period; future Year 2 may be PLANNED with NULL dates until published data is available.
- Do not introduce a Final Seat Matrix prerequisite. Admission follows an authorized ITSU-linked batch.
- The DGT CTS-2026 State Upload checklist has 22 fields; all are required except UID/Aadhaar. Treat it as the DGT upload contract, not proof that every State uses an identical applicant-facing form. Session-specific values and date rules must come from the applicable DGT calendar.

## Planned relational entities (NOT existing in current schema)
- `academic_years`: shared academic-year records.
- `dgt_calendar_periods`: published governing calendar periods and historical versions as required.
- `batches`: institute_id, itsu_id, original admission academic_year_id, batch type, training period/version binding and state.
- `batch_course_years`: batch, year number, relevant academic year, planned/confirmed state, training dates and calendar binding.
- `students`: institute-scoped trainee identity with controlled deduplication and privacy.
- `admission_applications`: institute, student, original batch, admission academic year, source application identifier, decision/status and provenance.
- `admission_application_details`: approved Annexure-I fields (exact field inventory pending official verification).
- `enrollments`: approved admission-to-batch mapping, lifecycle and immutable origin links.
- `admission_audit_events`: status transitions, verifier and timestamp.

Names and relationships are proposals, pending cross-check with published rules and the master schema before adding DDL.

## Validation and safety
No cross-institute references; no duplicate active enrollment for the same intended program; immutable origin batch/year after approval; explicit rejected/withdrawn/cancelled histories; permissions for review/approval; official data minimization, access limits and audit retention.

## Dependencies
Authentication for authorization; core institute/ITSU/trade masters; governing calendar publication; approved enrollment before Fee Management account opening.
