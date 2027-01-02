# Backend API

PHP 8.2+ API (deployment baseline PHP 8.3) using PDO and the consolidated fresh-install MySQL/MariaDB DDL in `database/schema.sql` (tested on MariaDB 10.4+; see DEPLOYMENT.md). The only Composer package is `phpmailer/phpmailer` (see `composer.json`) for the email outbox and account emails; when `vendor/` is absent, `EmailService` falls back to native `mail()`. Run `composer install` in `backend/` where email delivery must use SMTP. The API makes no automatic schema modification at request time.

## Request flow

`public/index.php` is the entry point and loads `src/app.php`. The app loader loads domain classes in dependency order. `ApiKernel` prepares the request through middleware, matches a module route group from `ApiRoutes`, and sends it to a controller. Module instances receive the PDO connection and immutable request context through their constructors. Shared request, response, security, validation, audit, authorization and database services are classes under `src/Core`.

```text
Request -> Router -> Middleware -> Controller -> PDO database -> JSON response
```

The structure stays framework-like without adding a framework or ORM. API/domain code is grouped under class-based modules in `src/Modules/Auth`, `src/Modules/Institute`, `src/Modules/Academic`, `src/Modules/Student`, `src/Modules/Fees`, and `src/Modules/Core` (audit report). Examination and certificate handlers live under `src/Modules/Academic` (for example `ExaminationApi.php`); there is no separate `Examination` directory. `src/Modules/DashboardApi.php` serves the dashboard summary. Bulk operations are split under `src/Modules/Academic`: `BulkOperationsApi.php` runs and reports queued operations, `BulkAdmissionImportApi.php` reads the admission CSV, and `BulkFeeOperationsApi.php` queues and processes fee rows. `bootstrap.php` only loads shared classes; it defines no global API helper functions.

```text
backend/
|-- bin/                 # Trusted CLI bootstrap, recovery fallback and schema upgrade commands
|-- composer.json        # PHP dependency manifest (phpmailer/phpmailer)
|-- database/            # MySQL schema and test seed data
|-- public/              # HTTP entry point and PHP development router
|-- routes/              # API route groups
|-- tests/               # PHP test fixtures, data seeds and DB test scripts
`-- src/
    |-- Controllers/     # Auth, health and module controllers
    |-- Core/            # Kernel, request, router, database and shared services
    |-- Middleware/      # CORS, preflight and session checks
    |-- Modules/         # Auth, Institute, Academic, Student, Core, Fees and the dashboard API
    `-- app.php          # Loads API modules for the HTTP app
```

## Run locally

1. Create the empty database and apply the consolidated schema:

   ```powershell
   php backend/bin/create-db.php
   php backend/bin/apply-schema.php
   ```

   `apply-schema.php` reads the target from `backend/.env`, requires typing `APPLY <database-name>`, and refuses to run if that database already contains tables or views. It is for fresh databases only.
2. Export the settings from `.env.example`. Use distinct random values for `AUTH_HMAC_KEY` and `CSRF_SECRET`, each at least 32 characters.
3. From the repository root, start PHP:

   ```sh
   php -S 127.0.0.1:8080 -t backend/public
   ```

4. Open `http://127.0.0.1:8080/api/health` to check that the API responds.
5. Leave `VITE_API_BASE_URL` unset; Vite proxies `/api` to `http://127.0.0.1:8080`. Set it only when the API is on a different origin, and then `APP_ORIGIN` must match the frontend origin.

Local HTTP requires `APP_ENV=development`. Production uses a Secure, host-only `__Host-iti_session` cookie and HTTPS. `APP_ORIGIN` must exactly match the frontend origin.

## Mutating API test suites

The API, student, and permission-policy suites modify application data. Run them only against a dedicated disposable database such as `iti_erp_test`, with the backend started using `APP_ENV=testing` and `DB_NAME` set to that database. Set `TEST_DB_NAME` to the same value and `TEST_DB_DISPOSABLE=1` in the test process. The test scripts verify the backend health response reports the exact name before making requests; otherwise they stop. The permission test fixture CLI independently checks those settings before touching the database. Discard/recreate the disposable database after a test run.

