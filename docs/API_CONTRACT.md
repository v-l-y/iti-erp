# Backend API Contract

This document describes the shared HTTP behavior implemented by the PHP API. Route-specific request fields and business rules remain in the backend module handlers and their module blueprints. This is an implementation guide, not a new business scope.

## Admission controls

- `GET /api/institutes/{id}/batches` returns CTS unit strength as `seat_capacity` and `approved_admissions` for each batch, and a read-only `admission_status`. It is `Open` while today's date in Asia/Kolkata is on or before the linked intake's effective `admission_end_date` (the latest extension), and `Closed` after it.
- Batch rows include the trade's `entry_qualification` (syllabus wording), `entry_subjects` (syllabus subject condition or null), `minimum_age_years` and `maximum_age_years` (null = no upper limit), with the internal `entry_qualification_level` / `entry_subject_rule` codes used by the checks. Admission save, approval and resubmission refuse a trainee older than a recorded maximum age on the session start date with `422 TRADE_MAXIMUM_AGE_EXCEEDED`; `TRADE_ENTRY_RULES_MISSING` is returned until the qualification text, codes and minimum age are recorded.
- `POST /api/institutes/{id}/admissions` (and resubmit) take the 22 SIDH upload fields only: `state_registration_number`, `dgt_session_code`, `admitted_on`, `trainee_type`, `is_dual_mode`, `batch_id` and `student` {`full_name`, `mobile_number`, `uid_number` (optional; stored encrypted, returned only masked as `uid_masked`, the full number via `GET .../admissions/{id}/aadhaar` for the Principal; left out on an edit it keeps the number on record), `gender`, `date_of_birth`, `father_guardian_name`, `mother_name`, `email`, `category` (GENERAL, OBC, SC or ST), `highest_qualification`, `has_disability`, `pwd_category`, `economically_weaker_section`}. Address, 10th/SSC, subject-basis, admission-reference and undertaking fields are no longer accepted or returned.
- `POST /api/institutes/{id}/admissions/{admissionId}/decision` requires `decision_note` for every decision except `APPROVED` (correction, rejection, withdrawal, cancellation). An approval returns `fee_account`: `{status: OPENED, id}` when the trade's active fee structure opened the account, or `{status: PENDING_STRUCTURE}` with a `message` when no structure applied (audit `FEE_ACCOUNT_PENDING_STRUCTURE`).
- `GET /api/institutes/{id}/admissions/{admissionId}` also returns `mis_code`, `trade_name`, `shift_name` and `unit_number`, so the review screen shows all 22 official fields.
- `GET /api/institutes/{id}/enrollments` needs `admission.view`, `examination.view` or `fees.view` (`403` with `institute.view` alone). It returns `fee_account_id` and `fee_account_status` (`OPEN`, `CLOSED` or `PENDING_STRUCTURE`) and accepts the filter `fee_account=PENDING_STRUCTURE`.
- `POST /api/institutes/{id}/enrollments/{enrollmentId}/fee-account` (`fees.sensitive`, Principal-only) also opens an account for an enrollment that ended without one, only with a `recovery_reason` (`422 FEE_ACCOUNT_RECOVERY_REASON_REQUIRED` otherwise); the reason is stored as `student_fee_accounts.opening_reason` and audited as `FEE_ACCOUNT_RECOVERY_OPENED` (normal openings: `FEE_ACCOUNT_OPENED`).
- `POST /api/institutes/{id}/enrollments/{enrollmentId}/fee-account`: `fee_structure_id` is optional. The server applies the trade's activated structure (current or superseded) in force on the admission date (latest `effective_from`, then version); a different id returns `422 FEE_STRUCTURE_NOT_APPLICABLE`, and none in force returns `422 FEE_ACCOUNT_NOT_ELIGIBLE`. Approval uses the same rule. `GET .../fee-accounts/{accountId}` and `GET .../enrollments/{enrollmentId}/fee-account` return `opening_reason`.
- Fee document numbers are issued by the server, per institute and in order: `payment_number` (`PAY-000001`), `adjustment_number` (`ADJ-`), `waiver_number` (`WVR-`), `refund_number` (`RFD-`) and `reversal_number` (`REV-`). Requests no longer send them (a value sent is ignored) and the create responses return them. `receipt_number` is still required on a payment: it is copied from the printed receipt book. Charge adjustment requests need `fees.manage` (previously `fees.sensitive`); decisions still need `fees.approve`.
- Register paging (`?limit=1..100&offset=&q=` returns `data`, `total`, `limit`, `offset`; without `limit` the whole list as before) also covers `fee-adjustments`, `fee-waivers`, `fee-refunds`, `payment-reversals` and `cash-drawers` (filter `status=`), and `cash-drawer-movements` (filter `movement_type=`). `cash-drawers` rows include `opened_by_name` and `closed_by_name`; movement rows include `original_drawer_id`, the drawer that took a reversed cash payment.
- `POST /api/institutes/{id}/cash-drawers/adjustments` (`fees.sensitive`, Principal) may adjust any OPEN drawer of the institute, not only the Principal's own; the movement records who posted it.
- Exam attempts (`EXAM_ATTEMPT_RECORDED`), result corrections (`EXAM_RESULT_CORRECTED`) and NTC issue (`CERTIFICATE_ISSUED`) are written to `auth_audit_logs`.
- Every API response rolls back a transaction that is still open (an early error return), so no error path depends on the connection closing.
- `POST /api/institutes/{id}/fee-structures` assigns `version_no` automatically (the trade's highest version + 1) when it is not sent.
- One payment may carry several `allocations` (one per charge); their total must equal the amount, and the amount may not exceed the account's total outstanding (ledger balance before the payment) — `422 PAYMENT_VALIDATION_FAILED` otherwise, even when each charge has room. The payment form applies the amount to the outstanding charges oldest first and shows the split before posting; it posts one receipt.
- Admission capture requires an actual `admitted_on` no later than today in India, not before a known intake opening and not after the intake's effective closing date (`422 INVALID_ADMISSION_DATE` on create, correction and approval); `recorded_admission_reference` is optional. A full batch returns `409 SEAT_CAPACITY_REACHED`. Duplicate trainee values return `409 MOBILE_IN_USE`, `EMAIL_IN_USE`, `UID_IN_USE` or `SRN_IN_USE` with `error.details.fields`.
- `GET|POST /api/institutes/{id}` reads (`institute.view`) or updates (`institute.manage`) the institute profile; `mis_code` is read-only (`422 MIS_CODE_READ_ONLY`).
- `GET /api/me` includes `first_institute_setup_available`. It is true only for a verified, active user whose one-time first-institute setup is authorised (within 24 hours), unconsumed, and who has no Principal membership. The UI uses it to show the Institute setup entry on the Overview and in the menu; `POST /api/institutes/initial` still enforces the same rule and consumes the authorisation atomically.
- `POST /api/institutes/{id}/fee-waivers/{waiverId}/decision` accepts an optional `next_due_date` with an approval, like charge adjustments; it is required (`422 NEXT_DUE_DATE_REQUIRED`) when a balance remains and the account has no due date.
- The navigation shows only modules the active membership can view. Administrator operation permissions automatically include the matching view permission (for example `fees.manage` includes `fees.view`).
- `POST /api/institutes/{id}/trade-units/{unitId}/affiliation` requires `reason` and writes affiliation history; `GET .../affiliation-history` reads it.
- `POST /api/institutes/{id}/enrollments/{enrollmentId}/status` returns `fee_account` (`id`, `account_status`, `balance`) and a `message`; ending an enrollment never closes or refunds the fee account.
- Exam attempts and corrections accept only declared results (`PASS`, `FAIL`, `ABSENT`) with `result_declared_on` (`422 RESULT_NOT_DECLARED`).
- `POST /api/institutes/{id}/admissions/{admissionId}/portal-status` accepts `portal_status` (`SENT_BACK`, `MIGRATED`, `SIDH_VERIFIED`) and `portal_reference`. Supply `prn` for `SIDH_VERIFIED`.
- `POST /api/institutes/{id}/admissions/{admissionId}/resubmit` edits a pending or returned application before migration, or after an official sent-back observation. It retains the observed portal state and preserves shared trainee details. Admission-date corrections follow the same nonfuture and known-opening checks.
- `GET /api/institutes/{id}/admissions/{admissionId}/history` returns `data.review_history` and `data.portal_history`, including historical portal observations and legacy resubmission resets.
- `POST /api/institutes/{id}/admissions/{admissionId}/decision` checks local eligibility and available capacity again before creating enrollment. SIDH verification and PRN are not prerequisites for institute approval.

## Register lists and paging

- `GET /api/institutes/{id}/admissions`, `/enrollments` and `/fee-accounts` return only the columns the registers and pickers show (name, mobile, SRN, batch, dates, statuses, PRN, balance). Aadhaar, date of birth, parents, email, address and 10th-certificate details are not in any list.
- `GET /api/institutes/{id}/admissions/{admissionId}` (`admission.view`) returns one admission with the trainee's full details; the Edit application form loads it when an application is chosen. `ADMISSION_NOT_FOUND` (404) for an unknown id; another institute gets `FORBIDDEN` (403).
- Paging: add `?limit=1..100&offset=N&q=text`. The response is `{data, total, limit, offset}`; `q` is matched on the server against name, mobile, SRN, PRN, batch code and status (fee accounts: name, mobile, SRN, status), so search covers every record. Without `limit` the full list is returned as before; form pickers use that. Invalid paging values give `VALIDATION_FAILED` (422).
- Status filters: admissions accept `admission_status` and `portal_status`, enrollments `status`, fee accounts `account_status`, each a comma-separated list of codes (for example `admission_status=PENDING,CORRECTION_REQUIRED`); other values give `VALIDATION_FAILED`. Form pickers use them with `limit=20` and the typed text, so a picker never downloads the whole list and its search covers every matching record.

## Request lifecycle

```text
HTTP request -> public/index.php -> ApiKernel -> ApiRouter -> ApiMiddleware
             -> Controller -> module handler -> PDO -> JSON response
```

- `backend/routes/api.php` maps URL paths to controllers; controllers dispatch to module handlers.
- Request paths are taken from the URL path, without the query string. IDs in institute paths must be positive decimal integers.
- API request bodies are expected to be JSON objects. An empty body is treated as an empty object; malformed JSON, JSON scalars and JSON lists are rejected before module dispatch. Request bodies are limited to 1 MB and module payloads pass shared structure validation before route-specific field and business rules.
- Responses use JSON with `Content-Type: application/json; charset=utf-8` and `Cache-Control: no-store`.
- The API uses PDO with exception mode, associative fetches and native prepared statements.
- The backend is the authority for validation, permissions and institute boundaries. Frontend state is not authorization.

## Authentication and mutation protection

- Login, invitation activation, password reset and health are unauthenticated routes. Other registered routes require a valid session unless the route explicitly opts out.
- The browser session is held in an HttpOnly, SameSite=Lax cookie. Production uses a Secure `__Host-` cookie; local development uses `APP_ENV=development`.
- Cookie-authenticated mutations require an allowed `Origin` and the session-bound `X-CSRF-Token` header. CORS credentials are enabled only for the configured `APP_ORIGIN`.
- `OPTIONS` preflight is handled by middleware. Only configured frontend origin is accepted.
- Institute operations must resolve active membership and the required explicit role permission in the module handler. A valid login alone does not grant institute access.

## Validation and failures

Validate input at the server boundary before writing. Module rules must check required values, allowed states, ranges, IDs and institute ownership. Cross-row rules and multi-record updates belong in a transaction; database constraints remain a second integrity layer. Error responses have this shape:

```json
{
  "error": {
    "code": "INVALID_JSON",
    "message": "Request body must be a JSON object."
  },
  "request_id": "request-correlation-id"
}
```

Shared error codes currently used by the kernel/helpers:

| HTTP status | Code | Meaning |
|---|---|---|
| 400 | `INVALID_JSON` | Body is malformed JSON or is not a JSON object |
| 405 | `METHOD_NOT_ALLOWED` | The matched route does not accept the requested HTTP method; an `Allow` header lists accepted methods |
| 401 | `UNAUTHENTICATED` | A protected request has no valid session |
| 403 | `ORIGIN_DENIED` | Origin is not configured/allowed |
| 403 | `CSRF_FAILED` | CSRF token is missing or invalid |
| 404 | `NOT_FOUND` | No route or handler matched the request |
| 409 | `DATA_CONFLICT` | A database constraint conflicts with existing data |
| 413 | `PAYLOAD_TOO_LARGE` | Request body exceeds 1 MB |
| 422 | `VALIDATION_FAILED` | Request shape or route-specific field rules failed |
| 429 | `LOGIN_RATE_LIMITED` | Login attempt limit was reached |
| 500 | `INTERNAL_ERROR` | An unexpected error prevented the request from completing |
| 503 | `SERVICE_UNAVAILABLE` | The database service is temporarily unavailable |

Module handlers may return additional domain-specific codes and HTTP statuses. Use a stable error code for client behavior; messages are for display and must not expose SQL, secrets, token values or stack traces. Validation failures should identify actionable user input without echoing sensitive values. Do not turn unexpected database/runtime exceptions into success responses.

## Local setup pointers

See [Backend README](../backend/README.md) for environment variables, database preparation, local server commands, route inventory and trusted CLI operations. The DDL must be reviewed and applied separately; the API does not create or migrate tables automatically.

## Derived batch capacity and availability (30 November 2026)
`GET /api/institutes/{id}/batches` returns `unit_number`, `unit_strength`, `affiliation_order_number`, `pending_applications` and effective `seat_capacity` alongside approved counts and existing eligibility fields. Capacity equals the linked CTS trade unit strength. Admission creation and approval recheck capacity under the batch lock. No batch-specific seat limit, seat-matrix evidence or instructor IPRN fields or POST endpoint are used.

## Per-ITSU shift affiliation approval
- `POST /api/institutes/{id}/itsu` creates an active mapping for an eligible affiliated trade unit and active shift. No separate unit-shift approval fields or endpoint are used.
- ITSU/batch GET responses expose the approval state/reference. Batch creation, activation and admission capture/approval enforce APPROVED plus reference under their transaction locks. Eligible `seat_capacity` is zero while mapping approval is pending/suspended; approved historical admission counts are unchanged.
- Existing databases: preview with `php backend/bin/upgrade-itsu-schema.php`, then explicitly apply with `--apply`. Existing rows start PENDING; no evidence is fabricated. The preflight checks all five new columns.
- Seat Availability search filters table, summary totals and actions. Successful Refresh retains filters/search within the same institute; changing institute clears old rows and filter context.

## Admission source rows
Removed. The former "Imported admission list" feature (source-list import CLI, `admission_import_rows`, `/admissions/imports` API and the Admissions tab) was removed on 01.12.2026. Existing databases are migrated with `php backend/bin/upgrade-remove-admission-import.php` (preview) and `--apply <backup-dir>`, which backs up the rows to JSON outside the repository before dropping the table; admissions, students, enrollments and fees are untouched.
Where a calendar opening is NULL, no opening date is invented. Closing dates, future dates and published opening dates are enforced on create, correction and approval.
