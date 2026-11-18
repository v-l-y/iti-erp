# ITI ERP — Master Blueprint

## Scope
Blueprint-led, multi-institute, institute-operated ITI ERP for Bihar private ITIs. Backend API implementation has started with authentication/onboarding and institute-scoped core master reads/writes for CTS trades, shifts, trade units and ITSU. The proposed schema and module blueprints/workflows remain the design authority; academic-year/batch and business-module APIs are still pending.

## Design boundaries
- Core: CTS trades, institutes, shifts, trade units, ITSU registry.
- Foundation modules: Authentication, Fee Management and Admission.
- Each institute owns its operational records. Shared master data is identified explicitly; tenant-specific actions must be scoped to the authenticated institute.
- Global role-permission grants do not provide institute access without an active institute-scoped user role; absent grants deny access.
- Authentication exception: a verified, trusted-invited Principal candidate may create only their first institute through one-time, atomically consumed setup authorization. No membership bypass is allowed for existing institute data. See Authentication Blueprint and Workflow.
- Module blueprints cannot override this master blueprint. Resolve contradictions here before proceeding.
- `backend/database/schema.sql` is the sole consolidated proposed DDL, not migration scripts.
- Document **existing** schema separately from **planned** schema. A blueprint is not proof of implementation.

## Canonical academic relationships
Global CTS trade -> institute -> trade unit -> ITSU -> batch -> admission/enrollment -> student fee account. Academic Year is common across institutes. Each batch belongs to one institute and ITSU. The original admission batch and admission academic year remain historically fixed. One-year and six-month trades use Course Year 1; two-year trades use Course Years 1 and 2. Six-month trades use Batch I / Batch II; longer trades use Regular. Training dates follow the applicable published DGT calendar period; an unavailable future calendar can leave a planned year without dates.

## Module contracts
- [Authentication Blueprint](modules/authentication/BLUEPRINT.md) and [Workflow](modules/authentication/WORKFLOW.md)
- [Fee Management Blueprint](modules/fee-management/BLUEPRINT.md) and [Workflow](modules/fee-management/WORKFLOW.md)
- [Admission Blueprint](modules/admission/BLUEPRINT.md) and [Workflow](modules/admission/WORKFLOW.md)
- [Examination and Certification Blueprint](modules/examination/BLUEPRINT.md) and [Workflow](modules/examination/WORKFLOW.md)

## Source-of-truth hierarchy
1. This master blueprint: system scope and cross-module policy.
2. Module blueprint: module-specific business and data rules.
3. Module workflow: operational transitions and failure paths.
4. `schema.sql`: current DDL representation, cross-checked against approved blueprints.
Changes require alignment across affected documents; do not silently create tables or change live behavior.

## Current frontend exception
A Vue 3/Vite frontend preview may provide Windows-style workspaces and draft forms for the approved core and module workflows. The screens may validate local drafts but must clearly state that records are not saved or submitted. The API now provides `GET /api/me` for authenticated user and institute access context; the frontend must use the server response and must not treat UI state as authorization. The UI must not implement mock login, bypass authorization, or claim server-side enforcement.

## Not in this phase
Business-module controllers/services/API endpoints, migrations, seed data, executable tests, deployments and live business operations. Preserve pre-existing project files until separately reviewed; no blanket deletion.

## Status
The backend has PHP API routes for authentication/onboarding, core institute reads/writes, Academic Year/Batch, admission/enrollment, exam attempts/certificate issue, and main Fee Management posting/approval flows. Authentication persistence is represented by eight proposed tables in the consolidated DDL. The proposed DDL includes academic-year, batch, student, admission, base enrollment, exam-attempt, subject-result and certificate records. Exam history is enrollment-scoped; supplementary attempts retain earlier outcomes. The workflow defines Course Year 1/2 and calendar-based training dates, but the current DDL does not persist course-year progression, DGT calendar-period linkage or per-year training dates. DGT calendar history, complete enrollment transitions and calendar linkage, corrections, and remaining fee/examination edge workflows remain pending. Exam-result aggregation, eligibility rules, and certificate authorization require workflow/API enforcement. None of the DDL is applied to a live database. The frontend provides a local-only, schema-led preview of institute setup, batches, admission, fees, exams, certificates and access screens; it is not yet connected to business-module persistence.
