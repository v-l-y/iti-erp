# Examination and Certification - Blueprint

## Scope
Institute-scoped recording of student CTS exam outcomes, supplementary attempts, and final certificate issue status. The schema defines exam-attempt, subject-result and certificate tables; their presence in the schema is not evidence that every database is upgraded. The APIs are implemented against these definitions and need local runtime verification before release.

## Core policy
- Attach exam records only to a SIDH-confirmed `ACTIVE` enrollment (PRN present) with an institute-approved admission. This preserves institute scope and the admission identity without duplicating student, batch, or trade data; provisional, withdrawn and cancelled enrollments cannot take exams.
- Store each main or supplementary attempt as a new record. Never replace a failed or absent result with a later attempt's result.
- Record paper/subject outcomes so failed papers can be identified for supplementary attempts. Store the subject name as it appeared for that attempt.
- Record only declared outcomes: `PASS`, `FAIL` or `ABSENT`, with the result declaration date. `PENDING` remains in the schema for older rows only; new attempts and corrections cannot use it. `SUPPLEMENTARY` describes the attempt type, not an outcome.
- Every attempt has its AITT exam date, after the course year's training end date; a supplementary attempt follows the previous result's declaration date. The declaration date cannot precede the exam date or be in the future, and the certificate issue date cannot precede the latest declaration (see the master blueprint's Regulatory rules for sources).
- Keep certificate issue status separate from exam results. Certificate eligibility is derived from the required course-year outcomes and must be enforced by the authorized workflow.
- A certificate marked `ISSUED` must have a non-blank certificate number, issue date and issuing user. `NOT_ISSUED` must not carry those issue details.
- Keep all records institute-scoped. `recorded_by` identifies who created the certificate record; `issued_by` identifies who confirmed issuance.

## Examination tables
These tables are present in the consolidated `schema.sql` (the schema section still carries the historical "proposed design" label; the definitions are implemented). Their presence does not prove every existing database has been upgraded.
- `student_exam_attempts`: one row per enrollment, course year and attempt number; records main/supplementary type and the published overall status.
- `student_exam_subject_results`: paper/subject result details for an attempt; supports identification of failed papers and supplementary follow-up.
- `student_certificates`: one CTS final certificate status per enrollment, including issue details when issued.

## Validation rules
- Attempt numbers are unique within an enrollment and course year. Attempt 1 must be MAIN; later attempts must be SUPPLEMENTARY. Enforce prior-attempt eligibility in the workflow.
- A main attempt must record the CTS assessment subjects: Trade Practical, Formative Assessment, Trade Theory, Employability Skills. Workshop Calculation and Science and Engineering Drawing are optional: DGT examines them inside the Trade Theory paper, and only earlier admission years had them as separate papers. The exam date cannot be before the admission date. Subject names are compared without case, spacing or `&` / `and` differences.
- Overall attempt status must agree with the recorded subject outcomes. Enforce this in the workflow because a SQL row constraint cannot validate an aggregate across child rows.
- Course Year 2 is valid only for a two-year trade. Course-year eligibility is checked against the linked ITSU trade duration.
- Certificate issuance requires all required course-year outcomes to be passed and authorized review. The DDL requires a non-blank number, issue date and `issued_by`; workflow/API checks eligibility.
- Do not add a separate student-result status field to `students` or `enrollments`; it would duplicate attempt history and become stale.

## Result correction
Correct only the latest attempt for an active or completed enrollment, and only before a CTS certificate is issued. A correction requires a reason, recalculates the overall outcome from all subject results, and stores before/after snapshots with the actor. Earlier attempts and subject names remain unchanged. If a correction makes a completed enrollment's latest attempt fail or absent, the enrollment is reopened as ACTIVE so the corrected outcome can be resolved or a supplementary recorded; a passing correction leaves it COMPLETED.

## Dependencies and status
Depends on admissions/enrollments, the batch Course Year plan (with training dates), and CTS trade duration. Pass marks (60% Trade Practical and Formative Assessment, 33% others), the 80% attendance rule and the AITT timing are enforced from the sources listed in the master blueprint. Official exam identifiers and certificate authority-specific fields are **OPEN** and need an approved source before adding them (`docs/OPEN_DECISIONS.md`).