The permission-policy suite also creates then removes its second institute, and revokes the exact injected Administrator grants. The student test temporarily revokes each Student read grant and restores it after checking the matching endpoint returns `403 FORBIDDEN`.

## Schema installation and safe upgrades

**Fresh, empty database:** apply `database/schema.sql` once. The consolidated schema includes the definitions previously introduced by the dated migration files.

**Existing database:** run the read-only preflight `php backend/bin/schema-upgrade-check.php`; it compares the required table inventory from `schema.sql` and checks critical indexes/columns. It exits 0 when those checks pass and 2 when an upgrade is needed; it is not a complete column-by-column schema diff. Before changing an existing database, take and verify a backup and apply the pending numbered migrations with `php backend/bin/migrate.php` (DEPLOYMENT.md, section 6). Do not import the fresh schema over an existing database, or reset, DROP, or TRUNCATE it.

**Payment retry contract (after the new schema and backend are both deployed):** an identical canonical request with the same key returns the original payment ID, receipt number and posting-time balance with `replayed: true`. Different payload/account with the same key returns 409. Existing, pre-upgrade payment keys cannot be safely replayed. Keep the unique `(institute_id, idempotency_key)` constraint, and verify concurrent requests against a local test database before deploying.

**Financial consistency rules:** Approved waivers/adjustments reconcile the fee account's next due date after posting. Reversal execution accepts an optional `next_due_date` and requires it when a newly outstanding debit has no existing due date. Executing a reversal can reopen a previously closed account and writes a REVERSAL due-update record. All three workflows serialize on the fee account row. Do not execute these updated financial routes against a database that lacks the new history enum values.

**Existing trainee reuse:** New admissions may supply `reuse_student_id` for a previously recorded trainee in the same institute. The submitted identity/profile details must match the stored record; an active enrollment or pending admission blocks re-admission. Mobile number and email are unique across this ERP database when recorded, but matching contact details alone do not establish identity. For an existing non-null UID, explicit trainee selection is required. The existing student record and its historical admissions are preserved.

**Verification status:** The preflight checks the required table inventory and selected critical definitions; it does not prove a full column-by-column match. Verify upgrades, local API behavior, parallel payment requests, and browser journeys against the locally configured database before release.

## Routes

