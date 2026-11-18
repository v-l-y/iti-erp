# Admission — Blueprint

## Scope
Institute-owned ITI admission capture, verification, admission decision and enrollment linkage. Design only. Base `academic_years`, `batches`, `batch_course_years`, `students` and `admissions` tables are present in `schema.sql`. The approved Annexure-I field set, application review details, enrollment linkage, DGT calendar binding and admission audit events are still pending.

## Core policy
- Common Academic Year across all institutes.
- Every batch belongs to an institute and an ITSU. Original admission batch and its admission Academic Year are permanently retained.
- One-year and six-month trades have Course Year 1 only. Two-year trades have Course Years 1 and 2.
- Six-month trades: BATCH_I or BATCH_II. One-/two-year trades: REGULAR.
- Course Year 1 belongs to admission Academic Year; Course Year 2 belongs to the next applicable Academic Year.
- Training start and expected completion dates come from the governing DGT training calendar period; future Year 2 may be PLANNED with NULL dates until published data is available.
- Do not introduce a Final Seat Matrix prerequisite. Admission follows an authorized ITSU-linked batch.
- Preserve the approved DGT Annexure-I admission data set (22 official fields), with source-verified exact labels/types before schema freeze. Do not invent regulatory fields.

## Current DDL and pending admission records
- Present: shared `academic_years`; institute/ITSU-linked `batches`; `batch_course_years` with planned/confirmed course-year state and optional training dates; institute-scoped `students`; and base `admissions` records.
- Pending: published `dgt_calendar_periods` and historical versions; exact approved Annexure-I application details; application decision/provenance; enrollment linkage and duplicate-active-enrollment control; admission audit events.

The exact official field inventory remains pending source verification. Do not add guessed regulatory fields.

## Validation and safety
No cross-institute references; no duplicate active enrollment for the same intended program; immutable origin batch/year after approval; explicit rejected/withdrawn/cancelled histories; permissions for review/approval; official data minimization, access limits and audit retention.

## Dependencies
Authentication for authorization; core institute/ITSU/trade masters; governing calendar publication; approved enrollment before Fee Management account opening.
