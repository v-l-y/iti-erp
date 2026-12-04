# Backend API

PHP 8.2+ API using PDO and the consolidated fresh-install MySQL/MariaDB DDL in `database/schema.sql` (tested on MariaDB 10.4+; see DEPLOYMENT.md). No package dependency or automatic schema modification at request time.

## Request flow

`public/index.php` is the entry point and loads `src/app.php`. The app loader loads domain classes in dependency order. `ApiKernel` prepares the request through middleware, matches a module route group from `ApiRoutes`, and sends it to a controller. Module instances receive the PDO connection and immutable request context through their constructors. Shared request, response, security, validation, audit, authorization and database services are classes under `src/Core`.

```text
Request -> Router -> Middleware -> Controller -> PDO database -> JSON response
```

The structure stays framework-like without adding a framework or ORM. API/domain code is grouped under class-based modules in `src/Modules/Auth`, `src/Modules/Institute`, `src/Modules/Academic`, and `src/Modules/Fees`. `bootstrap.php` only loads shared classes; it defines no global API helper functions.

```text
backend/
|-- bin/                 # Trusted CLI bootstrap, recovery fallback and schema upgrade commands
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
5. Set frontend `VITE_API_BASE_URL=http://127.0.0.1:8080`.

Local HTTP requires `APP_ENV=development`. Production uses a Secure, host-only `__Host-iti_session` cookie and HTTPS. `APP_ORIGIN` must exactly match the frontend origin.

## Schema installation and safe upgrades

**Fresh, empty database:** apply `database/schema.sql` once. The consolidated schema includes the definitions previously introduced by the dated migration files.

**Existing database:** run the read-only preflight `php backend/bin/schema-upgrade-check.php`; it compares the required table inventory from `schema.sql` and checks critical indexes/columns. It exits 0 when those checks pass and 2 when an upgrade is needed; it is not a complete column-by-column schema diff. Before changing an existing database, take and verify a backup and use the applicable confirmation-gated upgrade command. Do not import the fresh schema over an existing database, or reset, DROP, or TRUNCATE it.

For authentication changes only, `php backend/bin/upgrade-auth-schema.php` is a confirmation-gated additive upgrade. It preserves existing users and memberships, adds required authentication columns/tables, and copies legacy role grants into active institute memberships. It does not upgrade academic or fee schema. After that, `php backend/bin/upgrade-remove-role-permissions.php` (preview) and `--apply <backup-dir>` drop the legacy `role_permissions` table: the rows are backed up to JSON outside the repository and the table is dropped only when every active membership's legacy grant already exists in `user_institute_permissions`. Fresh installs never have the table. Set `DB_NAME` to the intended database, take and verify a backup, then type the exact confirmation shown by the command.

For admission compliance changes, run `php backend/bin/upgrade-admission-schema.php` on the intended existing database after backup, then rerun the schema preflight. The confirmation-gated upgrade adds late-entry evidence, DET/SIDH tracking and batch seat-matrix fields, and checks existing trainee contact uniqueness. Before new approvals, verify affiliation and intake dates and record the official allocation in **Batches → Official Seat Matrix**. Existing enrollments, PRNs and portal history are retained.

For trade-unit affiliation history, run `php backend/bin/upgrade-affiliation-history-schema.php` (preview), then `--apply` after a verified backup. It adds only `trade_unit_affiliation_history`; earlier affiliation changes have no history rows.

For the focused payment-retry and due-history additions, run `php backend/bin/upgrade-fee-schema.php` on the intended database after backup, then rerun the schema preflight. Historical payments receive `legacy-<payment-id>` idempotency keys with no replay fingerprint or posting balance, so they cannot be replayed as new cashier submissions. This upgrade does not initialize the full fee schema or modify posted amounts, allocations, receipts, balances, or drawer history.

**Payment retry contract (after the new schema and backend are both deployed):** an identical canonical request with the same key returns the original payment ID, receipt number and posting-time balance with `replayed: true`. Different payload/account with the same key returns 409. Existing, pre-upgrade payment keys cannot be safely replayed. Keep the unique `(institute_id, idempotency_key)` constraint, and verify concurrent requests against a local test database before deploying.

**Financial consistency rules:** Approved waivers/adjustments reconcile the fee account's next due date after posting. Reversal execution accepts an optional `next_due_date` and requires it when a newly outstanding debit has no existing due date. Executing a reversal can reopen a previously closed account and writes a REVERSAL due-update record. All three workflows serialize on the fee account row. Do not execute these updated financial routes against a database that lacks the new history enum values.

