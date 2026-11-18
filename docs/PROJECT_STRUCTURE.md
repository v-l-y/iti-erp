# ITI ERP — Project Structure

```text
iti-erp/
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

This tree specifies the **foundation document locations**, not a claim that other pre-existing repository files were deleted. `schema.sql` is a single consolidated DDL file. Module blueprint files describe requirements and proposed data design; workflow files describe user actions and state changes.

No module-specific migrations, APIs, UI, tests, implementation classes or duplicate schema files should be introduced during this phase. Existing unrelated code must be reviewed separately before removal.

Changes to field names or constraints must be reconciled between `schema.sql`, the corresponding module blueprint and `MASTER_BLUEPRINT.md`.
