# Examination and Certification - Workflow

This is a design workflow, not a statement of implemented screens or APIs.

1. Select an approved enrollment in the active institute.
2. Select the applicable Course Year and create a MAIN attempt with its exam date and subject/paper results.
3. Record the official overall attempt outcome and result declaration date. Keep pending results without a declaration date.
4. If required papers are failed or absent, retain those results and create a new SUPPLEMENTARY attempt when the student takes it. Record its subject outcomes as a separate attempt.
5. Repeat supplementary attempts as needed without changing previous attempts. Determine course completion from the required course-year outcomes.
6. Record the CTS final certificate as NOT_ISSUED until the authorized issuance is confirmed. On issue, record the certificate number and issue date; preserve who recorded the change.

## Failure and control paths
- Reject an attempt for an enrollment from another institute or one without an approved admission.
- Reject an invalid Course Year for the linked CTS trade duration.
- Do not replace prior attempt or subject outcomes when correcting a result; preserve the change history through the authorized correction process before certification work is implemented.
- Do not mark a certificate ISSUED without its number and date, or allow issuance when required course-year results are not passed.
- Restrict entry and correction of results and certificate status to explicitly authorized institute roles.

## Open design inputs
The approved passing thresholds, official exam identifiers/terminology, result correction history requirements, and any authority-required certificate fields must be confirmed before implementing runtime behavior.
