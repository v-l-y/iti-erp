# Admission - Blueprint

## Scope
Institute-owned CTS admission capture, verification, decision and enrollment linkage. Protected admission forms are connected to the API; `/ui` remains a local preview. Shared `academic_intakes`, institute `batches`, `students`, `admissions` and `enrollments` are defined in `schema.sql`; fee accounts reference enrollments. This DDL is not a migration.

## Core policy
- Every batch belongs to an institute, an ITSU, and one compatible Academic Intake. Original admission batch and intake are retained.
- One-year and six-month trades have Course Year 1 only. Two-year trades have Course Years 1 and 2.
- Six-month trades: BATCH_I or BATCH_II. One-/two-year trades: REGULAR.
- Course Year 1 follows its Academic Intake; Course Year 2 belongs to the next applicable intake when known.
- The institute records training start and expected completion dates for each batch Course Year. A future year may remain PLANNED with NULL dates until the institute has those dates. The ERP does not administer or publish DGT calendars.
- Confirm Trade Unit affiliation with its order number. Register an active ITSU backed by an active affiliated Trade Unit, CTS trade and shift. No separate unit-shift approval step is used. Batch admission capacity is derived from the linked CTS unit strength. No duplicate seat-entry screen or instructor/IPRN eligibility is required. Admission capture and approval enforce capacity under a batch lock. Batches > Seat Availability shows intake/trade filters, unit/shift counts, pending applications and admission eligibility reasons.
- Reject future admission dates and dates before a known intake opening. Calendar cutoff dates are informational and do not block admission creation, correction or approval. Supporting references are optional.
- The 9 October 2026 DGT extension states a 15 October final cutoff for Session 2026-27 generally, while the CTS calendar publishes a separate 18 January 2027 Batch-II cutoff. Confirm the order's applicability to Batch II before changing that intake; the service uses pattern-specific intake dates and does not hard-code this interpretation.
- Track the observed Bihar DET/SIDH status separately from the local admission decision. An authorized reviewer records `SENT_BACK`, `MIGRATED`, or `SIDH_VERIFIED`, the portal reference, and the official PRN for verification. Older approvals retain their enrollment and PRN and start with portal tracking `NOT_TRACKED`. [Bihar DET migration letter](https://det.bihar.gov.in/assets/letter/letter4.pdf)
- Keep append-only portal observations and historical resubmission snapshots. Local edits are limited to pending or returned applications whose observed state is `NOT_TRACKED` or `SENT_BACK` and that have no PRN. The last observed portal state is retained until staff record a new observation. Migrated or verified record corrections go through the official process. The local edit workflow preserves PRNs and blocks changes to a trainee profile linked to another admission.
- Institute approval checks trainee eligibility and capacity while locking the batch, then creates an enrollment atomically. Pending applications leave capacity available. Approved admissions continue to count after withdrawal or cancellation of the enrollment, pending any future policy for reusing seats.
- The CTS-2026 calendar describes 23 SIDH portal data fields, while Annexure I enumerates 22. The field mapping discrepancy is unresolved. Do not claim upload compatibility or alter the schema to guess the missing field; confirm the SIDH mapping with DGT/State before export. Mobile number and email are globally unique within this shared ERP database. A signed undertaking that the trainee has no active CTS admission elsewhere is required.
- For CTS 2025, use session code `82025`. The trainee must be older than 14 on 1 September 2025. Check the session code and date of birth on capture, correction and approval. [DGT CTS 2025 verification schedule and annexures](https://www.dgt.gov.in/sites/default/files/2026-01/Revised-Trainee-Verification-Schedule-for-CTS-2025-withannexures.pdf)
- For CTS Session 2026, use DGT session code `82026`; the trainee must be older than 14 on 17 August 2026. Admission cutoff dates are kept as calendar reference only.
- The form checks general field formats and the session age rule, but does not validate trade-specific entry qualifications against the applicable CTS trade curriculum. Resolve the exact qualification from each trade's official source before claiming trade eligibility.
- Optional APAAR ID is an extension beyond the 22 upload fields; obtain required trainee/guardian consent before creation or use, and do not make admission verification depend on it.

## Current DDL and pending records
- Present: `academic_intakes`, ITSU-linked `batches`, `batch_course_years` with institute-managed training dates, date-change history, institute-scoped `students`, `admissions` with DGT 2026 upload fields and post-verification PRN, admission review history, and one enrollment row per admission. Fee accounts reference the enrollment.
- Institute MIS code, trade, shift and unit are resolved through institute/batch/ITSU relationships rather than duplicated in `admissions`.
- Each ITSU stores whether its approved affiliation is under DST. The dual-mode admission answer must match this value; enforce the cross-record rule in admission workflow/API.
- Pending: cross-institute identity matching remains open; admission, course-year plan/date-history, and enrollment status endpoints are connected. Ended enrollments retain their end status, date, actor and reason.

## Validation and safety
No cross-institute references; no duplicate active enrollment for the same intended program; immutable origin batch/year after approval; explicit rejected/withdrawn/cancelled histories; permissions for review/approval; official data minimization, access limits and audit retention.

## Dependencies
Authentication for authorization; core institute/ITSU/trade masters; governing calendar publication; approved enrollment before Fee Management account opening.


## Source-list imports and unpublished opening dates
Capture incomplete historical lists in `admission_import_rows`; retain the original transcription and source reference separately from corrections. Missing details are not filled with defaults or fabricated contacts, SRNs, dates or portal status. Completion requires human source review and the normal admission/approval checks; source imports alone do not reserve seats. Require an actual admission date; supporting evidence is optional. Validate known opening dates and future-date restrictions. A source photo is not evidence of current institute affiliation, a 2026 NIMI seat allocation or SIDH verification.
