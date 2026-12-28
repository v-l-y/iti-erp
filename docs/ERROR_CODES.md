# API Error Codes

## Response shape

```json
{
  "error": {
    "code": "INVALID_JSON",
    "message": "Request body must be a JSON object.",
    "details": {}
  },
  "request_id": "request-correlation-id"
}
```

`error.code` is stable and suitable for client decisions. `error.message` is for display and must not expose SQL, secrets, tokens or stack traces. `error.details.fields` is used for field-level validation; `error.requestId` is exposed to the frontend as `requestId`.

Use a stable code in the client, not the message text. Messages may change.

## Shared kernel and HTTP codes

| Code | Typical status | Meaning |
|---|---|---|
| `INVALID_JSON` | 400 | Body is malformed JSON or not a JSON object |
| `UNAUTHENTICATED` | 401 | Protected request has no valid session |
| `FORBIDDEN` | 403 | Authenticated but lacks the required student-portal permission |
| `ORIGIN_DENIED` | 403 | Origin is not configured/allowed |
| `CSRF_FAILED` | 403 | CSRF token is missing or invalid |
| `STEP_UP_REQUIRED` | 403 | Sensitive action needs a recent password confirmation (`X-Step-Up-Token`) |
| `STEP_UP_RATE_LIMITED` | 429 | Too many failed password confirmations for this session user |
| `BULK_CLAIM_LOST` | 409 | Another worker took over the bulk operation claim |
| `PASSWORD_CHANGE_REQUIRED` | 403 | Administrator must replace the temporary password first |
| `NOT_FOUND` | 404 | No route or handler matched |
| `METHOD_NOT_ALLOWED` | 405 | Method not accepted; `Allow` header lists allowed methods |
| `DATA_CONFLICT` | 409 | Database constraint conflicts with existing data |
| `PAYLOAD_TOO_LARGE` | 413 | Body exceeds 2 MB |
| `VALIDATION_FAILED` | 422 | Request shape or route-specific field rules failed |
| `LOGIN_RATE_LIMITED` | 429 | Login attempt limit reached |
| `LOGIN_BUSY` | 429 | Too many sign-ins from the same connection or account are waiting; the password was not checked and no attempt is counted |
| `INTERNAL_ERROR` | 500 | Unexpected failure |
| `SERVICE_UNAVAILABLE` | 503 | Database temporarily unavailable |
| `INSTITUTE_REQUIRED` | 400 | Request is missing a valid institute context |
| `INSTITUTE_NOT_FOUND` | 404 | Institute does not exist or is outside the membership |
| `INSTITUTE_ACCESS_DENIED` | 403 | Institute selection (`/api/me`) or institute-scoped access was denied because the user lacks an active authorized membership or required institute permission. The same response is used for both cases so it does not reveal whether the institute exists |
| `CORE_RECORD_NOT_FOUND` | 404 | Generic core master record not found |
| `CTS_TRADE_NOT_FOUND` | 404 | CTS trade not found |
| `SHIFT_NOT_FOUND` | 404 | Shift not found |

## Authentication and membership

| Code | Meaning |
|---|---|
| `INVALID_CREDENTIALS` | Username/email or password is wrong |
| `INVALID_INVITATION` | Invitation or activation token is invalid, used or expired |
| `INVALID_RESET_TOKEN` | Password-reset token is invalid, used or expired |
| `PASSWORD_POLICY_FAILED` | Password does not meet the 12-character minimum |
| `PASSWORD_REUSE` | New password matches the current password |
| `PASSWORD_CHANGE_NOT_REQUIRED` | Password change attempted without a temporary-password requirement |
| `BOOTSTRAP_NOT_AUTHORIZED` | First-institute setup authorization is absent or expired |
| `BOOTSTRAP_ALREADY_USED` | First-institute setup authorization was already consumed |
| `PRINCIPAL_REQUIRED` | Action requires a Principal membership |
| `ADMINISTRATOR_REQUIRED` | Action requires an Administrator membership |
| `ADMINISTRATOR_ALREADY_ACTIVE` | Institute already has an active Administrator |
| `MEMBERSHIP_NOT_FOUND` | Active Administrator or Student membership not found |
| `PRINCIPAL_CONFLICT` | Principal invitation/handover conflicts with the current membership |
| `PRINCIPAL_REVOCATION_DENIED` | A Principal membership cannot be revoked through the membership endpoint |
| `SELF_REVOCATION_DENIED` | User cannot revoke their own access in this way |
| `MIS_CODE_EXISTS` | ITI MIS code is already used |
| `MIS_CODE_READ_ONLY` | ITI MIS code cannot be changed after setup |

