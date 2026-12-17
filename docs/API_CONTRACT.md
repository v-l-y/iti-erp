# Backend API Contract

This document describes the shared HTTP behavior implemented by the PHP API. Route-specific request fields and business rules remain in the backend module handlers and their module blueprints. This is an implementation guide, not a new business scope.

## Admission controls

- `GET /api/institutes/{id}/batches` returns CTS unit strength as `seat_capacity`, `approved_admissions`, `occupied_seats` (the count checked against capacity) and `released_seats` (withdrawals or cancellations that happened while admissions were open, recorded then as `enrollments.seat_released`; a later closing-date change does not recalculate it) for each batch, and a read-only `admission_status`. It is `Open` while today's date in Asia/Kolkata is on or before the linked intake's effective `admission_end_date` (the latest extension), and `Closed` after it.
- Batch rows include the trade's `entry_qualification` (syllabus wording), `entry_subjects` (syllabus subject condition or null), `minimum_age_years` and `maximum_age_years` (null = no upper limit), with the internal `entry_qualification_level` / `entry_subject_rule` codes used by the checks. Admission save, approval and resubmission refuse a trainee older than a recorded maximum age on the session start date with `422 TRADE_MAXIMUM_AGE_EXCEEDED`; `TRADE_ENTRY_RULES_MISSING` is returned until the qualification text, codes and minimum age are recorded.
- `POST /api/institutes/{id}/admissions` (and resubmit) take the **4 December 2026 nine-section admission form**, not a fixed 22-field payload. Batch/date/trainee fields remain `state_registration_number` (optional at admission; required from `DET_UPLOADED`), `dgt_session_code`, `admitted_on`, `trainee_type`, `is_dual_mode`, `batch_id`, and `student` with personal details, SIDH `category` (`GENERAL`, `OBC`, `SC` or `ST`), `economically_weaker_section`, address, up to five qualification records with the record used for trade eligibility, optional `uid_number` (encrypted; returned only masked as `uid_masked`, full number via `GET .../admissions/{id}/aadhaar` for the Principal; a blank edit keeps the number), optional APAAR ID with separate consent, the signed admission undertaking and the declaration. Bihar `state_reservation_category` (`UR`, `EWS`, `BC`, `EBC`, `RCG`, `SC`, `ST`) and `bihar_domicile` are stored beside the SIDH category; `RCG` is female-only, `SC`/`ST` must agree with the SIDH category, and `EWS` requires SIDH `GENERAL` with EWS `TRUE`. See `docs/MASTER_BLUEPRINT.md` "Final admission form" for the complete field and document checklist. The SIDH upload mapping (including the accepted `TraineeType` value; Annexure-II says `Private`/`Trainee`, the API sample shows `Regular`) remains **OPEN** (`docs/OPEN_DECISIONS.md`).
- Admission document details (17 December 2026) are optional top-level admission fields: `ews_certificate_issue_date`, `ews_certificate_authority`, `residential_certificate_issue_date`, `residential_certificate_authority`, `medical_certificate_number`, `medical_certificate_issue_date`, `medical_certificate_issuer`, `tc_certificate_number`, `tc_certificate_issue_date`, `tc_certificate_issuing_school`, `previous_iti_training` (boolean or null), `previous_iti_name`, `previous_iti_trade`, `previous_iti_session`, `previous_iti_enrolment_number`. They never block saving or approval; the admission detail returns them; a certificate issue date cannot be after the admission date.
- Admission save and approval allow optional details to be awaited (17 December 2026): email, nationality, admission source / ITICAT, Aadhaar answer or number, Bihar category + domicile, caste / EWS / PwD certificate details, address, declaration and signed undertakings may be absent or NULL. `aadhaar_not_available` and `bihar_domicile` take true / false / null. Approval checks admission legality only (date window, session age, trade entry qualification and result, capacity, ITICAT roll uniqueness, equivalence verification). Core identity fields and at least one complete qualification record with the eligibility level are still required to save. Email is still required before `DET_UPLOADED` / `SIDH_VERIFIED` (`EMAIL_REQUIRED_FOR_PORTAL`). The same upload requires both signed undertakings and the accepted declaration (`UNDERTAKING_REQUIRED`, `DECLARATION_REQUIRED`); approval may wait for them. `pwd_category`, `pwd_percentage` and `udid_number` may be null when `has_disability` is true. Admission list rows include `pending_details_count`; the detail includes `pending_details` labels and count. Both cover only admissions whose details can still be edited: `PENDING` / `CORRECTION_REQUIRED` / `APPROVED`, `portal_status` `NOT_TRACKED` or `SENT_BACK`, no PRN and not an ended enrollment. DET_UPLOADED, SIDH_VERIFIED and ended admissions read as complete.
- Each qualification record may also carry `result_type` (`MARKS`, `CGPA`, `GRADE`, `APPEARING`; absent = taken from the marks or CGPA), `grade`, `roll_code`, `qualification_name` (required for level `OTHER`) and `subject_marks`. `highest_qualification` and `institution_name` may be blank. Refusals: `422 SUBJECT_MARKS_REQUIRED` (Science and Mathematics marks of the 10th) and, on approval, `422 RESULT_AWAITED`.
- `POST /api/institutes/{id}/admissions/{admissionId}/decision` requires `decision_note` for every decision except `APPROVED` (correction, rejection, withdrawal, cancellation). An approval creates a `PROVISIONAL` enrollment and returns `fee_account`: `{status: OPENED, id}` when the trade's fee structure in force on the trainee's admission date opened the account, or `{status: PENDING_STRUCTURE}` with a `message` when no structure applied (audit `FEE_ACCOUNT_PENDING_STRUCTURE`). The fee account may be opened for a provisional or active enrollment; SIDH verification and PRN are still required to confirm enrollment as `ACTIVE`.
- `GET /api/institutes/{id}/admissions/{admissionId}` also returns `mis_code`, `trade_name`, `shift_name` and `unit_number`, so the review screen shows the full admitted-trainee detail. The 22-field SIDH checklist order is used for the Principal's View application and print; the stored form itself follows the nine-section baseline.
- `GET /api/institutes/{id}/enrollments` returns `status` (`PROVISIONAL`, `ACTIVE`, `COMPLETED`, `WITHDRAWN`, `CANCELLED`), `confirmed_at`/`confirmed_by`/`confirmed_by_username`, `portal_status`/`portal_return_stage`, `fee_account_id` and `fee_account_status` (`OPEN`, `CLOSED` or `PENDING_STRUCTURE`), and accepts the filter `fee_account=PENDING_STRUCTURE` or a comma-separated `status` filter.
- `POST /api/institutes/{id}/enrollments/{enrollmentId}/fee-account` (`fees.sensitive`, Principal-only) also opens an account for an enrollment that ended without one, only with a `recovery_reason` (`422 FEE_ACCOUNT_RECOVERY_REASON_REQUIRED` otherwise); the reason is stored as `student_fee_accounts.opening_reason` and audited as `FEE_ACCOUNT_RECOVERY_OPENED` (normal openings: `FEE_ACCOUNT_OPENED`).
- `POST /api/institutes/{id}/enrollments/{enrollmentId}/fee-account`: `fee_structure_id` is optional. The server applies the trade's activated structure (current or superseded) in force on the admission date (latest `effective_from`, then version); a different id returns `422 FEE_STRUCTURE_NOT_APPLICABLE`, and none in force returns `422 FEE_ACCOUNT_NOT_ELIGIBLE`. Approval uses the same rule. `GET .../fee-accounts/{accountId}` and `GET .../enrollments/{enrollmentId}/fee-account` return `opening_reason`.
- `POST /api/institutes/{id}/fee-structures` assigns `version_no` automatically (the trade's highest version + 1) when it is not sent.
- Fee structure lifecycle: `POST /api/institutes/{id}/fee-structures/{structureId}/update` edits a DRAFT (same fields as create, including `items`; its CTS trade cannot change — `422 FEE_STRUCTURE_TRADE_IMMUTABLE`); `.../delete` removes a DRAFT; `.../withdraw` returns an ACTIVE structure whose `effective_from` is still ahead to DRAFT. `POST .../activate` accepts a future `effective_from`: activation is scheduled by the admission-date rule, so earlier admission dates keep the earlier structure. Only a draft whose `effective_to` has passed is refused (`422 FEE_STRUCTURE_NOT_EFFECTIVE`); a draft using an inactive fee head is refused (`422 FEE_STRUCTURE_HEAD_INACTIVE`). `GET .../fee-structures` retires an ACTIVE structure whose `effective_to` has passed, and adds `fee_head_id` to each `fee_items` line and `not_yet_effective` to each row.
- `POST /api/institutes/{id}/fee-heads/{headId}/update` (`fees.sensitive`) edits `head_code`, `head_name`, `description` and `status` (`ACTIVE` or `INACTIVE`).
- One payment may carry several `allocations` (one per charge); their total must equal the amount, and the amount may not exceed the account's total outstanding (ledger balance before the payment) — `422 PAYMENT_VALIDATION_FAILED` otherwise, even when each charge has room. The payment form applies the amount to the outstanding charges oldest first and shows the split before posting; it posts one receipt.
- Admission capture requires an actual `admitted_on` no later than today in India, not before a known intake opening and not after the intake's effective closing date (`422 INVALID_ADMISSION_DATE` on create, correction and approval); `recorded_admission_reference` is optional. A full batch returns `409 SEAT_CAPACITY_REACHED`. Duplicate trainee values return `409 MOBILE_IN_USE`, `EMAIL_IN_USE`, `UID_IN_USE` or `SRN_IN_USE` with `error.details.fields`.
- `GET|POST /api/institutes/{id}` reads (`institute.view`) or updates (`institute.manage`) the institute profile; `mis_code` is read-only (`422 MIS_CODE_READ_ONLY`).
- `GET /api/me` includes `first_institute_setup_available`. It is true only for a verified, active user whose one-time first-institute setup is authorised (within 24 hours), unconsumed, and who has no Principal membership. The UI uses it to show the Institute setup entry on the Overview and in the menu; `POST /api/institutes/initial` still enforces the same rule and consumes the authorisation atomically.
- `POST /api/institutes/{id}/fee-waivers/{waiverId}/decision` accepts an optional `next_due_date` with an approval, like charge adjustments; it is required (`422 NEXT_DUE_DATE_REQUIRED`) when a balance remains and the account has no due date.
- `POST /api/institutes/{id}/fee-accounts/{accountId}/close` closes an OPEN account only when its ledger balance is zero and it has no next due date. `POST .../reopen` (`fees.sensitive`) needs a `reason`. A normally closed (settled) account reopens without a due date; a legacy CLOSED account with an outstanding debit needs a valid `next_due_date` (`422 NEXT_DUE_DATE_REQUIRED`), and a date on a settled account is refused (`409 DUE_DATE_BALANCE_MISMATCH`). The reason is kept in `fee_due_updates` (both dates NULL for a settled reopen).
- An admission's `student.highest_qualification` may be omitted; it is derived from the recorded qualification cards. If supplied, it must equal the highest recorded level (the 12th / Diploma tie goes to the later passing year, the first card on a tie); otherwise the save is refused with `422 HIGHEST_QUALIFICATION_MISMATCH`.
- The navigation shows only modules the active membership can view. Operation grants do not imply a view grant: an Administrator needs the matching explicit `*.view` permission as well (for example `fees.manage` does not include `fees.view`).
- `POST /api/institutes/{id}/trade-units/{unitId}/affiliation` requires `reason` and writes affiliation history; `GET .../affiliation-history` reads it.
- `POST /api/institutes/{id}/enrollments/{enrollmentId}/status` accepts `WITHDRAWN`/`CANCELLED` for a provisional or active enrollment and `COMPLETED` only for a confirmed active enrollment with passing results for every required Course Year. Completing a provisional record returns `409 ENROLLMENT_NOT_CONFIRMED`. It returns `fee_account` (`id`, `account_status`, `balance`) and a `message`; ending an enrollment never closes or refunds the fee account.
- Exam attempts and corrections accept only declared results (`PASS`, `FAIL`, `ABSENT`) with `result_declared_on` (`422 RESULT_NOT_DECLARED`).
- `POST /api/institutes/{id}/admissions/{admissionId}/portal-status` accepts `portal_status` (`SENT_BACK`, `DET_UPLOADED`, `SIDH_VERIFIED`), `portal_reference`, optional/required SRN and `prn`. Only an institute-approved admission can advance officially. The normal order is `NOT_TRACKED` → `DET_UPLOADED` (with SRN) → `SIDH_VERIFIED` (with PRN); skipping DET upload returns `409 INVALID_PORTAL_TRANSITION`. A withdrawn or cancelled enrollment is refused with `409 ENROLLMENT_ENDED`, and an eligibility result still recorded as Appearing with `422 RESULT_AWAITED`. A `SENT_BACK` observation requires `portal_return_stage` `DET` or `SIDH` (`422 RETURN_STAGE_REQUIRED` otherwise) and leaves the enrollment provisional. Recording `SIDH_VERIFIED` with the official PRN activates a provisional enrollment and stores `confirmed_at`/`confirmed_by`.
- `POST /api/institutes/{id}/admissions/{admissionId}/resubmit` edits a pending or locally returned (`CORRECTION_REQUIRED`) application before institute approval, and an `APPROVED` admission whose details can still be corrected: `portal_status` `NOT_TRACKED` before the first DET upload, or `SENT_BACK` after an official return, with no PRN. A pending/returned edit returns the application to `PENDING` review; an approved edit stays `APPROVED` and keeps its provisional enrollment and fee account. The response reports the resulting `admission_status` and the approved edit is audited as `ADMISSION_UPDATED_AFTER_APPROVAL`. Once DET has uploaded or SIDH has verified without a `SENT_BACK`, the local edit is refused with `OFFICIAL_ADMISSION_LOCKED`. An approved edit can correct the eligibility qualification; the trade-entry checks and the awaited-result rule run again, but there is no separate `APPROVED_ELIGIBILITY_LOCKED` refusal. It cannot move the admission date to one under another fee structure (`409 ADMISSION_DATE_FEE_STRUCTURE_MISMATCH`), an ended enrollment returns `409 ENROLLMENT_ENDED`, and a returned record keeps its portal state until the corrected record is uploaded again. It preserves shared trainee details and admission-date corrections follow the same nonfuture and known-opening checks.
- `GET /api/institutes/{id}/admissions/{admissionId}/history` returns `data.review_history` and `data.portal_history`, including historical portal observations and legacy resubmission resets.
- `POST /api/institutes/{id}/admissions/{admissionId}/decision` checks local eligibility and available capacity again before creating the provisional enrollment. SIDH verification and PRN are not prerequisites for institute approval; they are prerequisites for the enrollment to become confirmed `ACTIVE`.

## Register lists and paging

- `GET /api/institutes/{id}/admissions`, `/enrollments` and `/fee-accounts` return only the columns the registers and pickers show (name, mobile, SRN, batch, dates, statuses, PRN, balance). Aadhaar, date of birth, parents, email, address and qualification-certificate details are not in any list.
- `GET /api/institutes/{id}/admissions/{admissionId}` (`admission.view`) returns one admission with the trainee's full details; the Edit application form loads it when an application is chosen. `ADMISSION_NOT_FOUND` (404) for an unknown id; another institute gets `FORBIDDEN` (403).
- Paging: add `?limit=1..100&offset=N&q=text`. The response is `{data, total, limit, offset}`; `q` is matched on the server against name, mobile, SRN, PRN, batch code and status (fee accounts: name, mobile, SRN, status), so search covers every record. Without `limit` the full list is returned as before; form pickers use that. Invalid paging values give `VALIDATION_FAILED` (422).
- Status filters: admissions accept `admission_status` and `portal_status`, enrollments `status`, fee accounts `account_status`, each a comma-separated list of codes (for example `admission_status=PENDING,CORRECTION_REQUIRED` or `status=PROVISIONAL,ACTIVE`); other values give `VALIDATION_FAILED`. Form pickers use them with `limit=20` and the typed text, so a picker never downloads the whole list and its search covers every matching record.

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

Shared error codes used by the kernel/helpers (the full catalogue, including module-specific codes, is in [ERROR_CODES.md](ERROR_CODES.md)):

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
`GET /api/institutes/{id}/batches` returns `unit_number`, `unit_strength`, `affiliation_order_number` and effective `seat_capacity` alongside approved counts and existing eligibility fields. Capacity equals the linked CTS trade unit strength. Admission creation and approval recheck capacity under the batch lock. No batch-specific seat limit, seat-matrix evidence or instructor IPRN fields or POST endpoint are used.

## ITSU mapping and batch capacity
- `POST /api/institutes/{id}/itsu` creates an active mapping for an eligible affiliated trade unit and active shift. No separate unit-shift approval fields or endpoint are used.
- Trade-unit `affiliation_status` uses `PENDING`, `AFFILIATED`, `SUSPENDED` or `DEAFFILIATED`; only `AFFILIATED` with an order number is eligible for ITSU creation, batch creation/activation and admission. ITSU/batch GET responses expose that state and reference. Batch creation, activation and admission capture/approval enforce `AFFILIATED` plus reference under their transaction locks. Eligible `seat_capacity` is zero while affiliation is pending/suspended; approved historical admission counts are unchanged.
- Existing databases: preview with `php backend/bin/upgrade-itsu-schema.php`, then explicitly apply with `--apply`. That upgrade **removes** five retired per-mapping approval columns; it does not add approval fields, and it does not set rows to `PENDING`. Existing ITSU mappings and all remaining fields are retained.

## Admission source rows
Removed. The former "Imported admission list" feature (source-list import CLI, `admission_import_rows`, `/admissions/imports` API and the Admissions tab) was removed on 01.12.2026. Existing databases are migrated with `php backend/bin/upgrade-remove-admission-import.php` (preview) and `--apply <backup-dir>`, which backs up the rows to JSON outside the repository before dropping the table; admissions, students, enrollments and fees are untouched.
Where a calendar opening is NULL, no opening date is invented. Closing dates, future dates and published opening dates are enforced on create, correction and approval.
