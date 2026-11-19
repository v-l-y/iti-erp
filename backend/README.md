# Backend API

PHP 8.2+ API using PDO and the proposed consolidated MySQL DDL in `database/schema.sql`. No package dependency or automatic schema modification.

## Request flow

`public/index.php` is the entry point and loads `src/app.php`. The app loader loads domain classes in dependency order. `ApiKernel` prepares the request through middleware, matches a module route group from `ApiRoutes`, and sends it to a controller. Module instances receive the PDO connection and immutable request context through their constructors. Shared request, response, security, validation, audit, authorization and database services are classes under `src/Core`.

```text
Request -> Router -> Middleware -> Controller -> PDO database -> JSON response
```

The structure stays framework-like without adding a framework or ORM. API/domain code is grouped under class-based modules in `src/Modules/Auth`, `src/Modules/Institute`, `src/Modules/Academic`, and `src/Modules/Fees`. `bootstrap.php` only loads shared classes; it defines no global API helper functions.

```text
backend/
|-- bin/                 # Trusted CLI account and permission commands
|-- database/            # MySQL schema
|-- public/              # HTTP entry point and PHP development router
|-- routes/              # API route groups
`-- src/
    |-- Controllers/     # Auth, health and module controllers
    |-- Core/            # Kernel, request, router, database and shared services
    |-- Middleware/      # CORS, preflight and session checks
    |-- Modules/         # Auth, Institute, Academic and Fees logic
    `-- app.php          # Loads API modules for the HTTP app
```

## Run locally

1. Create the database and apply `database/schema.sql`.
2. Export the settings from `.env.example`. Use distinct random values for `AUTH_HMAC_KEY` and `CSRF_SECRET`, each at least 32 characters.
3. From the repository root, start PHP:

   ```sh
   php -S 127.0.0.1:8080 -t backend/public backend/public/router.php
   ```

4. Set frontend `VITE_API_BASE_URL=http://127.0.0.1:8080`.

Local HTTP requires `APP_ENV=development`. Production uses a Secure, host-only `__Host-iti_session` cookie and HTTPS. `APP_ORIGIN` must exactly match the frontend origin.

## Schema installation and safe upgrades

**Fresh, empty database:** apply `database/schema.sql` once. Do not subsequently run the dated upgrade scripts on that fresh schema: they are for databases built from older versions.

**Existing database:** first run the read-only preflight `php backend/bin/schema-upgrade-check.php` against the configured database; it exits 0 when expected definitions are present and 2 when an upgrade is required. Take a tested backup and capture `SHOW CREATE TABLE students`, `SHOW INDEX FROM students`, and `SHOW CREATE TABLE fee_payments` before changing anything. Confirm which upgrades are already applied. Run only the missing scripts in `database/migrations/` in the appropriate order. In particular:

- `20261119_admission_review.sql` adds admission review history to older installations. Fresh schema already has this table.
- `20261119_student_identity_scope.sql` changes student contact fields to nonunique tenant indexes and scopes UID/APAAR uniqueness to each institute; it does not modify or merge student records.
- `20261119_payment_idempotency.sql` adds nullable request fingerprints and original posting balances. Legacy payments keep NULL values, so their old idempotency keys intentionally return conflict rather than guessing a prior request.
- `20261119_fee_due_reconciliation.sql` adds the WAIVER and ADJUSTMENT history-source enum values needed before deploying the updated financial workflow code.

Verify actual index definitions and new columns after each script. MySQL DDL implicitly commits, so do not assume a transaction will undo a partial upgrade. Never run a fresh-schema import, reset, DROP or TRUNCATE against an existing database.

**Payment retry contract (after the new schema and backend are both deployed):** an identical canonical request with the same key returns the original payment ID, receipt number and posting-time balance with `replayed: true`. Different payload/account with the same key returns 409. Existing, pre-upgrade payment keys cannot be safely replayed. Keep the unique `(institute_id, idempotency_key)` constraint, and verify concurrent requests against a local test database before deploying.

**Financial consistency rules:** Approved waivers/adjustments reconcile the fee account's next due date after posting. Reversal execution accepts an optional `next_due_date` and requires it when a newly outstanding debit has no existing due date. Executing a reversal can reopen a previously closed account and writes a REVERSAL due-update record. All three workflows serialize on the fee account row. Do not execute these updated financial routes against a database that lacks the new history enum values.

**Existing trainee reuse:** New admissions may supply `reuse_student_id` for a previously recorded trainee in the same institute. The submitted identity/profile details must match the stored record; an active enrollment or pending admission blocks re-admission. Reusing a phone number or email does not assert identity. For an existing non-null UID, explicit trainee selection is required. The existing student record and its historical admissions are preserved.

**Verification status:** GitHub source inspection alone does not establish that migrations, local API tests, parallel payment requests or browser journeys passed. Execute those against the locally configured database and record their results before release.

