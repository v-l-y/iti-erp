# Examination and Certification - Blueprint

## Scope
Institute-scoped recording of student CTS exam outcomes, supplementary attempts, and final certificate issue status. The schema defines exam-attempt, subject-result and certificate tables; their presence in the schema is not evidence that every database is upgraded. The APIs are implemented against these definitions and need local runtime verification before release.

## Core policy
- Attach exam records to the approved `enrollments` row. This preserves institute scope and the admission identity without duplicating student, batch, or trade data.
- Store each main or supplementary attempt as a new record. Never replace a failed or absent result with a later attempt's result.
- Record paper/subject outcomes so failed papers can be identified for supplementary attempts. Store the subject name as it appeared for that attempt.
- Use `PENDING`, `PASS`, `FAIL`, and `ABSENT` for outcome status. `SUPPLEMENTARY` describes the attempt type, not an outcome.
- Keep certificate issue status separate from exam results. Certificate eligibility is derived from the required course-year outcomes and must be enforced by the authorized workflow.
- A certificate marked `ISSUED` must have a non-blank certificate number, issue date and issuing user. `NOT_ISSUED` must not carry those issue details.
- Keep all records institute-scoped. `recorded_by` identifies who created the certificate record; `issued_by` identifies who confirmed issuance.

## Proposed tables
- `student_exam_attempts`: one row per enrollment, course year and attempt number; records main/supplementary type and the published overall status.
- `student_exam_subject_results`: paper/subject result details for an attempt; supports identification of failed papers and supplementary follow-up.
- `student_certificates`: one CTS final certificate status per enrollment, including issue details when issued.

## Validation rules
- Attempt numbers are unique within an enrollment and course year. Attempt 1 must be MAIN; later attempts must be SUPPLEMENTARY. Enforce prior-attempt eligibility in the workflow.
- Overall attempt status must agree with the recorded subject outcomes. Enforce this in the workflow because a SQL row constraint cannot validate an aggregate across child rows.
- Course Year 2 is valid only for a two-year trade. Course-year eligibility is checked against the linked ITSU trade duration.
- Certificate issuance requires all required course-year outcomes to be passed and authorized review. The DDL requires a non-blank number, issue date and `issued_by`; workflow/API checks eligibility.
- Do not add a separate student-result status field to `students` or `enrollments`; it would duplicate attempt history and become stale.

## Result correction
Correct only the latest attempt for an active enrollment and only before a CTS certificate is issued. A correction requires a reason, recalculates the overall outcome from all subject results, and stores before/after snapshots with the actor. Earlier attempts and subject names remain unchanged.

## Dependencies and status
Depends on admissions/enrollments, the batch Course Year plan, and CTS trade duration. The DDL is proposed design only. Exam rules such as passing thresholds, official exam identifiers, and certificate authority-specific fields are not specified here and need an approved source before adding them.

