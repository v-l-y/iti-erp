# Multi-Institute ITI ERP

Bihar private ITI multi-institute ERP. Blueprint-led project with proposed backend schema and a minimal frontend application scaffold.

## Sources of truth
- [Master Blueprint](docs/MASTER_BLUEPRINT.md)
- [Master Workflow](docs/MASTER_WORKFLOW.md)
- [Project Structure](docs/PROJECT_STRUCTURE.md)
- [Authentication Blueprint](docs/modules/authentication/BLUEPRINT.md) / [Workflow](docs/modules/authentication/WORKFLOW.md)
- [Fee Management Blueprint](docs/modules/fee-management/BLUEPRINT.md) / [Workflow](docs/modules/fee-management/WORKFLOW.md)
- [Admission Blueprint](docs/modules/admission/BLUEPRINT.md) / [Workflow](docs/modules/admission/WORKFLOW.md)
- Proposed consolidated database schema: [backend/database/schema.sql](backend/database/schema.sql)

## Implemented versus planned
- **Implemented:** minimal Vue 3/Vite frontend scaffold, layout, routes, API transport abstraction and a provisional authenticated-route boundary. See [frontend README](frontend/README.md).
- **Not implemented:** authentication backend, working sign-in, module screens, backend APIs, migrations, database execution and tests.
- **Design only:** backend schema and module workflows. Admission and enrollment tables are present in the proposed schema; backend/API persistence is not implemented. The consolidated Fee Management schema contains 17 fee tables.

Do not mistake the frontend's provisional `/api/me` contract for an available API.
