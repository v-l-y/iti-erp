# ITI ERP

Multi-institute ERP for Bihar private ITIs. It uses a PHP/PDO API, MySQL/MariaDB, and a Vue 3/Vite frontend. The institute workflow is **Institute -> Trade Unit -> ITSU -> Academic Intake Batch -> Admission -> Enrollment -> Exams/Certificate and Fees**.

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

The first Principal is invited from a trusted server shell. For an existing institute, Principal replacement is normally managed from the ERP's **Users & permissions** screen; a CLI handover utility is available for trusted maintenance. Forgot-password tokens are issued by the developer through the trusted CLI; the project does not send reset emails.

## Source of truth and current limits

- [Master Blueprint](docs/MASTER_BLUEPRINT.md) defines scope and cross-module rules.
- [Master Workflow](docs/MASTER_WORKFLOW.md) describes the institute workflow.
- [API Contract](docs/API_CONTRACT.md) and module blueprints/workflows document the implementation.
- [Database schema](backend/database/schema.sql) is for fresh databases. Existing databases require a read-only preflight and a suitable, confirmation-gated upgrade; do not reset or overwrite populated data.

The protected `/app` workspace uses backend sessions, CSRF checks, explicit institute membership permissions, and server-side validation. `/ui` is a non-authenticated local preview and does not save data. Browser/API end-to-end verification is not guaranteed by source code or schema checks; verify the current local changes before release.