| Method | Path | Workflow |
|---|---|---|
| GET | `/api/health` | Process health |
| POST | `/api/auth/activate` | Consume an invitation and activate the account |
| POST | `/api/auth/login` | Create opaque authenticated session |
| GET | `/api/auth/csrf` | Retrieve the session-bound CSRF token |
| GET | `/api/me` | Read user, institute memberships, role, permissions and `first_institute_setup_available` (true only while an authorised, unconsumed first-institute setup exists and the user has no Principal membership; discovery only, the setup endpoint re-checks it) |
| POST | `/api/auth/logout` | Revoke current session |
| POST | `/api/auth/password-reset` | Consume reset token, change password, revoke sessions |
| POST | `/api/institutes/initial` | Atomically create authorized Principal's first institute |
| GET/POST | `/api/institutes/<id>/memberships` | List active members or create an Administrator account with a temporary password and institute-scoped permissions (`users.manage`; Principal authority) |
| GET/POST | `/api/institutes/<id>/memberships/<membership-id>/permissions` | Read or replace an Administrator's institute-scoped permission grants; Principal only |
| POST | `/api/institutes/<id>/memberships/<membership-id>/revoke` | Revoke another Administrator membership with an audited reason |
| POST | `/api/institutes/<id>/principal-invitations` | Principal creates a Principal invitation and chooses institute-scoped permissions (`users.manage`, Principal-only); handover occurs when the token is accepted |
| GET/POST | `/api/institutes/<id>` | Read (`institute.view`) or update (`institute.manage`) the institute profile; MIS code is read-only |
| GET | `/api/master/cts-trades?institute_id=<id>` | List global CTS trades |
| GET | `/api/master/shifts?institute_id=<id>` | List global shifts |
| GET/POST | `/api/institutes/<id>/trade-units` | Read the units of each trade by shift / record an affiliation order, which adds its ITSU |
| GET | `/api/institutes/<id>/itsu` | Read institute ITSU registrations |
| POST | `/api/institutes/<id>/itsu/<itsu-id>/status` | Activate/deactivate an ITSU while retaining history |
| POST | `/api/institutes/<id>/itsu/<itsu-id>/affiliation` | Change the affiliation status or order of one ITSU with a required `reason`; history and audit are written |
| GET | `/api/institutes/<id>/itsu/<itsu-id>/affiliation-history` | Read the ITSU's affiliation history |
| GET | `/api/institutes/<id>/academic-sessions` | Read the shared Academic Session master (read-only; maintained by CLI) |
| GET | `/api/institutes/<id>/academic-intakes` | Read shared Academic Intake records |
| GET | `/api/institutes/<id>/academic-intake-date-history` | Read Academic Intake calendar amendments and reasons |
| GET/POST | `/api/institutes/<id>/batches` | Read/create batches linked to ITSU and Academic Intake |
| POST | `/api/institutes/<id>/batches/<batch-id>/status` | Transition a planned batch to active/cancelled, or an active batch to completed/cancelled |
| GET | `/api/institutes/<id>/course-years` | Read institute batch Course Year plans and training dates (rows are created with the batch) |
| POST | `/api/institutes/<id>/course-years/<course-year-id>/dates` | Change training dates with a required reason and retained history |
| GET | `/api/institutes/<id>/course-year-date-history` | Read institute Course Year date changes |
| GET/POST | `/api/institutes/<id>/admissions` | Read/create admission records. The actual admission date must be nonfuture and within the intake's opening and effective closing dates; post-cutoff dates are refused (`INVALID_ADMISSION_DATE`). `recorded_admission_reference` is optional |
| POST | `/api/institutes/<id>/admissions/<admission-id>/portal-status` | Record the observed Bihar DET/SIDH status, reference and official PRN when verified (`admission.portal`) |
| POST | `/api/institutes/<id>/admissions/<admission-id>/decision` | Request correction or approve/reject/withdraw/cancel a pending admission. Approval checks local eligibility and available capacity under the batch lock, then creates enrollment. SIDH verification and PRN are **not** prerequisites for approval |
| POST | `/api/institutes/<id>/admissions/<admission-id>/resubmit` | Edit an eligible pending or returned application while retaining its original batch, intake and observed portal state |
| GET | `/api/institutes/<id>/admissions/<admission-id>/history` | Read admission submission, correction and decision history |
| GET | `/api/institutes/<id>/enrollments` | Read institute-scoped enrollments created when an admission is approved |
| POST | `/api/institutes/<id>/enrollments/<enrollment-id>/status` | Complete after required Course Years pass, or record withdrawal/cancellation with a reason |
| GET/POST | `/api/institutes/<id>/enrollments/<enrollment-id>/exams` | Read/create main and supplementary attempts with subject results |
| POST | `/api/institutes/<id>/enrollments/<enrollment-id>/exams/<attempt-id>/subjects/<subject-id>/correction` | Correct the latest paper result on an active enrollment with before/after history |
| GET | `/api/institutes/<id>/exam-records` | Read institute-scoped subject outcomes and attempt summaries |
| POST | `/api/institutes/<id>/enrollments/<enrollment-id>/certificate` | Create NOT_ISSUED certificate record |
| POST | `/api/institutes/<id>/enrollments/<enrollment-id>/certificate/issue` | Issue certificate after passing eligibility check |
| GET | `/api/institutes/<id>/certificate-records` | Read institute-scoped CTS certificate register |
| GET/POST | `/api/institutes/<id>/fee-heads` | Read/create the institute's additional fee heads |
| GET/POST | `/api/institutes/<id>/fee-structures` | Read/create fee structure drafts of a trade and session |
| GET | `/api/institutes/<id>/fee-global` | Read the fee DGT sets by trade category and session |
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
| GET | `/api/institutes/<id>/mailbox` | Read the college mailbox for fee reminders, without its password (Principal) |
| POST | `/api/institutes/<id>/mailbox` | Send a test email from the given mailbox and save it only if that works (Principal, step-up) |
| GET, POST | `/api/institutes/<id>/reminder-message` | Read or change the wording of fee reminders (Principal) |
| GET | `/api/institutes/<id>/message-senders` | Read the college SMS and WhatsApp settings, without their keys (Principal) |
| POST | `/api/institutes/<id>/message-senders/sms`, `/whatsapp` | Send a test message and save the setting only if it was accepted (Principal, step-up) |
| GET, POST | `/api/institutes/<id>/message-types`, `/<type-id>`, `/<type-id>/delete` | Read the college's saved messages (`admission.manage`); add, change or delete one (Principal) |
| GET | `/api/institutes/<id>/message-types/trainees` | List the trainees whose enrollment is running |
| POST | `/api/institutes/<id>/message-types/send` | Queue a message by `channel` (`EMAIL`, `SMS`, `WHATSAPP`) for one `enrollment_id`, or one `academic_session_id` and `cts_trade_id` (the group also needs `messages.bulk`): `type_id` with its `blanks`, or by email a free `subject` and `message` |
| GET | `/api/institutes/<id>/message-history` | Messages with their state, for `date_from` to `date_to` (default: the last 30 days) and optionally one `group` (`REMINDER`, `CUSTOM`, `ACCOUNT`): reminders (`fees.manage`), notices and other messages (`admission.manage`), account emails (`users.manage`) |
| GET | `/api/institutes/<id>/fee-reminders` | List everyone who owes fees now with their reminder state |
| POST | `/api/institutes/<id>/fee-reminders/send` | Queue the reminder by `channel` (`EMAIL`, `SMS`, `WHATSAPP`) for every trainee whose state for it is `READY`, out of one `academic_session_id` and `cts_trade_id` (both required), or only that of `account_id` |
| GET | `/api/institutes/<id>/cash-drawers` | Read drawer history |
| GET | `/api/institutes/<id>/cash-drawer-movements` | Read institute cash inflows, outflows and manual adjustments with reasons |
| POST | `/api/institutes/<id>/cash-drawers/open` | Open a collector drawer |
| POST | `/api/institutes/<id>/cash-drawers/close` | Reconcile and close drawer |
| POST | `/api/institutes/<id>/cash-drawers/adjustments` | Post manual cash-in/cash-out movement |
| GET, POST | `/api/institutes/<id>/fee-concessions`, `/<concession-id>/update` | Read the institute's fee concessions; add or change one (Principal) |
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

