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
- Reject future admission dates, dates before a known intake opening and dates after the intake's effective closing date (`INVALID_ADMISSION_DATE`) on creation, correction and approval. DGT CTS calendar 2026 para 2.2: ITIs admit "within the prescribed cut-off date". Extensions are recorded by updating the intake (with history), never per trainee. Supporting references are optional.
- The 9 October 2026 DGT order (File DGT-MIS011/1/2026-O/o DIR (TC) [77713]) extends the closing date that was "initially fixed as 08.08.2026" to 15.10.2026 (final). That original date is the Regular/Batch-I closing date, so the extension is recorded on the REGULAR and BATCH_I intakes only; Batch II keeps its own 18.01.2027 closing date from the calendar.
- Track the observed Bihar DET/SIDH status separately from the local admission decision. An authorized reviewer records `SENT_BACK`, `MIGRATED`, or `SIDH_VERIFIED`, the portal reference, and the official PRN for verification. Older approvals retain their enrollment and PRN and start with portal tracking `NOT_TRACKED`. [Bihar DET migration letter](https://det.bihar.gov.in/assets/letter/letter4.pdf)
- Keep append-only portal observations and historical resubmission snapshots. Local edits are limited to pending or returned applications whose observed state is `NOT_TRACKED` or `SENT_BACK` and that have no PRN. The last observed portal state is retained until staff record a new observation. Migrated or verified record corrections go through the official process. The local edit workflow preserves PRNs and blocks changes to a trainee profile linked to another admission.
- Institute approval checks trainee eligibility and capacity while locking the batch, then creates an enrollment atomically. Pending applications leave capacity available. Approved admissions continue to count after withdrawal or cancellation of the enrollment, pending any future policy for reusing seats.
- The CTS-2026 calendar describes 23 SIDH portal data fields, while Annexure I enumerates 22. The field mapping discrepancy is unresolved. Do not claim upload compatibility or alter the schema to guess the missing field; confirm the SIDH mapping with DGT/State before export. Mobile number and email are globally unique within this shared ERP database. A signed undertaking that the trainee has no active CTS admission elsewhere is required.
- For CTS 2025, use session code `82025`. The trainee must be older than 14 on 1 September 2025. Check the session code and date of birth on capture, correction and approval. [DGT CTS 2025 verification schedule and annexures](https://www.dgt.gov.in/sites/default/files/2026-01/Revised-Trainee-Verification-Schedule-for-CTS-2025-withannexures.pdf)
- For CTS Session 2026, use DGT session code `82026`; the trainee must be older than 14 on 17 August 2026 (calendar Annexure-II rows 16 and 6). Row 17's SIDH upload date range (2026-05-01 to 2026-08-14) is an upload check, not a published admission opening, so the intake opening date stays NULL.
- Trade entry rules (qualification, minimum age, optional maximum age) are master data recorded from each trade's DGT curriculum and enforced on admission (`TRADE_QUALIFICATION_NOT_MET`, `TRADE_MINIMUM_AGE_NOT_MET`, `TRADE_MAXIMUM_AGE_EXCEEDED`). The subject condition (for example Science and Mathematics) is verified by staff from the certificate, because the admission form holds only the 22 SIDH fields (3 December 2026).
- A mobile number, email, Aadhaar number or SRN already used by another trainee is refused with `MOBILE_IN_USE`, `EMAIL_IN_USE`, `UID_IN_USE` or `SRN_IN_USE` (calendar paras 6.1(b), 6.2(b)). SIDH gives each trainee a login tied to their own mobile number and email, so they are unique across this ERP database (not only per institute), email is mandatory (Annexure-II: all fields except Aadhaar), and a guardian's shared mobile cannot be used for two trainees.
- Mobile numbers are 10 digits without the +91 or 0 prefix (Annexure-II row 2; Indian mobile numbers start with 6-9). Trainee, father/guardian and mother names allow letters A-Z and only the en dash, hyphen, apostrophe and full stop (rows 4, 7, 8).
- The Bihar reservation category (UR, EWS, BC, EBC, RCG, SC, ST) and Bihar permanent-resident answer are recorded beside the SIDH category (owner decision 5 December 2026; BCECEB ITICAT prospectus section 5); see the Master Blueprint regulatory rules. They are not SIDH upload fields. Existing databases: `php backend/bin/upgrade-bihar-reservation.php --database=<name>` (preview, then `--apply` after a backup; additive).
- An Academic Intake's admission closing date cannot be after its training period end (`academic-intake.php` refuses it; `schema-upgrade-check.php` reports existing intakes that break it), so a year typed wrongly (2027-10-15 for 2026-10-15) cannot keep admissions open.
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


## Unpublished opening dates
Missing details are not filled with defaults or fabricated contacts, SRNs, dates or portal status. Require an actual admission date; supporting evidence is optional. Validate known opening dates and future-date restrictions. A source photo is not evidence of current institute affiliation, a 2026 NIMI seat allocation or SIDH verification.
