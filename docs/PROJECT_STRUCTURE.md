# ITI ERP - Project Structure

This page describes the source layout. Generated assets, local environment files, and installed dependencies are not source files.

```text
iti-erp/
|-- README.md
|-- DEPLOYMENT.md                    # Server, backup, upgrade and Hostinger runbook
|-- .github/
|   `-- workflows/ci.yml              # CI: lint, schema check, build and tests
|-- backend/
|   |-- .env.example
|   |-- README.md
|   |-- composer.json, composer.lock # PHP dependency manifest (PHPMailer)
|   |-- bin/                         # Trusted CLI commands and upgrade scripts
|   |-- database/
|   |   |-- schema.sql               # Consolidated MySQL DDL (58 tables)
|   |   `-- seed-test-data.sql       # Test master data for the API suites
|   |-- public/                      # HTTP entry point and PHP dev router
|   |-- routes/api.php               # API route definitions
|   |-- tests/                       # PHP fixtures, seeds and DB test scripts
|   `-- src/
|       |-- app.php                  # Loads shared code and module classes
|       |-- Controllers/             # Auth, health and module dispatch
|       |-- Core/                    # Request, router, kernel, DB and helpers
|       |-- Middleware/              # CORS, preflight and session checks
|       `-- Modules/
|           |-- Auth/                # Login, recovery, student login and account lifecycle
|           |-- Core/                # Audit report API
|           |-- DashboardApi.php     # Dashboard summary API
|           |-- Institute/           # Setup, core records, membership, certificate authorities
|           |-- Academic/            # Batch, admission, bulk operations, examination and reports
|           |-- Student/             # Student portal API
|           `-- Fees/                # Fee setup, posting, workflow and read APIs
|-- deploy/
|   `-- hostinger/                   # Package builder, deploy sync and .htaccess files
|-- docs/
|   |-- README.md                    # Documentation index
|   |-- MASTER_BLUEPRINT.md          # ERP scope and cross-module policies
|   |-- MASTER_WORKFLOW.md           # Operational end-to-end workflow
|   |-- PROJECT_STRUCTURE.md         # This source-layout guide
|   |-- API_CONTRACT.md              # HTTP, validation and error conventions
|   |-- DATABASE.md                  # Table groups, keys and relationship map
|   |-- PERMISSIONS.md               # Role/permission catalogue and boundaries
|   |-- ERROR_CODES.md               # API error catalogue
|   |-- SIDH_INTEGRATION.md          # SIDH/DET status, PRN/SRN and export notes
|   |-- CERTIFICATE_WORKFLOW.md      # NTC record and issue workflow
|   |-- OPEN_DECISIONS.md            # Unresolved regulatory/business decisions
|   |-- CHANGELOG.md                 # Consolidated documentation/decision history
|   `-- modules/                     # Module blueprints and workflows
`-- frontend/
    |-- .env.example
    |-- README.md
    |-- index.html
    |-- package.json, playwright.config.mjs
    |-- vite.config.js
    |-- tests/                   # API, UI, permission, student and client tests
    `-- src/
        |-- App.vue, main.js         # App bootstrap
        |-- router.js, navigation.js # Routes and navigation
        |-- styles.css               # Shared visual styles
        |-- components/              # Shared UI components
        |-- lib/                     # API, session and form helpers
        `-- views/                   # ERP screens
```

## Request path

`backend/public/index.php` loads `src/app.php` and `routes/api.php`. `ApiKernel` prepares the request, matches routes from `ApiRoutes`, applies middleware, and dispatches to controllers and module APIs. Shared request, response, security, validation, audit, authorization and database services live in `src/Core`. Trusted CLI scripts live in `backend/bin/`. Test suites and fixtures live in `frontend/tests/` and `backend/tests/`; CI runs the lint, schema check, build and test jobs from `.github/workflows/ci.yml`.

## Documentation rules

- `MASTER_BLUEPRINT.md` owns system scope and cross-module rules.
- A module's `BLUEPRINT.md` owns its approved module data and business rules; `WORKFLOW.md` describes its transitions and failure paths.
- `API_CONTRACT.md` documents implementation-wide HTTP conventions. It does not approve new business rules.
- `DATABASE.md`, `PERMISSIONS.md` and `ERROR_CODES.md` are reference catalogues derived from `schema.sql`, `PermissionPolicy.php` and the module handlers.
- `OPEN_DECISIONS.md` is the single place for unresolved regulatory or business questions; do not silently resolve them in a module document.
- `CHANGELOG.md` records dated owner decisions and documentation changes.
- `backend/database/schema.sql` is the consolidated DDL for a fresh database. It does not prove that an existing database has been updated.
- Keep docs aligned with the current code and label proposed, implemented, and pending behavior separately.
- Keep this structure guide concise; do not list generated bundles or `node_modules` as source code.

## Documentation map

| Document | Audience | Purpose |
|---|---|---|
| `README.md` | everyone | Quick start and source-of-truth links |
| `DEPLOYMENT.md` | operator | Server setup, backups, upgrades, Hostinger |
| `docs/MASTER_BLUEPRINT.md` | owner/architect | Scope, policy, regulatory rules |
| `docs/MASTER_WORKFLOW.md` | institute staff | Operational step order |
| `docs/API_CONTRACT.md` | backend/frontend developer | HTTP behaviour and shared errors |
| `docs/DATABASE.md` | developer/DBA | Table groups and relationships |
| `docs/PERMISSIONS.md` | owner/developer | Role/permission boundaries |
| `docs/ERROR_CODES.md` | developer/support | Stable error codes |
| `docs/SIDH_INTEGRATION.md` | operator/developer | SIDH/DET tracking and open mapping |
| `docs/CERTIFICATE_WORKFLOW.md` | staff/developer | NTC record and issue |
| `docs/OPEN_DECISIONS.md` | owner | Unresolved questions |
| `docs/CHANGELOG.md` | everyone | Dated decisions and doc changes |