Cookie-authenticated mutations require the configured origin and `X-CSRF-Token`. Institute operations require active membership and an explicit permission grant. Principal and Administrator permissions are stored against the institute membership and do not affect the same account in other institutes. The bootstrap Principal receives the full permission set when creating the first institute. A Principal can create one active Administrator per institute, set its temporary password, select and later update its institute-scoped permissions; all active Administrator accounts must be revoked before a replacement can be created, and the new Administrator must change that password at first sign-in. Only the Principal (`users.manage`, Principal-only) can invite or replace the Principal for their own institute; an Administrator cannot obtain that authority through a grant. A replacement Principal must receive `institute.view` and `users.manage`.

## Trusted Principal invitation

The first Principal is provisioned with `php backend/bin/invite-principal.php <email> <username>` from a trusted server shell. It creates an invitation, one-time setup authorization and fixed Principal/Administrator role records. When that Principal creates the first institute, the full Principal permission set is assigned to that institute membership. After setup, the Principal creates Administrator accounts from **Users & permissions → Create Administrator**, enters username/email/temporary password, and selects institute-scoped permissions. The Administrator must change the temporary password before using other ERP features. An existing institute's **Principal** can invite/replace the Principal from the same screen; the old Principal remains active until the new invitation is accepted and the handover commits. An Administrator cannot perform this handover because `users.manage` is Principal-only.

## Global Academic Intake master