## Routes

| Method | Path | Workflow |
|---|---|---|
| GET | `/api/health` | Process health |
| POST | `/api/auth/activate` | Consume an invitation and activate the account |
| POST | `/api/auth/login` | Create opaque authenticated session |
| GET | `/api/auth/csrf` | Retrieve the session-bound CSRF token |
| GET | `/api/me` | Read user, institute memberships, role and permissions |
| POST | `/api/auth/logout` | Revoke current session |
| POST | `/api/auth/password-reset` | Consume reset token, change password, revoke sessions |
| POST | `/api/institutes/initial` | Atomically create authorized Principal's first institute |
| GET/POST | `/api/institutes/<id>/memberships` | List active members or grant an activated user the Administrator role (`users.manage`; Principal grant authority) |
| POST | `/api/institutes/<id>/memberships/<membership-id>/revoke` | Revoke another Administrator membership with an audited reason |
| GET/POST | `/api/master/cts-trades?institute_id=<id>` | Read/create global CTS trades; writes require `masters.manage` |
| GET/POST | `/api/master/shifts?institute_id=<id>` | Read/create global shifts; writes require `masters.manage` |
| POST | `/api/master/{cts-trades|shifts}/<id>/status?institute_id=<id>` | Activate or deactivate a shared master; existing institute records are retained |
| GET/POST | `/api/institutes/<id>/trade-units` | Read/create institute trade units |
| GET/POST | `/api/institutes/<id>/itsu` | Read/create institute ITSU registrations |
| POST | `/api/institutes/<id>/{trade-units|itsu}/<record-id>/status` | Activate/deactivate an institute unit or ITSU while retaining history |
| GET/POST | `/api/institutes/<id>/academic-years` | Read shared Academic Year records; creation requires `masters.manage` because the records are common across institutes |
| GET/POST | `/api/institutes/<id>/batches` | Read/create batches linked to ITSU and Academic Year |
| POST | `/api/institutes/<id>/batches/<batch-id>/status` | Transition a planned batch to active/cancelled, or an active batch to completed/cancelled |
| GET/POST | `/api/institutes/<id>/course-years` | Read/create institute batch Course Year plans and training dates |
| POST | `/api/institutes/<id>/course-years/<course-year-id>/dates` | Change training dates with a required reason and retained history |
| GET | `/api/institutes/<id>/course-year-date-history` | Read institute Course Year date changes |
| GET/POST | `/api/institutes/<id>/admissions` | Read/create admission applications and student records |
| POST | `/api/institutes/<id>/admissions/<admission-id>/decision` | Request correction or approve/reject/withdraw/cancel a pending admission; approval creates enrollment atomically |
| POST | `/api/institutes/<id>/admissions/<admission-id>/resubmit` | Resubmit corrected trainee data without changing the original batch or Academic Year |
| GET | `/api/institutes/<id>/admissions/<admission-id>/history` | Read admission submission, correction and decision history |
| GET | `/api/institutes/<id>/enrollments` | Read institute-scoped enrollments created when an admission is approved |
| POST | `/api/institutes/<id>/enrollments/<enrollment-id>/status` | Complete after required Course Years pass, or record withdrawal/cancellation with a reason |
| GET/POST | `/api/institutes/<id>/enrollments/<enrollment-id>/exams` | Read/create main and supplementary attempts with subject results |
| POST | `/api/institutes/<id>/enrollments/<enrollment-id>/exams/<attempt-id>/subjects/<subject-id>/correction` | Correct the latest paper result on an active enrollment with before/after history |
| GET | `/api/institutes/<id>/exam-records` | Read institute-scoped subject outcomes and attempt summaries |
| POST | `/api/institutes/<id>/enrollments/<enrollment-id>/certificate` | Create NOT_ISSUED certificate record |
| POST | `/api/institutes/<id>/enrollments/<enrollment-id>/certificate/issue` | Issue certificate after passing eligibility check |
| GET | `/api/institutes/<id>/certificate-records` | Read institute-scoped CTS certificate register |
| GET/POST | `/api/institutes/<id>/fee-heads` | Read/create fee heads |
| GET/POST | `/api/institutes/<id>/fee-structures` | Read/create trade-specific fee structure drafts |
| POST | `/api/institutes/<id>/fee-structures/<structure-id>/activate` | Activate a structure and retire its current active version |
| GET | `/api/institutes/<id>/fee-accounts` | Read account/ledger balances |
| GET | `/api/institutes/<id>/fee-accounts/<account-id>` | Read account summary, charges, payments, receipts, ledger and due-date history |
| GET/POST | `/api/institutes/<id>/enrollments/<enrollment-id>/fee-account` | Read/open account and post initial charges |
| POST | `/api/institutes/<id>/fee-accounts/<account-id>/payments` | Post allocated payment, receipt, ledger and cash movement atomically |
| GET | `/api/institutes/<id>/fee-accounts/<account-id>/receipts` | Read receipt history |
| GET | `/api/institutes/<id>/fee-payments` | Read institute-scoped payment and receipt register |
| GET | `/api/institutes/<id>/fee-receipts` | Read institute-wide receipt snapshots |
| GET | `/api/institutes/<id>/fee-ledger` | Read institute-wide fee ledger history |
| POST | `/api/institutes/<id>/fee-accounts/<account-id>/close` | Close a settled account |
| POST | `/api/institutes/<id>/fee-accounts/<account-id>/reopen` | Reopen account with outstanding due date and reason |
| POST | `/api/institutes/<id>/fee-accounts/<account-id>/due-date` | Record a manual next due date change |
| GET | `/api/institutes/<id>/cash-drawers` | Read drawer history |
| GET | `/api/institutes/<id>/cash-drawer-movements` | Read institute cash inflows, outflows and manual adjustments with reasons |
| POST | `/api/institutes/<id>/cash-drawers/open` | Open a collector drawer |
| POST | `/api/institutes/<id>/cash-drawers/close` | Reconcile and close drawer |
| POST | `/api/institutes/<id>/cash-drawers/adjustments` | Post manual cash-in/cash-out movement |
| POST | `/api/institutes/<id>/fee-adjustments` | Request charge adjustment |
| POST | `/api/institutes/<id>/fee-adjustments/<id>/decision` | Approve/reject adjustment and post ledger entry |
| POST | `/api/institutes/<id>/fee-waivers` | Request waiver |
| POST | `/api/institutes/<id>/fee-waivers/<id>/decision` | Approve/reject waiver and allocate to charges |
| POST | `/api/institutes/<id>/fee-refunds` | Request refund against available account credit |
| POST | `/api/institutes/<id>/fee-refunds/<id>/approve` | Approve/reject refund |
| POST | `/api/institutes/<id>/fee-refunds/<id>/pay` | Disburse refund and post ledger/cash movement |
| POST | `/api/institutes/<id>/payment-reversals` | Request payment reversal |
| POST | `/api/institutes/<id>/payment-reversals/<id>/decision` | Approve/reject reversal |
| POST | `/api/institutes/<id>/payment-reversals/<id>/execute` | Reverse payment, void receipt, post ledger/cash movement |
| GET | `/api/institutes/<id>/{fee-adjustments\|fee-waivers\|fee-refunds\|payment-reversals}` | Read institute-scoped review queues for those fee workflows |

