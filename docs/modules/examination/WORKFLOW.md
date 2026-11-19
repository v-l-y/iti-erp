# Examination and Certification - Workflow

This is the governing design workflow. Initial exam-attempt, subject-result and certificate record/issue APIs are implemented.

1. Select an approved enrollment in the active institute and its planned Course Year.
2. Select the applicable Course Year and create a MAIN attempt with its exam date and subject/paper results.
3. Record the official overall attempt outcome and result declaration date. Keep pending results without a declaration date.
4. If papers are failed or absent, retain those results and create a new SUPPLEMENTARY attempt when the student takes it. Include every paper still failed or absent from the previous attempt, record each once, and retain the new outcomes as a separate attempt.
5. Repeat supplementary attempts as needed without changing previous attempts. Determine course completion from the required course-year outcomes.
6. Record the CTS final certificate as NOT_ISSUED until authorized issuance is confirmed. On issue, record a non-blank certificate number, issue date and issuing user (`issued_by`); `recorded_by` remains the user who created the certificate record.

## Failure and control paths
- Reject an attempt for an enrollment from another institute or one without an approved admission.
- Reject an invalid Course Year for the linked CTS trade duration.
- Do not replace prior attempt or subject outcomes when correcting a result; preserve the change history through the authorized correction process before certification work is implemented.
- Do not mark a certificate ISSUED without its non-blank number, date and issuing user, or allow issuance when required course-year results are not passed.
- Do not issue a certificate for a withdrawn or cancelled enrollment.
- Restrict entry and correction of results and certificate status to explicitly authorized institute roles.

## Open design inputs
The approved passing thresholds, official exam identifiers/terminology, result correction history requirements, and any authority-required certificate fields must be confirmed before implementing runtime behavior.

