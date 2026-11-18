# ITI ERP — Project Structure

```text
iti-erp/
├── README.md
├── .gitignore
├── .editorconfig
├── backend/
│   └── database/
│       └── schema.sql
└── docs/
    ├── MASTER_BLUEPRINT.md
    ├── MASTER_WORKFLOW.md
    ├── PROJECT_STRUCTURE.md
    └── modules/
        ├── authentication/
        │   ├── BLUEPRINT.md
        │   └── WORKFLOW.md
        ├── fee-management/
        │   ├── BLUEPRINT.md
        │   └── WORKFLOW.md
        └── admission/
            ├── BLUEPRINT.md
            └── WORKFLOW.md
```

## Simple rules
- One consolidated `schema.sql`; no per-module schema duplicates or migrations in foundation phase.
- Master Blueprint controls ERP-wide scope; each module has exactly one blueprint and one workflow.
- No implementation or starter scaffold: PHP controllers, services, API routes, Vue/frontend shell and tests are deferred.
- Historical fee design differs from current SQL: 17 fee tables are present; a previous 18th refund-allocation table was removed. Resolve the design decision explicitly before schema freeze.
- No folder exists only for a placeholder. New folders are added only when a real module document is required.