Cookie-authenticated mutations require the configured origin and `X-CSRF-Token`. Institute operations require active membership and an explicit role-permission grant. Core reads use `institute.view`; institute core writes use `institute.manage`; shared master writes, including Academic Year creation, use `masters.manage`; membership reads/writes use `users.manage` and only a Principal can grant/revoke Administrator memberships. Module routes use `admission.*`, `examination.*`, `certificate.issue`, and `fees.*` grants. Missing grants deny access. There are no default grants; trusted operators can explicitly grant/revoke catalog codes with `php backend/bin/role-permission.php <grant|revoke> <PRINCIPAL|ADMINISTRATOR> <permission-code>`.

## Trusted Principal invitation

Run `php backend/bin/invite-principal.php <email> <display-name>` from a trusted server shell. It creates an invitation, one-time setup authorization and fixed Principal/Administrator role records. It prints the invitation token once; deliver it through a trusted channel. Only the token hash is stored.

For password recovery, run `php backend/bin/issue-password-reset.php <email>` from a trusted shell and deliver the one-time token. Explicit role grants can be managed with `php backend/bin/role-permission.php <grant|revoke> <PRINCIPAL|ADMINISTRATOR> <permission-code>`.

## Remaining contract gaps

Course-year plans, institute-managed training dates and date-change history are stored against institute batches; the ERP does not administer DGT calendar publications. APAAR consent remains outside the current DDL. Manual cash drawer adjustments require and retain a reason. Fee-account close/reopen and pending financial status reads are implemented. Apply the consolidated `database/schema.sql` before using the new course-year routes.

## Errors and request validation

Uncaught PHP errors, exceptions, `TypeError`s and database failures pass through the global API error handler. Clients receive a stable JSON error code, safe message and request ID; diagnostic details stay in the server log. Database constraint conflicts return `409`, database connection failures return `503`, and unexpected failures return `500`. Malformed or non-object JSON returns `400`; request bodies over 1 MB return `413`.

Every module request body passes shared structure checks for field names, nesting depth, collection size, text size and finite numbers. Each module then applies its field and business rules; Institute Setup, Academic Year and Batch creation also use the shared required/type/length/range/date/email/pattern/allowed-value rule definitions. Validation failures return `422` and may include `error.details.fields`, keyed by field name. The frontend API client exposes field errors as `error.validationErrors` and the request ID as `error.requestId`.