## Core masters

| Code | Meaning |
|---|---|
| `TRADE_UNIT_EXISTS` | Unit number already exists in the institute |
| `TRADE_UNIT_NOT_ELIGIBLE` | Unit is inactive, unaffiliated or otherwise not eligible |
| `AFFILIATION_REQUIRED` | Trade unit must be `AFFILIATED` with an order number |
| `AFFILIATION_UNCHANGED` | Affiliation change has the same status and order number |
| `ITSU_EXISTS` | Active ITSU mapping already exists |
| `ITSU_NOT_FOUND` | ITSU mapping not found |
| `ITSU_NOT_ELIGIBLE` | Trade unit, shift or status is not eligible for ITSU creation |

## Academic structure

| Code | Meaning |
|---|---|
| `INTAKE_NOT_ACTIVE` | Selected Academic Intake is not `ACTIVE` |
| `INVALID_TRAINING_PATTERN` | Intake pattern does not match the trade duration |
| `INVALID_INTAKE_SHIFT` | Shift is not valid for the intake pattern |
| `ITSU_OCCUPIED` | Overlapping batch/course-year dates on the same ITSU |
| `BATCH_EXISTS` | Generated or supplied batch code already exists |
| `BATCH_NOT_FOUND` | Batch not found in the institute |
| `BATCH_NOT_READY` | Batch is not in a state that allows the action |
| `INVALID_BATCH_TRANSITION` | Batch lifecycle transition is not allowed |
| `BATCH_HAS_OPEN_TRAINEES` | Batch has pending admissions or active enrollments |
| `COURSE_YEAR_NOT_FOUND` | Course Year not found |
| `COURSE_YEAR_NOT_ALLOWED` | Course Year is not allowed for the trade duration or pattern |
| `COURSE_YEAR_SEQUENCE_INVALID` | Course Year numbers or chronology are invalid |
| `COURSE_YEAR_INTAKE_MISMATCH` | Course Year intake does not match the batch's original admission intake or session pattern |
| `COURSE_YEAR_PLAN_REQUIRED` | Course-year plan is missing |
| `COURSE_YEAR_DATES_REQUIRED` | Training dates are required for the action |
| `COURSE_YEAR_FINALIZED` | Course Year is finalized and cannot be changed |
| `COURSE_YEAR_EXAM_CONFLICT` | Date change conflicts with an existing exam record |
| `ENROLLMENT_OR_YEAR_INVALID` | Enrollment/course-year combination is invalid |

## Admission and enrollment

