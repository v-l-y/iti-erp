# ITI ERP - Master Blueprint

## Scope
Blueprint-led, multi-institute, institute-operated ITI ERP for Bihar private ITIs. Backend routes currently cover authentication/onboarding, institute-scoped core masters, academics/admissions, exams/certificates, and major fee workflows. The proposed schema and module blueprints/workflows remain the design authority; it has not been applied to a database.

## Design boundaries
- Core: CTS trades, institutes, shifts, trade units, ITSU registry.
- Shared CTS trades and shifts may be deactivated or reactivated. Existing records remain; inactive trades cannot be used for new ITSU mappings or batches, and inactive shifts cannot be used for new ITSU mappings or batches.
- Institute trade units and ITSU registrations may also be deactivated or reactivated. Existing academic records remain; inactive trade units cannot be used for new ITSU mappings or batches, and inactive ITSU registrations cannot be used for new batches.
- Institute ERP modules: Authentication, Institute/Core Setup, Academics and Admission, Examination and Certification, and Fee Management.
- Each institute owns its operational records. Shared master data is identified explicitly; tenant-specific actions must be scoped to the authenticated institute.
- Global role-permission grants do not provide institute access without an active institute-scoped user role; absent grants deny access.
- Authentication exception: a verified, trusted-invited Principal candidate may create only their first institute through one-time, atomically consumed setup authorization. No membership bypass is allowed for existing institute data. See Authentication Blueprint and Workflow.
- Module blueprints cannot override this master blueprint. Resolve contradictions here before proceeding.
- `backend/database/schema.sql` is the sole consolidated proposed DDL, not migration scripts.
- Document **existing** schema separately from **planned** schema. A blueprint is not proof of implementation.

## Canonical academic relationships
Global CTS trade -> institute -> trade unit -> ITSU -> batch -> admission/enrollment -> student fee account. The target design introduces a shared **Academic Intake** calendar reference, replacing the separate Academic Year selector for new intake-based admissions only after a safe, validated migration. Each intake identifies the DGT session and one training pattern: REGULAR (1-/2-year trades), BATCH_I (eligible 6-month trades), or BATCH_II (eligible 6-month trades). A session can have all three patterns; they are not three independent academic years. A calendar record holds the official applicable admission opening (nullable until formally known), admission cutoff, training commencement, applicable training-period end, source order reference, and status. Opening dates must not be invented; amended dates must retain prior values, applicability, reason, official reference, actor and timestamp. A calendar amendment must not silently rewrite institute-specific historical plans.

Each batch belongs to one institute, one active/eligible ITSU, and one Academic Intake, has a generated institute-unique batch code and a controlled lifecycle. The batch type is derived from the linked intake, not entered redundantly. Admission always references the original institute batch; no new admission or batch is created for Course Year 2. Admission eligibility enforces the effective date window and applicable official intake/ITSU rules on the server, including any approved extensions; an unknown opening date requires a verified policy before accepting an admission. The original intake association remains fixed for audit.

Batch course-year rows are children of the original batch: one row for a 1-year or 6-month trade, and two for a 2-year trade. Course Year 1 defaults to the applicable official training period; Course Year 2 can remain PLANNED with nullable dates until the next applicable DGT calendar is available. Course-year training dates are institute-effective plans distinct from shared calendar reference dates; authorised changes preserve before/after date history, reason, actor and timestamp. Create the course-year rows atomically with the batch rather than asking the Principal to create them independently. Detailed AITT schedule, results and certificates remain in the Examination module. The ERP consumes official DGT/State calendars; it does not administer, issue or publish them.

**Implementation state (20 Nov 2026):** The fresh-install DDL, Academic Intake operator CLI, core Batch/Admission PHP endpoints and Vue Batch/Admission views have been switched to Academic Intakes on GitHub `main`. Batch creation now atomically creates course-year children and admission creation enforces an active batch and verified intake admission opening/cutoff. Existing MySQL databases have **not** been migrated: old rows require explicit, official-calendar-backed intake mapping and preflight checks. No local PHP lint, database migration, browser workflow or regression-suite pass has been demonstrated for these commits. Do not deploy this updated application against an unmigrated database. Preserve historical admissions, enrollments, exam attempts, fees and institute isolation. Detailed ITSU regulatory eligibility and amendment-applicability verification still require local testing.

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

## Current frontend implementation
The Vue 3/Vite frontend has a public, local-only `/ui` preview and a protected `/app` workspace. The protected workspace uses the backend login, session, CSRF and institute context. First-institute setup, core masters, Academic Years, batches, admissions, exams/certificates and major fee operations are connected to their APIs. Receipt and fee-ledger registers are read-only; account history includes charges, payments, receipts, ledger entries and due-date changes. Access context is live; a Principal with `users.manage` can grant/revoke Administrator memberships. Invitations and global permission grants use trusted CLI tools. The frontend must use the server response and must not treat UI state as authorization, implement mock login, bypass authorization or claim server-side enforcement.

## Implementation and verification boundaries
- `backend/database/schema.sql` is the consolidated fresh-install DDL. Dated upgrade scripts are provided for older database copies; they have not been demonstrated against the user's Windows MySQL instance.
- Fee adjustment/waiver/reversal posting now includes fee-account locking and due-date reconciliation. Execution is unverified until local transaction and browser tests pass.
- Re-admission can explicitly reuse a recorded institute trainee, with identity matching and pending/active admission restrictions. Shared mobile/email never automatically merges identities.
- Postman release regression cases are included, but no claim is made that they passed on the latest commit.
- Seed datasets, automated local execution, deployment and live business operations are not evidenced by the GitHub source.
- Preserve existing data and locally uncommitted work; do not run blanket resets or destructive migrations.

## Status
The backend has PHP API routes for authentication/onboarding, institute-scoped core records, Academic Years/batches/course-year plans, admissions/enrollment status, exam attempts/certificate issue, and Fee Management posting/approval and read workflows. Trusted server operators maintain shared CTS trades, shifts and Academic Years through the PHP CLI. Institute workspaces select these records. Batch status transitions are limited to PLANNED → ACTIVE/CANCELLED and ACTIVE → COMPLETED/CANCELLED. The proposed DDL includes institute course-year plans with training dates and a focused date-change history. Exam history is enrollment-scoped; supplementary attempts retain earlier outcomes. Enrollment completion requires the latest result for every required Course Year to be PASS; withdrawal and cancellation retain a reason and actor. Authorized exam-result corrections are limited to the latest attempt on an active enrollment before certificate issue; each correction requires a reason and preserves before/after snapshots. Official exam thresholds and certificate fields must not be invented. None of the DDL is applied to a live database. The frontend connects authentication, institute setup, core masters, academics/admissions, exams/certificates, fee workflows, and student fee-account history. Administrator membership management is Principal-only; invitations and global permission grants remain trusted CLI operations.