**Existing trainee reuse:** New admissions may supply `reuse_student_id` for a previously recorded trainee in the same institute. The submitted identity/profile details must match the stored record; an active enrollment or pending admission blocks re-admission. Mobile number and email are unique across this ERP database, but matching contact details alone do not establish identity. For an existing non-null UID, explicit trainee selection is required. The existing student record and its historical admissions are preserved.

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
| POST | `/api/institutes/<id>/principal-invitations` | Administrator creates a Principal invitation and chooses institute-scoped permissions; handover occurs when the token is accepted |
| GET/POST | `/api/institutes/<id>` | Read (`institute.view`) or update (`institute.manage`) the institute profile; MIS code is read-only |
| GET | `/api/master/cts-trades?institute_id=<id>` | List global CTS trades |
| GET | `/api/master/shifts?institute_id=<id>` | List global shifts |
| GET/POST | `/api/institutes/<id>/trade-units` | Read/create institute trade units |
| GET/POST | `/api/institutes/<id>/itsu` | Read/create institute ITSU registrations |
| POST | `/api/institutes/<id>/{trade-units|itsu}/<record-id>/status` | Activate/deactivate an institute unit or ITSU while retaining history |
| POST | `/api/institutes/<id>/trade-units/<unit-id>/affiliation` | Change affiliation status/order number with a required `reason`; history and audit are written |
| GET | `/api/institutes/<id>/trade-units/<unit-id>/affiliation-history` | Read the unit's affiliation history |
| GET | `/api/institutes/<id>/academic-intakes` | Read shared Academic Intake records |
| GET/POST | `/api/institutes/<id>/batches` | Read/create batches linked to ITSU and Academic Intake |
| POST | `/api/institutes/<id>/batches/<batch-id>/status` | Transition a planned batch to active/cancelled, or an active batch to completed/cancelled |
| GET/POST | `/api/institutes/<id>/course-years` | Read/create institute batch Course Year plans and training dates |
| POST | `/api/institutes/<id>/course-years/<course-year-id>/dates` | Change training dates with a required reason and retained history |
| GET | `/api/institutes/<id>/course-year-date-history` | Read institute Course Year date changes |
| GET/POST | `/api/institutes/<id>/admissions` | Read/create admission records. Entry after cutoff requires the original in-window date and official admission reference |
| POST | `/api/institutes/<id>/admissions/<admission-id>/portal-status` | Record the observed Bihar DET/SIDH status, reference and official PRN when verified (`admission.review`) |
| POST | `/api/institutes/<id>/admissions/<admission-id>/decision` | Request correction or approve/reject/withdraw/cancel a pending admission. Approval checks recorded SIDH verification and available seats before creating enrollment |
| POST | `/api/institutes/<id>/batches/<batch-id>/seat-matrix` | Record the official ITSU/intake matrix reference, seat count and applicable instructor IPRN before admission |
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

Cookie-authenticated mutations require the configured origin and `X-CSRF-Token`. Institute operations require active membership and an explicit permission grant. Principal and Administrator permissions are stored against the institute membership and do not affect the same account in other institutes. The bootstrap Principal receives the full permission set when creating the first institute. A Principal can create one active Administrator per institute, set its temporary password, select and later update its institute-scoped permissions; all active Administrator accounts must be revoked before a replacement can be created, and the new Administrator must change that password at first sign-in. An Administrator with `users.manage` can invite/replace the Principal for their own institute. A replacement Principal must receive `institute.view` and `users.manage`.

## Trusted Principal invitation

The first Principal is provisioned with `php backend/bin/invite-principal.php <email> <username>` from a trusted server shell. It creates an invitation, one-time setup authorization and fixed Principal/Administrator role records. When that Principal creates the first institute, the full Principal permission set is assigned to that institute membership. After setup, the Principal creates Administrator accounts from **Users & permissions → Create Administrator**, enters username/email/temporary password, and selects institute-scoped permissions. The Administrator must change the temporary password before using other ERP features. An existing institute Administrator can invite/replace the Principal from the same screen; the old Principal remains active until the new invitation is accepted and the handover commits.

## Global Academic Intake master

