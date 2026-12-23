# Certificate (NTC) Workflow

## Scope

The ERP records the institute's **CTS final certificate (NTC) tracking**. It does not issue the official NTC and does not replace DGT/NCVET certification. The official award remains with DGT after the AITT; the ERP records the official number, date and actors.

The certificate belongs to one institute-approved, SIDH-confirmed enrollment and is institute-scoped. A provisional enrollment cannot be completed or carry a certificate record.

## States

| State | Meaning |
|---|---|
| `NOT_ISSUED` | The certificate record exists but official issue details are not confirmed |
| `ISSUED` | Official NTC number, issue date and issuing user are recorded |

`student_certificates` also stores separate draft columns (`draft_certificate_number`, `draft_issued_on`). Draft details may be entered by an `examination.manage` holder; the official `certificate_number`, `issued_on` and `issued_by` stay empty until the Principal-only issue endpoint succeeds.

## Lifecycle

1. Completing an enrollment creates its `NOT_ISSUED` CTS final certificate record automatically (`INSERT IGNORE ... 'NOT_ISSUED'` in `AcademicAdmissionApi`).
2. Authorised staff may save draft certificate details with `examination.manage`. A draft save locks the enrollment and certificate, rejects edits to an already issued certificate (`CERTIFICATE_EXISTS`), and audits `CERTIFICATE_DRAFT_SAVED`.
3. The Principal issues the certificate with `certificate.issue`. The issue endpoint rechecks:
   - the enrollment is `COMPLETED` (`ENROLLMENT_NOT_COMPLETED`);
   - every required Course Year has a passing result (`CERTIFICATE_NOT_ELIGIBLE`);
   - the issue date is not before the recorded exam results and not in the future (`CERTIFICATE_DATE_INVALID`);
   - the certificate number is non-blank and unique across every institute (`CERTIFICATE_NUMBER_IN_USE`).
4. The official fields are written and the record becomes `ISSUED`. An issued certificate cannot be edited as a draft.
5. If the issued number, date or remarks were recorded wrongly, the Principal corrects them with a reason. The checks of step 3 on the date and the number apply again, the certificate stays `ISSUED`, and `student_certificate_corrections` keeps the values before and after, the reason, the user and the time (audit event `CERTIFICATE_CORRECTED`). This corrects the ERP's record; it does not change the NTC itself, which only DGT/NCVET can.

## API routes

| Method | Path | Permission |
|---|---|---|
| POST | `/api/institutes/{id}/enrollments/{enrollmentId}/certificate` | `examination.manage` (draft) |
| POST | `/api/institutes/{id}/enrollments/{enrollmentId}/certificate/issue` | `certificate.issue` (Principal-only) |
| POST | `/api/institutes/{id}/enrollments/{enrollmentId}/certificate/corrections` | `certificate.issue` (Principal-only) |
| GET | `/api/institutes/{id}/enrollments/{enrollmentId}/certificate/corrections` | `examination.view` |
| GET | `/api/institutes/{id}/certificate-records` | `examination.view` |
| GET | `/api/institutes/{id}/exam-records` | `examination.view` |

## Business rules

- A certificate is issued only for a completed enrollment whose every required course year is passed.
- Fee dues do **not** block the NTC; no DGT/NCVET rule ties the two.
- The NTC number is unique across the whole ERP, not only within one institute.
- `recorded_by` identifies the user who created the record; `issued_by` identifies the Principal who confirmed issuance.
- Withdrawn or cancelled enrollments cannot be issued a certificate.
- Official certificate fields must not be invented. Authority-specific fields that are not yet confirmed remain **OPEN** (`docs/OPEN_DECISIONS.md`).
- There is no delete. Corrections to draft data are edits; issued details change only through the Principal's correction, which keeps the earlier values and the reason.

## Failure and control paths

| Code | Meaning |
|---|---|
| `ENROLLMENT_NOT_COMPLETED` | Enrollment is not marked completed |
| `CERTIFICATE_NOT_ELIGIBLE` | A required course year has not passed |
| `CERTIFICATE_DATE_INVALID` | Issue date precedes results or is in the future |
| `CERTIFICATE_NUMBER_IN_USE` | NTC number already recorded for another trainee |
| `CERTIFICATE_UNCHANGED` | Correction that changes nothing |
| `CERTIFICATE_EXISTS` | Attempt to edit an already issued certificate as a draft |
| `CERTIFICATE_NOT_FOUND` / `ENROLLMENT_NOT_FOUND` | Unknown record or wrong institute |
| `EXAM_CORRECTION_CERTIFICATE_ISSUED` | Result correction attempted after issue |
