# Multi-Institute ITI ERP — Foundation

Foundation-only planning repository for Bihar private ITI institutes. No backend, frontend, APIs, migrations or tests are implemented at this stage.

## Single source of truth
- [Master Blueprint](docs/MASTER_BLUEPRINT.md)
- [Master Workflow](docs/MASTER_WORKFLOW.md)
- [Project Structure](docs/PROJECT_STRUCTURE.md)
- [Authentication Blueprint](docs/modules/authentication/BLUEPRINT.md) / [Workflow](docs/modules/authentication/WORKFLOW.md)
- [Fee Management Blueprint](docs/modules/fee-management/BLUEPRINT.md) / [Workflow](docs/modules/fee-management/WORKFLOW.md)
- [Admission Blueprint](docs/modules/admission/BLUEPRINT.md) / [Workflow](docs/modules/admission/WORKFLOW.md)
- Consolidated schema: [backend/database/schema.sql](backend/database/schema.sql). Never auto-apply to an existing database.

Blueprint and workflow documents specify proposed behavior, not implemented code. Authentication is represented by eight design-only tables in `schema.sql` (no runtime or database execution). Admission schema remains pending, and the current Fee schema has 17 tables despite the earlier 18-table requirement.