Academic Intake records are shared by all institutes and maintained by a trusted developer from the server shell. Use only verified DGT calendar dates and order references; do not guess dates. Run `php backend/bin/academic-intake.php --help` for syntax. Create syntax: `php backend/bin/academic-intake.php create <session> <pattern> <admission-start|-> <admission-end> <training-start> <training-end> <official-order-reference> [expected-AITT-period]`. `create` adds a DGT session and pattern (`REGULAR`, `BATCH_I`, or `BATCH_II`), with an optional expected AITT period; `list` shows existing entries; `update` revises admission/training dates and official reference while recording the previous and new values plus a reason in `academic_intake_date_history`; `status <id> <PLANNED|ACTIVE|COMPLETED> <reason>` changes availability and records the reason in the same history.

The former "Imported admission list" feature (source-list import CLI, `admission_import_rows`, `/admissions/imports` API and the Admissions tab) was removed on 01.12.2026. Existing databases are migrated with `php backend/bin/upgrade-remove-admission-import.php` (preview) and `--apply <backup-dir>`, which backs up the rows to JSON outside the repository before dropping the table; admissions, students, enrollments and fees are untouched. The `update` command expects `<id> <admission-start|-> <admission-end> <training-start> <training-end> <new-order-reference> <reason>`.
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
for s in 1 2 3 6 7 8; do $G shift create $s "Shift $s"; done
$G trade create "Electrician" "DGT/1001" 24 20 1001
$G trade create "Fitter" "DGT/1002" 24 20 1002
$G trade create "Mechanic Diesel" "DGT/1006" 12 24 1006
$G trade create "Data Entry Operator" "DGT/2015" 6 24 2015
for id in 1 2 3; do $G trade entry $id 10TH SCIENCE_MATHEMATICS 14 - "Passed 10th class examination" "with Science and Mathematics or with vocational subject in same sector or its equivalent."; done
$G trade entry 4 10TH ANY 14 - "Passed 10th class examination"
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

### More trades for the institutes (read 04.12.2026)