| Code | Meaning |
|---|---|
| `ADMISSION_NOT_FOUND` | Admission not found in the institute |
| `ADMISSION_NOT_APPROVED` | Student login can be created only for an approved admission |
| `ADMISSION_CONFLICT` | Admission review conflicts with current data |
| `ADMISSION_DUPLICATE` | Duplicate admission detected |
| `ADMISSION_CLOSED` | Intake's admission window has closed |
| `ADMISSION_BATCH_IMMUTABLE` | Original batch/intake cannot be changed |
| `INVALID_ADMISSION_DATE` | Date is future, before a known opening, or after the closing date |
| `INVALID_ADMISSION_TRANSITION` | Admission status transition is not allowed |
| `CSV_COLUMNS_INVALID` | Admission CSV: a required column is missing, a column is unknown or repeated, or a row has more values than the header |
| `APPLICATION_INCOMPLETE` | No longer returned: optional details and signatures are not an approval gate (17 December 2026) |
| `SEAT_CAPACITY_REACHED` | All seats for the batch are occupied; trainees who left after the closing date still count |
| `APPROVED_ELIGIBILITY_LOCKED` | No longer returned (17 December 2026): an approved qualification can be corrected through Edit while the admission is editable; the trade-entry checks run again |
| `ADMISSION_DATE_FEE_STRUCTURE_MISMATCH` | The new admission date falls under another fee structure than the opened fee account |
| `ADMISSION_DATE_FEE_DATES_MISMATCH` | The new admission date would leave a recorded payment or next due date earlier than the earliest allowed fee date |
| `ENROLLMENT_ENDED` | The enrollment is withdrawn or cancelled; no edit or DET / SIDH stage |
| `TRADE_ENTRY_RULES_MISSING` | Trade entry rules are not recorded |
| `TRADE_QUALIFICATION_NOT_MET` | Qualification level is below the trade requirement |
| `TRADE_SUBJECTS_NOT_MET` | Required subject condition is not met |
| `TRADE_MINIMUM_AGE_NOT_MET` | Trainee is below the minimum age |
| `TRADE_MAXIMUM_AGE_EXCEEDED` | Trainee is above the recorded maximum age |
| `DGT_SESSION_ELIGIBILITY_FAILED` | Session code or age cut-off check failed |
| `DUAL_MODE_MISMATCH` | Admission dual-mode answer disagrees with the ITSU |
| `MOBILE_IN_USE` | Mobile already used by another trainee |
| `EMAIL_IN_USE` | Email already used by another trainee |
| `UID_IN_USE` | Aadhaar already used by another trainee |
| `SRN_IN_USE` | SRN already used by another trainee |
| `STUDENT_NOT_FOUND` | Trainee record not found |
| `STUDENT_ADMISSION_EXISTS` | Trainee already has an active/pending admission |
| `STUDENT_REUSE_REQUIRED` | Existing trainee must be selected explicitly |
| `STUDENT_DETAILS_MISMATCH` | Submitted identity/profile does not match the stored trainee; the message names the details that differ |
| `SHARED_TRAINEE_PROFILE_LOCKED` | Trainee profile is linked to another institute/admission and locked |
| `DUPLICATE_QUALIFICATION` | Same qualification level recorded twice |
| `QUALIFICATION_ABOVE_HIGHEST` | Qualification record is above the declared highest level |
| `HIGHEST_QUALIFICATION_MISMATCH` | The supplied highest qualification is not the highest qualification on the recorded cards (it may be omitted and derived, and may be higher only when a card is Other) |
| `HIGHEST_QUALIFICATION_NOT_RECORDED` | No longer returned: the highest qualification is optional (12 December 2026) |
| `SUBJECT_MARKS_REQUIRED` | The trade needs Science and Mathematics and a 10th record with marks lacks those two marks |
| `RESULT_AWAITED` | Approval or DET / SIDH upload tried while the eligibility qualification is recorded as Appearing |
| `APAAR_IN_USE` | APAAR ID already recorded |
| `UNDERTAKING_REQUIRED` | An undertaking answer was supplied but is not Yes or No; or DET / SIDH upload was attempted while either signed undertaking is not Yes. Also when an application is approved without the signed admission undertaking (`admission_undertaking: true` with the decision records it; 25 December 2026). Approval may wait for the anti-ragging one. |
| `DETAILS_PENDING` | DET / SIDH upload was attempted, by the manual endpoint or the trusted SIDH sync, while admission details are still pending (the message names them); the application cannot be edited after the upload. |
| `APAAR_CONSENT_FORM_REQUIRED` | A trainee under 18 gives an APAAR ID without the parent's or guardian's signed consent form |
| `DECLARATION_REQUIRED` | The declaration was marked accepted but the applicant / guardian name or place is missing, or DET / SIDH upload was attempted without an accepted declaration |
| `ELIGIBILITY_VERIFICATION_REQUIRED` | Principal must confirm the certificate/equivalence check |
| `STATE_CATEGORY_MISMATCH` | Bihar category conflicts with SIDH category, gender or EWS rules |
| `AADHAAR_NOT_RECORDED` | Full Aadhaar requested but none is on record |
| `BANK_ACCOUNT_NOT_RECORDED` | Full bank account requested but none is on record |
| `AADHAAR_ON_RECORD` | A recorded Aadhaar cannot be cleared or switched to the no-Aadhaar route; a new valid number may replace it through Edit |
| `INVALID_PORTAL_TRANSITION` | Official registration stage transition is not allowed (SIDH verification needs prior DET upload; verified status cannot be downgraded) |
| `PORTAL_APPROVAL_REQUIRED` | DET upload, return or SIDH verification was attempted before the institute approved the admission |
| `RETURN_STAGE_REQUIRED` | A `SENT_BACK` observation must say whether DET or SIDH returned it |
| `SRN_REQUIRED` | SRN is required from `DET_UPLOADED` onward |
| `PRN_REQUIRED` | PRN is required for `SIDH_VERIFIED` or exam entry |
| `PRN_CONFLICT` | PRN conflicts with an existing value |
| `EMAIL_REQUIRED_FOR_PORTAL` | Email is required for `DET_UPLOADED`/`SIDH_VERIFIED` |
| `EMAIL_ALREADY_RECORDED` | Add-email action found an email already on record |
| `OFFICIAL_SRN_LOCKED` | Recorded SRN cannot be changed locally |
| `OFFICIAL_PRN_LOCKED` | Recorded PRN cannot be changed locally |
| `OFFICIAL_ADMISSION_LOCKED` | DET-uploaded/verified admission is protected from local edits |
| `ENROLLMENT_EXISTS` | Enrollment already exists for the admission/student |
| `ENROLLMENT_NOT_FOUND` | Enrollment not found |
| `ENROLLMENT_ALREADY_ENDED` | Only a provisional or active enrollment can be completed, withdrawn or cancelled |
| `ENROLLMENT_NOT_CONFIRMED` | A provisional enrollment cannot be completed until SIDH verification and the official PRN confirm it |
| `ENROLLMENT_REOPEN_CONFLICT` | A result correction would reopen a completed enrollment while the trainee already has another provisional or active enrollment; no changes were saved |
| `ENROLLMENT_TRANSITION_CONFLICT` | Enrollment changed before the status save |

