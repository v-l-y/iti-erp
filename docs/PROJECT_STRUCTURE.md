# ITI ERP — Project Structure

```text
iti-erp/
├── README.md
├── .gitignore
├── .editorconfig
├── backend/
│   └── database/
│       └── schema.sql
├── frontend/
│   ├── .env.example
│   ├── README.md
│   ├── index.html
│   ├── package.json
│   ├── vite.config.js
│   └── src/
│       ├── main.js
│       ├── App.vue
│       ├── router.js
│       ├── styles.css
│       ├── lib/
│       │   ├── api.js
│       │   └── session.js
│       ├── components/
│       │   └── AppShell.vue
│       └── views/
│           ├── HomeView.vue
│           ├── LoginView.vue
│           └── NotFoundView.vue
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
- One consolidated `schema.sql`; no per-module DDL duplicates or migrations in this phase.
- Master Blueprint controls ERP-wide scope; each module has one blueprint and one workflow.
- The frontend is a **minimal implementation exception** to the former design-only phase: shell, routing and presentation-side session boundaries only. Backend implementation and module screens remain deferred.
- No duplicated permission catalog or fake authentication. Server must ultimately enforce authorization.
- Fee Management V1 has 17 tables. The earlier 18-table draft is superseded; `fee_refund_allocations` is intentionally omitted because V1 refunds use verified net account credit and ledger posting.
