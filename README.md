# Multi-Institute ITI ERP

Bihar private ITI ERP with a PHP/MySQL API and a Vue 3/Vite frontend.

## Sources of truth

- [Master Blueprint](docs/MASTER_BLUEPRINT.md)
- [Master Workflow](docs/MASTER_WORKFLOW.md)
- [Project Structure](docs/PROJECT_STRUCTURE.md)
- [Backend API Contract](docs/API_CONTRACT.md)
- [Authentication Blueprint](docs/modules/authentication/BLUEPRINT.md) / [Workflow](docs/modules/authentication/WORKFLOW.md)
- [Fee Management Blueprint](docs/modules/fee-management/BLUEPRINT.md) / [Workflow](docs/modules/fee-management/WORKFLOW.md)
- [Admission Blueprint](docs/modules/admission/BLUEPRINT.md) / [Workflow](docs/modules/admission/WORKFLOW.md)
- [Examination and Certification Blueprint](docs/modules/examination/BLUEPRINT.md) / [Workflow](docs/modules/examination/WORKFLOW.md)
- Proposed consolidated DDL: [backend/database/schema.sql](backend/database/schema.sql)

## Current implementation

- **Backend:** PHP API for authentication and account setup, institute creation, core masters, Academic Years, batches, admission/enrollment, exams/certificates and fee workflows. The SQL file is proposed DDL and must be applied to a configured MySQL database before use. See [backend README](backend/README.md) for routes and setup.
- **Connected frontend:** login, invite activation, password reset-token use, sign-out and institute selection; first-institute setup; CTS trades, trade units, shifts, ITSU, Academic Years, batches, institute Course Year plans and training-date history, admission applications/decisions, and enrollment completion/withdrawal/cancellation; exam attempts, subject results and reasoned result corrections, plus certificates; fee setup, account opening, payments, adjustments, waivers, refunds, reversals and cash drawers.
- **Preview-only frontend:** `/ui`; it stores local drafts only. The protected `/app` includes account drill-down history and read-only receipt/fee-ledger registers. The access screen reads live context; a Principal with `users.manage` can grant/revoke Administrator memberships. Invitations and global permission grants remain trusted CLI operations.
- **Not part of the current implementation:** database migrations, external email delivery, unsupported admission fields such as APAAR consent, and some enrollment correction/state transitions. Training dates are institute-managed course-year records; this ERP does not publish or administer DGT calendars.

The protected `/app` routes use the backend session and CSRF contract. The server enforces permission checks and institute boundaries; frontend checks are never security controls. `/ui` is a separate non-authenticated preview that does not persist data.

