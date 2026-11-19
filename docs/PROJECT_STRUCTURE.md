# ITI ERP — Project Structure

```text
iti-erp/
├── README.md
├── .gitignore
├── .editorconfig
├── backend/
│   ├── bin/                   # Trusted operator setup tools
│   ├── database/schema.sql    # Proposed consolidated DDL
│   ├── public/                # API entry point and router
│   └── src/                   # Authentication, core and module APIs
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
- One consolidated proposed `schema.sql`; no per-module DDL duplicates or migrations in this phase.
- Master Blueprint controls ERP-wide scope; each module has one blueprint and one workflow.
- The protected frontend connects authentication, first-institute setup, core masters, academics/admissions, exams/certificates and major fee workflows. Fee-account detail includes charges, payments, receipts, ledger entries and due-date history; a Principal with `users.manage` can grant/revoke Administrator memberships, while global permission grants remain CLI-managed.
- No duplicated permission catalog or fake authentication. The server enforces authorization for connected routes.
- Fee Management V1 has 17 tables. The earlier 18-table draft is superseded; `fee_refund_allocations` is intentionally omitted because V1 refunds use verified net account credit and ledger posting.