## Examination and certificate

| Code | Meaning |
|---|---|
| `EXAM_ATTEMPT_EXISTS` | Attempt number already exists for the enrollment/course year |
| `EXAM_ATTEMPT_NOT_FOUND` | Exam attempt not found |
| `EXAM_SUBJECT_NOT_FOUND` | Subject result not found |
| `COURSE_RESULTS_INCOMPLETE` | Required course-year results are incomplete |
| `RESULT_NOT_DECLARED` | Result is not a declared `PASS`/`FAIL`/`ABSENT` with a valid date |
| `RESULT_MISMATCH` | Overall status disagrees with subject outcomes |
| `RESULT_DATE_MISMATCH` | Declaration date is before the exam or in the future |
| `SUBJECT_NOT_IN_CTS_SCHEME` | Subject is not part of the CTS scheme |
| `SUBJECT_PASS_MARK_MISMATCH` | Marks disagree with 60% practical/formative or 33% other |
| `CTS_SUBJECTS_REQUIRED` | A main attempt is missing required CTS subjects |
| `DUPLICATE_SUBJECT_RESULT` | Subject recorded twice in one attempt |
| `SUBJECT_RESULT_REQUIRED` | At least one subject result is required |
| `ATTENDANCE_REQUIRED` | Attendance percentage is required for a main attempt |
| `ATTENDANCE_BELOW_80` | Attendance is below 80% without Principal relaxation |
| `RELAXATION_PRINCIPAL_ONLY` | Only the Principal can record an attendance relaxation |
| `EXAM_BEFORE_TRAINING_END` | Exam date is before the course year's training end |
| `EXAM_BEFORE_ADMISSION` | Exam date is before the trainee's admission date |
| `SUPPLEMENTARY_BEFORE_RESULT` | Supplementary exam precedes the previous result declaration |
| `SUPPLEMENTARY_LIMIT_REACHED` | More than three supplementary attempts |
| `SUPPLEMENTARY_NOT_ALLOWED` | Supplementary attempt not allowed for the state |
| `SUPPLEMENTARY_SUBJECT_INVALID` | Supplementary subject was not failed/absent earlier |
| `EXAM_CORRECTION_NOT_LATEST` | Only the latest attempt can be corrected |
| `EXAM_CORRECTION_UNAVAILABLE` | Correction is not available for this enrollment state: only an ACTIVE or COMPLETED enrollment can be corrected (before certificate issue) |
| `EXAM_CORRECTION_CERTIFICATE_ISSUED` | Results cannot change after certificate issue. A correction that makes a COMPLETED enrollment fail reopens it as ACTIVE for the next attempt |
| `CERTIFICATE_EXISTS` | Issued certificate cannot be edited as a draft |
| `CERTIFICATE_NOT_ELIGIBLE` | A required course year has not passed |
| `CERTIFICATE_DATE_INVALID` | Issue date precedes results or is in the future |
| `CERTIFICATE_NUMBER_IN_USE` | NTC number already recorded for another trainee |
| `CERTIFICATE_UNCHANGED` | A correction must change the issued number, date or remarks |
| `ENROLLMENT_NOT_COMPLETED` | Enrollment must be completed before certificate issue |

