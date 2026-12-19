# ITI ERP

Multi-institute ERP for Bihar private ITIs. It uses a PHP/PDO API, MySQL/MariaDB, and a Vue 3/Vite frontend.

The **module sequence** is **Institute -> Trade Unit -> ITSU -> Academic Intake -> Batch -> Admission -> Enrollment -> Fees -> Exam -> Certificate**. The **operational workflow** (which action happens when, including payments after the certificate record) is described separately in [Master Workflow](docs/MASTER_WORKFLOW.md). Both views are intentional: the module sequence shows dependency order, while the operational workflow shows the day-to-day order of institute work.

## Run locally

Create a separate empty database, configure `backend/.env`, and apply the fresh-install schema once:

```powershell
php backend/bin/create-db.php
php backend/bin/apply-schema.php
```

Both commands ask for the database name before changing anything. `apply-schema.php` refuses to run on a database that already contains tables. Never import `backend/database/schema.sql` over an existing database.

Start the API from the repository root and keep this terminal open:

```powershell
php -S 127.0.0.1:8080 -t backend/public
```

Check `http://127.0.0.1:8080/api/health`. In another terminal:

```powershell
cd frontend
npm install
npm run dev
```

Open `http://127.0.0.1:5173`. Vite proxies `/api` to the local PHP API. See [backend setup](backend/README.md) and [frontend setup](frontend/README.md). For a server, first use, daily backups and upgrades, see [DEPLOYMENT.md](DEPLOYMENT.md).

## Trusted master data

CTS trades and shifts are shared across institutes and maintained by a trusted operator:

```powershell
php backend/bin/global-master.php --help
php backend/bin/global-master.php trade list
php backend/bin/global-master.php shift list
php backend/bin/academic-intake.php --help
```

Use verified DGT calendar dates and official order references for Academic Intakes. Institute admission and training records remain institute-scoped.

The first Principal is invited from a trusted server shell. For an existing institute, the **Principal** invites or replaces the Principal from the ERP's **Users & permissions** screen; only the Principal holds the Principal-only `users.manage` permission, so an Administrator cannot perform this handover. A CLI handover utility (`change-principal.php`) remains available for trusted maintenance. Password-reset, Principal-invitation and student-activation emails are queued in the database table `email_outbox` and sent by the outbox worker (`backend/bin/send-email-outbox.php`). That worker must run every minute from cron, or these emails never reach the user. See DEPLOYMENT.md section 7. The trusted CLI tool `issue-password-reset.php` remains available for maintenance when a user cannot receive email.

## Source of truth and current limits

- [Documentation index](docs/README.md) lists every project document and its purpose.
- [Master Blueprint](docs/MASTER_BLUEPRINT.md) defines scope and cross-module rules.
- [Master Workflow](docs/MASTER_WORKFLOW.md) describes the institute workflow.
- [API Contract](docs/API_CONTRACT.md) and module blueprints/workflows document the implementation.
- [Database structure](docs/DATABASE.md), [permissions](docs/PERMISSIONS.md), [error codes](docs/ERROR_CODES.md) and [open regulatory decisions](docs/OPEN_DECISIONS.md) are reference documents.
- [Database schema](backend/database/schema.sql) is for fresh databases. Existing databases require a read-only preflight and a suitable, confirmation-gated upgrade; do not reset or overwrite populated data.

The protected `/app` workspace uses backend sessions, CSRF checks, explicit institute membership permissions, and server-side validation. `/ui` is a non-authenticated local preview and does not save data. Browser/API end-to-end verification is not guaranteed by source code or schema checks; verify the current local changes before release.