Read on 04.12.2026 from the syllabus that the DGT CTS listing ([dgt.gov.in/en/cts-details](https://dgt.gov.in/en/cts-details)) links for each trade. Every value below is from the "General Information" table of that syllabus. The trade master is shared by all institutes, so each rule is entered once and applies to every ITI that runs the trade. All nine syllabi give the minimum age as "14 years as on first day of academic session" and set no maximum age.

| Trade (as on the DGT listing) | DGT code | Duration, unit | Entry qualification (verbatim) | Syllabus (PDF page of the table) |
| --- | --- | --- | --- | --- |
| Welder | DGT/1004 | One Year, 20 | Passed 8th class examination | [Welder CTS 3.0 NSQF-2.5](https://dgt.gov.in/sites/default/files/2026-09/Welder_CTS3.0_NSQF-2.5.pdf), revised August 2025, p. 13 |
| Computer Operator and Programming Assistant | DGT/1003 | One Year, 24 | Passed 10th class examination | [COPA CTS 3.0 NSQF-3.5](https://dgt.gov.in/sites/default/files/2026-08/COPA_CTS3.0_NSQF-3.5.pdf), revised August 2025, p. 11 |
| Electronics Mechanic | DGT/1005 | Two Years, 24 | Passed 10th class examination with Science and Mathematics or with vocational subject in same sector or its equivalent. | [Electronics Mechanic CTS 3.0 NSQF-4](https://dgt.gov.in/sites/default/files/2026-08/Electronics_Mechanic_CTS3.0_NSQF-4.pdf), revised August 2025, p. 12 |
| Mechanic Motor Vehicle | DGT/1008 | Two Years, 24 | Passed 10th class examination with Science and Mathematics or with vocational subject in same sector or its equivalent. | [Mechanic Motor Vehicle CTS 3.0 NSQF-4](https://dgt.gov.in/sites/default/files/2026-09/Mechanic_Motor_Vehicle_CTS3.0_NSQF-4.pdf), revised August 2025, p. 12 |
| Plumber | DGT/1014 | One Year, 24 | Passed 8th class Examination | [Plumber CTS 3.0 NSQF-2.5](https://dgt.gov.in/sites/default/files/2026-09/Plumber_CTS3.0_NSQF-2.5.pdf), revised August 2025, p. 12 |
| Draughtsman (Civil) | DGT/1007 | Two Years, 24 | Passed 10th Class examination | [Draughtsman Civil CTS 3.0 NSQF-4](https://dgt.gov.in/sites/default/files/2026-08/Draughtsman_Civil_CTS3.0_NSQF-4.pdf), revised August 2025, p. 11 |
| Wireman | DGT/1009 | Two Years, 20 | Passed 8th class examination | [Wireman CTS 3.0 NSQF-3](https://dgt.gov.in/sites/default/files/2026-09/Wireman_CTS3.0_NSQF-3.pdf), revised August 2025, p. 12. This version gives no trade code; DGT/1009 is from [Wireman CTS 2.0 NSQF-4](https://dgt.gov.in/sites/default/files/2024-01/Wireman_CTS2.0_NSQF-4.pdf) (July 2022). |
| Sewing Technology | DGT/1011 | One Year, 20 | Passed 8th class examination | [Sewing Technology CTS 2.0 NSQF-2.5](https://dgt.gov.in/sites/default/files/2025-01/Sewing%20Technology_CTS2.0_NSQF-2.5.pdf), revised March 2023, p. 10 |
| Refrigeration and Air Conditioning Technician | DGT/1010 | Two Years, 24 | Passed 10th class examination with Science and Mathematics or with vocational subject in same sector or its equivalent. | [Ref. & Air Conditioning Tech. CTS 3.0 NSQF-4](https://dgt.gov.in/sites/default/files/2026-09/Ref-Air-Conditioning-Tech._CTS3.0_NSQF-4.pdf), revised August 2025, p. 11 |

Three of these rows have conflicting sources. Wireman's previous syllabus (CTS 2.0, July 2022) also says 8th class but runs at NSQF 4; the August 2025 version is NSQF 3. The listing's COPA row adds "(Candidate should be Visually impaired)" next to a syllabus that has no such condition; this ERP follows the syllabus. Draughtsman Civil is spelled "Draughtsman (Civil)" on the listing and "DRAUGHTSMAN CIVIL" in the syllabus. Enter the trade name exactly as the SIDH trade master shows it, because SIDH matches on the name.

`add` creates a trade and records its entry rules in one step:

```sh
P=${PHP:-php}; G="$P backend/bin/global-master.php"
add() { id=$($G trade create "$1" "$2" "$3" "$4" "$5" | sed -n 's/^Created trade ID //p'); [ -n "$id" ] || { echo "Not created: $1" >&2; return 1; }; shift 5; $G trade entry "$id" "$@"; }
SM="with Science and Mathematics or with vocational subject in same sector or its equivalent."
add "Welder" "DGT/1004" 12 20 1004 8TH ANY 14 - "Passed 8th class examination"
add "Computer Operator and Programming Assistant" "DGT/1003" 12 24 1003 10TH ANY 14 - "Passed 10th class examination"
add "Electronics Mechanic" "DGT/1005" 24 24 1005 10TH SCIENCE_MATHEMATICS 14 - "Passed 10th class examination" "$SM"
add "Mechanic Motor Vehicle" "DGT/1008" 24 24 1008 10TH SCIENCE_MATHEMATICS 14 - "Passed 10th class examination" "$SM"
add "Plumber" "DGT/1014" 12 24 1014 8TH ANY 14 - "Passed 8th class Examination"
add "Draughtsman (Civil)" "DGT/1007" 24 24 1007 10TH ANY 14 - "Passed 10th Class examination"
add "Wireman" "DGT/1009" 24 20 1009 8TH ANY 14 - "Passed 8th class examination"
add "Sewing Technology" "DGT/1011" 12 20 1011 8TH ANY 14 - "Passed 8th class examination"
add "Refrigeration and Air Conditioning Technician" "DGT/1010" 24 24 1010 10TH SCIENCE_MATHEMATICS 14 - "Passed 10th class examination" "$SM"
```

Test scripts are not kept in the repository (see the blueprint's testing rule). Recreate them temporarily from Git history, for example `git show 44527f8:frontend/tests/e2e-api.mjs > frontend/tests/e2e-api.mjs` (the folder is git-ignored), run them with the API on port 8080 (Vite proxies `/api` there) and `npm run dev`: `node frontend/tests/e2e-api.mjs` (set `API_BASE=http://127.0.0.1:8080`) and `node frontend/tests/e2e-ui.mjs`, then delete the folder. The browser test uses Playwright's own Chromium when installed and otherwise the machine's installed Chrome or Edge; no browser download is needed.

## Remaining contract gaps

Course-year plans, institute-managed training dates and date-change history are stored against institute batches; the ERP does not administer DGT calendar publications. APAAR consent remains outside the current DDL. Manual cash drawer adjustments require and retain a reason. Fee-account close/reopen and pending financial status reads are implemented. Apply the consolidated `database/schema.sql` before using the new course-year routes.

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

The CLI change script is retained for trusted maintenance, but the normal Principal replacement flow is through the institute Administrator dashboard. The current schema includes `pending_principal_changes`, `pending_principal_permissions`, and `user_institute_permissions`; fresh databases receive them from `database/schema.sql`.

## Academic Session master (local implementation, 2 December 2026)

`academic_sessions` stores each official `session_year` and `session_code` once, with separate unique constraints. Trusted operators use `academic-session.php create <year> <official-code>` and `list`; the CLI intentionally provides no edit/delete operation. Record the code from the official source; never infer it from the year. Create the session before creating its intakes with `academic-intake.php` (which still accepts the session year and resolves its ID).

`academic_intakes.academic_session_id` references this shared master; its unique key is `(academic_session_id, training_pattern)`. Batch links, dates, nullable admission opening, effective amendments and history remain unchanged. `admissions.dgt_session_code` is removed from storage. Existing API response keys `dgt_session` and `dgt_session_code` are derived aliases for compatibility; submitted admission codes must match the linked master. DOB rules are unchanged. Institute members read sessions at `GET /api/institutes/{id}/academic-sessions` under `institute.view`; writes over HTTP are unavailable.

The Academic Intake screen includes the read-only Academic Sessions tab, intake year/code, and linked batch/admission displays. One-/two-year session ranges and six-month Batch-I/II labels are display values, not stored periods or generated official codes.

For an existing **local** database: stop application writes, take a full backup, then preview `php backend/bin/upgrade-academic-sessions.php --session=2026:82026` (supply an explicitly verified mapping for every existing year). Apply with the same mappings plus `--apply --database=<configured-name>`. The upgrade refuses missing/conflicting codes before mutation, preserves record IDs/dates/history, and supports retry after MariaDB DDL auto-commits. Deploy matching API/UI together; the previous API requires the legacy columns and cannot run against the upgraded schema. Rollback requires the database backup and matching old code. No production upgrade is included.

Migration regression (recreate temporarily from commit 44527f8): `php backend/tests/academic-session-migration.php` on a loopback test server creates a uniquely named fixture database without resetting existing data. It covers preview, missing/conflicting mappings, populated data preservation, unique/FK restrictions and rerun. Normal API/UI suites cover session reads and linked admissions.

## Course-year training intake link

`batch_course_years.academic_intake_id` is a nullable foreign key to the training calendar. First Year uses the original batch intake for all three patterns. Second Year uses the following session's REGULAR intake when available; otherwise the link is NULL. Creating a later calendar through `academic-intake.php` links existing unlinked plans. Activating that calendar initializes dates only on untouched PLANNED rows with both dates NULL, no manual date-change history, and an ACTIVE/PLANNED batch. These initial dates do not confirm Second Year or alter the batch's original admission intake. Shared calendar revisions never overwrite existing institute dates. Course Year Plans shows Session Year and Session Code from the linked training calendar.

For existing local databases, back up and stop writes before previewing `php backend/bin/upgrade-course-year-intakes.php --database=<configured-name>`. Apply using the same command with `--apply`. The resumable upgrade adds the nullable FK and plan history fields (old/new intake and change source), backfills available links with audit entries, and validates existing plans while preserving dates/statuses. It stops on incompatible existing records instead of guessing repairs. Apply this upgrade before running the matching API or intake CLI; a fresh installation already includes it in `schema.sql`. No live upgrade or deployment is performed by these instructions.

Regression (verified 2 December 2026 on a disposable copy; no script is kept): upgrade an old-layout database with preview, `--apply` and a rerun; create and activate a later calendar on a test database; check that First/Second Year links, dates and history are correct. A dedicated script, if recreated, should create a uniquely named disposable database using the fresh schema. It checks legacy upgrade preview/apply/rerun, all training patterns, later calendar creation/activation, old/new batch relationships, date preservation, FK integrity and idempotence. It leaves the fixture available for inspection and does not change the configured application database.