## Fee management

| Code | Meaning |
|---|---|
| `FEE_HEAD_EXISTS` | Fee head already exists |
| `FEE_HEAD_NOT_FOUND` | Fee head was not found in this institute |
| `FEE_STRUCTURE_EXISTS` | Fee structure version already exists |
| `FEE_STRUCTURE_NOT_FOUND` | Fee structure was not found in this institute |
| `FEE_STRUCTURE_EMPTY` | Fee structure has no items |
| `FEE_STRUCTURE_NOT_APPLICABLE` | Structure is not for this institute/trade or not in force on the admission date |
| `FEE_STRUCTURE_NOT_EFFECTIVE` | The draft's `effective_to` date has already passed |
| `FEE_STRUCTURE_HEAD_INACTIVE` | Draft uses an inactive fee head; replace it before activating |
| `FEE_STRUCTURE_TRADE_IMMUTABLE` | The CTS trade of a saved draft cannot be changed; delete it and create a new draft |
| `FEE_STRUCTURE_IN_USE` | A fee account uses this structure, so it cannot be withdrawn or deleted |
| `INVALID_FEE_STRUCTURE_STATE` | Structure state is not valid for the action |
| `FEE_ACCOUNT_EXISTS` | Fee account already exists for the enrollment |
| `FEE_ACCOUNT_NOT_FOUND` | Fee account not found |
| `FEE_ACCOUNT_NOT_ELIGIBLE` | Enrollment or in-force structure is missing |
| `FEE_ACCOUNT_UNAVAILABLE` | Account is not available for the action |
| `FEE_ACCOUNT_CLOSED` | Account is closed |
| `FEE_REMINDER_NOT_NEEDED` | The chosen trainee cannot get an email reminder now |
| `REMINDER_CHANNEL_NOT_SET_UP` | The college has not set up email, SMS or WhatsApp, so nothing was sent |
| `MESSAGE_TYPE_EXISTS` | The college already has a message type with this title |
| `MESSAGE_TYPE_NOT_FOUND` | The message type was deleted |
| `MESSAGE_NOT_APPROVED` | SMS and WhatsApp carry only a saved message that DLT or Meta approved; nothing was sent |
| `MESSAGE_DAILY_LIMIT` | The send would pass the college's limit of SMS or WhatsApp messages for today; nothing was sent |
| `MESSAGE_TEST_FAILED` | The SMS or WhatsApp service refused the test message; nothing was saved |
| `MAILBOX_TEST_FAILED` | The mail server refused the college email or its app password; nothing was saved |
| `FEE_ACCOUNT_STATE_INVALID` | Account state is not valid for the action |
| `FEE_ACCOUNT_BALANCE_INVALID` | Balance/ledger state is inconsistent |
| `FEE_ACCOUNT_RECOVERY_REASON_REQUIRED` | Recovery opening of an ended enrollment needs a reason |
| `ACCOUNT_CONFLICT` | Account changed before the operation |
| `STUDENT_LOGIN_NOT_FOUND` | No student login exists for the application number |
| `STUDENT_LOGIN_ALREADY_ACTIVE` | Student login is already activated; the trainee uses Forgot password |
| `PAYMENT_VALIDATION_FAILED` | Payment allocation/amount is invalid or exceeds outstanding |
| `PAYMENT_CONFLICT` | Payment changed before the operation |
| `PAYMENT_NOT_REVERSIBLE` | Payment cannot be reversed |
| `IDEMPOTENCY_CONFLICT` | Same idempotency key with a different payload |
| `IDEMPOTENCY_LEGACY_CONFLICT` | Legacy payment key cannot be replayed |
| `DUE_DATE_CHANGE_FORBIDDEN` | Administrator cannot move an existing due date |
| `DUE_DATE_BALANCE_MISMATCH` | Due date conflicts with the outstanding balance |
| `NEXT_DUE_DATE_REQUIRED` | Remaining balance needs a next due date |
| `ADJUSTMENT_CONFLICT` | Adjustment changed before the operation |
| `ADJUSTMENT_EXCEEDS_BALANCE` | Adjustment exceeds the eligible charge balance |
| `ADJUSTMENT_NOT_PENDING` | Adjustment is not pending |
| `WAIVER_CONFLICT` | Waiver changed before the operation |
| `WAIVER_NOT_PENDING` | Waiver is not pending |
| `TRAINEE_NOT_LEFT` | The next year's fee is removed only for a withdrawn or cancelled enrollment |
| `NO_FEE_TO_REMOVE` | The account has no fee of a course year that had not started |
| `FEE_REMOVAL_ALREADY_REQUESTED` | A request to remove this trainee's next year fee is already waiting for the Principal |
| `WAIVER_PENDING` | The account cannot be closed while a waiver is waiting |
| `ADJUSTMENT_PENDING` | The account cannot be closed while a charge adjustment is waiting |
| `EXTRA_CHARGE_PENDING` | The account cannot be closed while an extra charge is waiting |
| `EXTRA_CHARGE_NOT_PENDING` | The extra charge was not found or is no longer pending |
| `FEE_HEAD_UNAVAILABLE` | The fee head chosen for an extra charge is no longer an active additional fee head |
| `CONCESSION_NOT_FOUND` | Concession was not found |
| `CONCESSION_EXISTS` | The institute already has a concession with this name |
| `CONCESSION_NOT_FOR_TRAINEE` | By the admission record, the trainee is not in the concession's group |
| `CONCESSION_ALREADY_GIVEN` | The trainee already has a pending or approved waiver by this concession |
| `WAIVER_VALIDATION_FAILED` | Waiver amount/allocation is invalid |
| `REFUND_CONFLICT` | Refund changed before the operation |
| `REFUND_CREDIT_EXCEEDED` | Refund exceeds verified refundable credit |
| `REFUND_CREDIT_CHANGED` | Refundable credit changed before payout |
| `REFUND_REFERENCE_REQUIRED` | A UPI or bank refund is paid only with its transaction number |
| `REFUND_STATE_INVALID` | Refund state is not valid for the action |
| `REFUND_NOT_CANCELLABLE` | Refund is not pending or approved, so it cannot be cancelled |
| `REVERSAL_CONFLICT` | Reversal changed before the operation |
| `REVERSAL_STATE_INVALID` | Reversal state is not valid for the action |
| `REVERSAL_NOT_CANCELLABLE` | Reversal is not pending or approved, so it cannot be cancelled |
| `REVERSAL_ALREADY_REQUESTED` | A pending or approved reversal already exists for this payment |
| `PAYMENT_REFERENCE_REQUIRED` | UPI, bank transfer, card and cheque payments need a reference number |
| `DUPLICATE_PAYMENT_REFERENCE` | The reference is already recorded on another posted payment of the same method |
| `DUE_DATE_BEFORE_ACCOUNT_OPENED` | A new due date cannot be earlier than the admission date or the fee account opening date, whichever is earlier |
| `PAYMENT_DATE_IN_FUTURE` | The optional payment date cannot be after today in India |
| `PAYMENT_DATE_BEFORE_ACCOUNT_OPENED` | The optional payment date cannot be earlier than the admission date or the fee account opening date, whichever is earlier |
| `DUE_DATE_TOO_LATE` | A new due date cannot be more than five years after the fee account opening date |
| `CASH_DRAWER_REQUIRED` | Cash operation needs an open collector drawer |
| `CASH_DRAWER_INSUFFICIENT` | Open cash drawer cannot cover this cash payout |
| `DRAWER_ALREADY_OPEN` | Collector already has an open drawer |
| `DRAWER_NOT_OPEN` | Collector has no open drawer |
| `DRAWER_NOT_YOURS` | Closing another collector's drawer needs fee approval |
| `DRAWER_REASON_REQUIRED` | A closing difference, or closing another collector's drawer, needs a note |

## Notes

- Module handlers may return additional domain codes over time. The code, not the message, is the contract.
- HTTP status is a guide; always read `error.code` and, for validation, `error.details.fields`.
- Do not surface raw SQL, secrets, tokens or stack traces to clients.
