# ITI ERP - Project Structure

This page describes the current source layout. It excludes generated frontend assets and installed dependencies (`frontend/dist` and `frontend/node_modules`).

```text
iti-erp/
|-- README.md
|-- backend/
|   |-- .env.example
|   |-- README.md
|   |-- bin/                         # Trusted operator commands
|   |-- database/schema.sql          # Consolidated proposed MySQL DDL
|   |-- public/                      # HTTP entry point and PHP dev router
|   |-- routes/api.php               # ApiRoutes class builds API routes
|   `-- src/
|       |-- app.php                  # Loads shared code and module classes
|       |-- Controllers/             # Auth, health and module dispatch
|       |-- Core/                    # Request, router, kernel, DB and helpers
|       |-- Middleware/              # CORS, preflight and session checks
|       `-- Modules/
|           |-- Auth/                # Login, recovery and account lifecycle
|           |-- Institute/           # Setup, core records and membership
|           |-- Academic/            # Academic years, batches and admissions
|           `-- Fees/                # Fee setup, posting and read workflows
|-- docs/
|   |-- MASTER_BLUEPRINT.md          # ERP scope and cross-module policies
|   |-- MASTER_WORKFLOW.md           # End-to-end institute workflows
|   |-- PROJECT_STRUCTURE.md         # This source-layout guide
|   |-- API_CONTRACT.md              # HTTP, validation and error conventions
|   `-- modules/                     # Module blueprints and workflows
`-- frontend/
    |-- .env.example
    |-- README.md
    |-- index.html
    |-- package.json
    |-- vite.config.js
    `-- src/
        |-- App.vue, main.js         # App bootstrap
        |-- router.js, navigation.js # Routes and navigation
        |-- styles.css               # Shared visual styles
        |-- components/              # Shared UI components
        |-- lib/                     # API, session and form helpers
        `-- views/                   # ERP screens
```

## Request path

`backend/public/index.php` loads `src/app.php`. `ApiKernel` prepares the request, matches routes created by `ApiRoutes`, applies session middleware for protected routes, and dispatches to a controller. Auth, institute, academic and fee operations are instance methods with PDO and request context injected by the controller. Shared request, response, security, validation, audit, authorization and database services are classes in `src/Core`. HTTP entry adapters isolate PHP superglobals from module code. CLI operator commands also run through command classes.

## Documentation rules

- `MASTER_BLUEPRINT.md` owns system scope and cross-module rules.
- A module's `BLUEPRINT.md` owns its approved module data and business rules; `WORKFLOW.md` describes its transitions and failure paths.
- `API_CONTRACT.md` documents implementation-wide HTTP conventions. It does not approve new business rules.
- `backend/database/schema.sql` is proposed consolidated DDL. It is not a migration or evidence that a database has been updated.
- Keep docs aligned with the current code and label proposed, implemented, and pending behavior separately.
- Keep this structure guide concise; do not list generated bundles or `node_modules` as source code.