Academic Intake records are shared by all institutes and maintained by a trusted developer from the server shell. Use only verified DGT calendar dates and order references; do not guess dates. Run `php backend/bin/academic-intake.php --help` for syntax. Create syntax: `php backend/bin/academic-intake.php create <session> <pattern> <admission-start|-> <admission-end> <training-start> <training-end> <official-order-reference> [expected-AITT-period]`. `create` adds a DGT session and pattern (`REGULAR`, `BATCH_I`, or `BATCH_II`), with an optional expected AITT period; `list` shows existing entries; `update` revises admission/training dates and official reference while recording the previous and new values plus a reason in `academic_intake_date_history`; `status <id> <PLANNED|ACTIVE|COMPLETED> <reason>` changes availability and records the reason in the same history.

The former "Imported admission list" feature (source-list import CLI, `admission_import_rows`, `/admissions/imports` API and the Admissions tab) was removed on 01.12.2026. The `update` command expects `<id> <admission-start|-> <admission-end> <training-start> <training-end> <new-order-reference> <reason>`.
For a forgotten password, the user contacts the ERP developer and provides their account email or username. The developer verifies the account and issues a one-time token from the trusted server shell with `php backend/bin/issue-password-reset.php <email-or-username>`, then delivers it through a trusted channel. The user enters that token on the reset screen and sets a new password. Tokens expire after 30 minutes; only their hashes are stored, and issuing a new token invalidates an older unused token.

## Development master data (verified DGT sources)

A fresh development database used by the end-to-end tests is seeded with these commands. Every value comes from the cited official document; do not add trades or dates that are not verified.

