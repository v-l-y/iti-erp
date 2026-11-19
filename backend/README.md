# Backend API

PHP 8.2+ API using PDO and the existing MySQL DDL in `database/schema.sql`. No package dependency or automatic schema modification.

## Run locally

1. Create the database and apply `database/schema.sql`.
2. Export the settings from `.env.example`. Use distinct random values for `AUTH_HMAC_KEY` and `CSRF_SECRET`, each at least 32 characters.
3. From the repository root, start PHP:

   ```sh
   php -S 127.0.0.1:8080 -t backend/public backend/public/router.php
   ```

4. Set frontend `VITE_API_BASE_URL=http://127.0.0.1:8080`.

Local HTTP requires `APP_ENV=development`. Production uses a Secure, host-only `__Host-iti_session` cookie and HTTPS. `APP_ORIGIN` must exactly match the frontend origin.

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
| GET/POST | `/api/institutes/<id>/academic-years` | Read/create shared Academic Year records |
| GET/POST | `/api/institutes/<id>/batches` | Read/create batches linked to ITSU and Academic Year |
| GET/POST | `/api/institutes/<id>/course-years` | Read/create institute batch Course Year plans and training dates |
| POST | `/api/institutes/<id>/course-years/<course-year-id>/dates` | Change training dates with a required reason and retained history |
| GET | `/api/institutes/<id>/course-year-date-history` | Read institute Course Year date changes |
| GET/POST | `/api/institutes/<id>/admissions` | Read/create admission applications and student records |
| GET | `/api/institutes/<id>/enrollments` | Read institute-scoped enrollments created when an admission is approved |
| POST | `/api/institutes/<id>/enrollments/<enrollment-id>/status` | Complete after required Course Years pass, or record withdrawal/cancellation with a reason |
| POST | `/api/institutes/<id>/admissions/<admission-id>/decision` | Approve/reject/withdraw/cancel a pending admission; approval creates enrollment atomically |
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

Cookie-authenticated mutations require the configured origin and `X-CSRF-Token`. Institute operations require active membership and an explicit role-permission grant. Core reads use `institute.view`; institute core writes use `institute.manage`; global master writes use `masters.manage`; membership reads/writes use `users.manage` and only a Principal can grant/revoke Administrator memberships. Module routes use `admission.*`, `examination.*`, `certificate.issue`, and `fees.*` grants. Missing grants deny access. There are no default grants; trusted operators can explicitly grant/revoke catalog codes with `php backend/bin/role-permission.php <grant|revoke> <PRINCIPAL|ADMINISTRATOR> <permission-code>`.

## Trusted Principal invitation

Run `php backend/bin/invite-principal.php <email> <display-name>` from a trusted server shell. It creates an invitation, one-time setup authorization and fixed Principal/Administrator role records. It prints the invitation token once; deliver it through a trusted channel. Only the token hash is stored.

For password recovery, run `php backend/bin/issue-password-reset.php <email>` from a trusted shell and deliver the one-time token. Explicit role grants can be managed with `php backend/bin/role-permission.php <grant|revoke> <PRINCIPAL|ADMINISTRATOR> <permission-code>`.

## Remaining contract gaps

Course-year plans, institute-managed training dates and date-change history are stored against institute batches; the ERP does not administer DGT calendar publications. APAAR consent remains outside the current DDL. Manual cash drawer adjustments require and retain a reason. Fee-account close/reopen and pending financial status reads are implemented. Apply the consolidated `database/schema.sql` before using the new course-year routes.