| Record | Values | Source |
| --- | --- | --- |
| Shifts 1, 2, 3, 6, 7, 8 | 1-3 for 1-/2-year trades and 6-month session I; 6-8 for 6-month session II | DGT CTS Training Calendar 2026 (08.05.2026), Annexure-II row 14 |
| Electrician | DGT/1001, 24 months, unit 20, 10th with Science and Mathematics, minimum age 14 | [Electrician CTS 2.0 NSQF-4](https://www.dgt.gov.in/sites/default/files/2024-01/Electrician_CTS2.0_NSQF-4.pdf), p. 11 |
| Fitter | DGT/1002, 24 months, unit 20, 10th with Science and Mathematics, minimum age 14 | [Fitter CTS 2.0 NSQF-4](https://dgt.gov.in/sites/default/files/2023-12/Fitter_CTS2.0_NSQF-4_0.pdf), p. 13 |
| Mechanic Diesel | DGT/1006, 12 months, unit 24, 10th with Science and Mathematics, minimum age 14 | [Mechanic Diesel CTS 2.0 NSQF-3](https://dgt.gov.in/sites/default/files/Mechanic%20Diesel_CTS2.0_NSQF-3.pdf), p. 11 |
| Data Entry Operator | DGT/2015, 6 months, unit 24, 10th pass, minimum age 14 | [Data Entry Operator CTS 2.0 NSQF-3](https://dgt.gov.in/sites/default/files/2024-01/Data%20Entry%20Operator_CTS2.0%20NSQF-3.pdf), p. 10 |
| 2026 REGULAR / BATCH_I | closing 08.08.2026, extended to 15.10.2026 (final); training 10.08.2026 to 29.05.2027 / 19.12.2026; AITT June/July 2027 | Calendar pp. 2 and 6; DGT order dated 09.10.2026 |
| 2026 BATCH_II | closing 18.01.2027; training 25.01.2027 to 29.05.2027; AITT June/July 2027 | Calendar pp. 6 and 8 |
| 2026-27 SIDH trainee verification | Last date 08.01.2027; Aadhaar eKYC or Nodal ITI (non-Aadhaar) through the ITI approver login; unverified profile deactivated | DGT order dated 16.12.2026 [77713]; DGT order dated 31.12.2026 confirms this date while extending migration and instructor mapping to 04.01.2027 at ₹1,000/trainee and ₹1,50,000/ITSU |
| 2025 REGULAR | last admission date 17.10.2025; training 01.09.2025 to 16.06.2026; AITT July 2026 (practicals 06-10.07.2026, result 10.08.2026) | DGT letter DGT-MIS011/1/2025-O/o DIR (TC) [71015] dated 13.07.2026 para 2; AITT 2026 tentative and Revised (3.0) schedules MSDE-18011/08/CTS/CTS/Dec-21/2021-TTC ("last date of the training session (i.e. 16 June 2026)"); session start = the 01.09.2025 age reference date of the CTS 2025 SIDH checklist ("first day of academic session" in the curricula) |

### Production master data (iti-erp.in, entered 01.12.2026)

Re-read from the official PDFs on 01.12.2026 before entry; every value matched the table above.

| Record | Entered | Source (page) |
| --- | --- | --- |
| Shifts 1, 2, 3 ("Shift 1" to "Shift 3") | Only the shift numbers are official; the names repeat the number | Calendar 2026 Annexure-II row 14, PDF p. 16. Shifts 6, 7, 8 apply only to 6-month Batch II trades. They were not entered because the ITI has no 6-month trade. |
| Electrician | DGT/1001, Two Years, unit 20, 10th with Science and Mathematics (or same-sector vocational subject), 14 years | Electrician CTS 2.0 NSQF-4, revised July 2022, PDF p. 11 |
| Fitter | DGT/1002, Two Years, unit 20, same qualification and age | Fitter CTS 2.0, revised July 2022, PDF p. 13. The table on that page says NSQF Level 5 while the cover says Level 4; the ERP does not store NSQF level. |
| Mechanic Diesel | DGT/1006, One Year, unit 24, same qualification and age | Mechanic Diesel CTS 2.0 NSQF-3, revised July 2022, PDF p. 11 |
| 2026 REGULAR intake | Original values: admission closing 08.08.2026, training 10.08.2026 to 29.05.2027, AITT June/July 2027, no published opening date. Then updated to closing 15.10.2026 (final), with the original values kept in `academic_intake_date_history`. Status ACTIVE. | Calendar DGT-MIS011/1/2026-O/o DIR (TC) [77713] dated 08.05.2026: p. 2 row 1, p. 6 rows 11, 12, 14. Extension order of 09.10.2026, [PDF](https://www.dgt.gov.in/sites/default/files/2026-10/Extension%20of%20closing%20date%20of%20admission%20for%20%28CTS%29%20courses_0.pdf), para 2. The intermediate orders of 12.08, 27.08, 01.09 and 15.09.2026 were not read; they are known only from that order's reference line and para 1. |

BATCH_I and BATCH_II apply only to 6-month trades and were not entered. The 2025 session, whose second-year Electrician and Fitter trainees are in training, is not in production yet. Enter it only if the ITI records those trainees in the ERP.

The CTS 2025 training calendar PDF itself could not be retrieved from dgt.gov.in, so 2025 BATCH_I/BATCH_II intakes are not seeded. SIDH has no published numeric trade code (Annexure-II row 13 matches the Trade Master trade name); `trade_code` holds the digits of the DGT curriculum code for batch-code prefixes.

Timestamps: the API sets the MySQL session time zone to UTC (`+00:00`) and the UI renders every timestamp in Asia/Kolkata. Rows written before this change by `CURRENT_TIMESTAMP` defaults on a server whose system zone is not UTC hold local server time.

No admission opening date is published, so it stays NULL (Annexure-II row 17 is a SIDH upload range, not an opening date).

```sh
P=${PHP:-php}
G="$P backend/bin/global-master.php"; A="$P backend/bin/academic-intake.php"
$P backend/bin/academic-session.php create 2026 82026
$P backend/bin/academic-session.php create 2025 82025
$P backend/bin/academic-session.php birth-date 2026 2012-08-17
$P backend/bin/academic-session.php birth-date 2025 2011-09-01
$P backend/bin/academic-session.php verification-end-date 2026 2027-01-08
for s in 1 2 3 6 7 8; do $G shift create $s "Shift $s"; done
$G trade create "Electrician" "DGT/1001" 24 20 1001
$G trade create "Fitter" "DGT/1002" 24 20 1002
$G trade create "Mechanic Diesel" "DGT/1006" 12 24 1006
$G trade create "Data Entry Operator" "DGT/2015" 6 24 2015
for id in 1 2 3; do $G trade entry $id 10TH SCIENCE_MATHEMATICS 14 - "Passed 10th class examination" "with Science and Mathematics or with vocational subject in same sector or its equivalent."; done
$G trade entry 4 10TH ANY 14 - "Passed 10th class examination"
for id in 1 2 3; do $G trade category $id ENGINEERING; done
$G trade category 4 NON_ENGINEERING
CAL="DGT CTS Training Calendar Session 2026, File No. DGT-MIS011/1/2026-O/o DIR (TC) [77713] dated 08.05.2026"
EXT="DGT-MIS011/1/2026-O/o DIR (TC) [77713] dated 09.10.2026 (final extension of CTS 2026-27 admission closing date)"
WHY="Final extension of the admission closing date (initially 08.08.2026, extended up to 22.09.2026 by orders of 12.08, 27.08, 01.09 and 15.09.2026) to 15.10.2026"
$A create 2026 REGULAR - 2026-08-08 2026-08-10 2027-05-29 "$CAL" "June/July 2027"
$A create 2026 BATCH_I - 2026-08-08 2026-08-10 2026-12-19 "$CAL" "June/July 2027"
$A create 2026 BATCH_II - 2027-01-18 2027-01-25 2027-05-29 "$CAL" "June/July 2027"
$A update 1 - 2026-10-15 2026-08-10 2027-05-29 "$EXT" "$WHY"
$A update 2 - 2026-10-15 2026-08-10 2026-12-19 "$EXT" "$WHY"
for id in 1 2 3; do $A status $id ACTIVE "DGT CTS Training Calendar Session 2026 (08.05.2026) is in force"; done
R25="DGT letter DGT-MIS011/1/2025-O/o DIR (TC) [71015] dated 13.07.2026 (last admission date 17.10.2025); AITT 2026 schedule MSDE-18011/08/CTS/CTS/Dec-21/2021-TTC (training session ends 16.06.2026)"
$A create 2025 REGULAR - 2025-10-17 2025-09-01 2026-06-16 "$R25" "July 2026"
$A status 4 ACTIVE "Session 2025 trainees are in training and the AITT 2026 cycle"
```

The test suites are tracked in `frontend/tests` (`e2e-api.mjs`, `e2e-ui.spec.mjs`, `permission-policy.mjs`, `student-test.mjs`, `admission-review-client.test.mjs`), and PHP fixtures and data seeds live in `backend/tests` (`seed-4year-test-data.php`, `seed-finished-trainee.php`, `permission-fixtures.php`, `admission-review-fixtures.php`, `admission-review-db-tests.php`). CI (`.github/workflows/ci.yml`) runs PHP lint, the schema check, the frontend build, the API and UI suites, and the permission-policy suite. See `frontend/tests/README.md` for the disposable-database setup. They mutate data, so run them only against a dedicated `iti_erp_test` database, with the API started using `APP_ENV=testing`, `DB_NAME` set to that database, and `TEST_DB_NAME`/`TEST_DB_DISPOSABLE=1` set in the test process. With the API on port 8080 (Vite proxies `/api` there) and `npm run dev` in `frontend`, run `npm run test:api`, `npm run test:permissions`, `npm run test:student` and `npm run test:ui` from `frontend`. The browser test uses Playwright's Chromium installed by Playwright, or the machine's installed Chrome or Edge when configured locally.

## Remaining contract gaps

Course-year plans, institute-managed training dates and date-change history are stored against institute batches; the ERP does not administer DGT calendar publications. APAAR ID and its separate consent are stored (`students.apaar_id`, `students.apaar_consent`), and the DDL rejects an APAAR ID without consent. Manual cash drawer adjustments require and retain a reason. Fee-account close/reopen and pending financial status reads are implemented. Apply the consolidated `database/schema.sql` before using the new course-year routes.

## Errors and request validation

Uncaught PHP errors, exceptions, `TypeError`s and database failures pass through the global API error handler. Clients receive a stable JSON error code, safe message and request ID; diagnostic details stay in the server log. Database constraint conflicts return `409`, database connection failures return `503`, and unexpected failures return `500`. Malformed or non-object JSON returns `400`; request bodies over 1 MB return `413`.

Every module request body passes shared structure checks for field names, nesting depth, collection size, text size and finite numbers. Each module then applies its field and business rules; Institute Setup, Academic Intake and Batch creation also use the shared required/type/length/range/date/email/pattern/allowed-value rule definitions. Validation failures return `422` and may include `error.details.fields`, keyed by field name. The frontend API client exposes field errors as `error.validationErrors` and the request ID as `error.requestId`.

# Changing an Institute Principal

Use this command when the institute and its current Principal account already exist:

```powershell
php backend/bin/change-principal.php
```

The script asks for the ITI MIS Code, then the current Principal's email or username. It proceeds only when both identify the same active Principal membership. It then asks for the replacement Principal's email and username, creates an invitation token, and displays that token once. Send it through a trusted channel; the new Principal accepts it through the existing invitation activation flow and sets their own password.

The old Principal stays active while the invitation is pending or expires. When the new Principal successfully accepts the invitation, the account activation and Principal handover happen in one database transaction: the old institute membership is revoked and the new Principal membership is granted. Existing ERP records and audit history remain attached to their original users.

The CLI change script is retained for trusted maintenance, but the normal Principal replacement flow is through the current Principal's **Users & permissions** screen. An Administrator cannot replace the Principal because `users.manage` is Principal-only. The current schema includes `pending_principal_changes`, `pending_principal_permissions`, and `user_institute_permissions`; fresh databases receive them from `database/schema.sql`.

## Academic Session master (local implementation, 2 December 2026)

`academic_sessions` stores each official `session_year` and `session_code` once, with separate unique constraints. Trusted operators use `academic-session.php create <year> <official-code>`, `birth-date <year> <latest-birth-date>` (the SIDH age limit from the DGT checklist), `verification-end-date <year> <YYYY-MM-DD>` (the SIDH trainee-verification last date from a DGT order) and `list`; the year and code cannot be edited or deleted. Record the code and dates from the official source; never infer them from the year or carry a date forward. Migration 0036 adds `verification_end_date` and sets 08.01.2027 for session year 2026 from DGT's order dated 16.12.2026. The API returns it on academic sessions and the dashboard warns about approved trainees still awaiting SIDH verification. Create the session before creating its intakes with `academic-intake.php` (which still accepts the session year and resolves its ID).

`academic_intakes.academic_session_id` references this shared master; its unique key is `(academic_session_id, training_pattern)`. Batch links, dates, nullable admission opening, effective amendments and history remain unchanged. `admissions.dgt_session_code` is removed from storage. Existing API response keys `dgt_session` and `dgt_session_code` are derived aliases for compatibility; submitted admission codes must match the linked master. DOB rules are unchanged. Institute members read sessions at `GET /api/institutes/{id}/academic-sessions` under `institute.view`; writes over HTTP are unavailable.

The Academic Intake screen includes the read-only Academic Sessions tab, intake year/code, and linked batch/admission displays. One-/two-year session ranges and six-month Batch-I/II labels are display values, not stored periods or generated official codes.

## Course-year training intake link

`batch_course_years.academic_intake_id` is a nullable foreign key to the training calendar. First Year uses the original batch intake for all three patterns. Second Year uses the following session's REGULAR intake when available; otherwise the link is NULL. Creating a later calendar through `academic-intake.php` links existing unlinked plans. Activating that calendar fills the dates and sets the status to CONFIRMED only on untouched PLANNED rows with both dates NULL, no manual date-change history, and an ACTIVE/PLANNED batch. A batch created when that calendar is already ACTIVE or COMPLETED gets its Second Year CONFIRMED with the dates at once. The batch's original admission intake never changes. Shared calendar revisions never overwrite existing institute dates. Course Year Plans shows Session Year and Session Code from the linked training calendar.
