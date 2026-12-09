# Documentation index

This index lists the project documentation. All links are relative to this folder unless stated otherwise.

## Start here

| Document | Purpose |
|---|---|
| [Project README](../README.md) | Quick start, local run, trusted master data |
| [Deployment and backup](../DEPLOYMENT.md) | Server setup, backups, upgrades and Hostinger runbook |
| [Master Blueprint](MASTER_BLUEPRINT.md) | Scope, cross-module policy and regulatory rules (source of truth) |
| [Master Workflow](MASTER_WORKFLOW.md) | Operational order in which institute staff perform the work |

## Architecture and reference

| Document | Purpose |
|---|---|
| [Project Structure](PROJECT_STRUCTURE.md) | Source layout and documentation map |
| [API Contract](API_CONTRACT.md) | HTTP conventions, admission controls, lifecycle and shared errors |
| [Database Structure](DATABASE.md) | Table groups, keys and relationship map (50 tables) |
| [Permissions](PERMISSIONS.md) | Role catalogues, permission codes and boundaries |
| [Error Codes](ERROR_CODES.md) | Stable API error-code catalogue |
| [Open Decisions](OPEN_DECISIONS.md) | Unresolved regulatory and business questions |
| [Changelog](CHANGELOG.md) | Dated owner decisions and documentation changes |
| [Academic Session Review](ACADEMIC_SESSION_REVIEW.md) | Point-in-time 2 December 2026 verification record |
| [End-to-end audit report](AUDIT_REPORT.md) | Point-in-time 9 December 2026 functional audit record |
| [UI/UX audit](UI_UX_AUDIT.md) and [final report](UI_UX_AUDIT_FINAL.md) | Point-in-time 9 December 2026 UI/UX audit records |

## Module documents

| Module | Documents |
|---|---|
| Authentication | [Blueprint](modules/authentication/BLUEPRINT.md) · [Workflow](modules/authentication/WORKFLOW.md) |
| Institute setup and core masters | [Blueprint](modules/institute/BLUEPRINT.md) |
| Batch, Academic Intake and Course Year | [Blueprint](modules/academic/BLUEPRINT.md) |
| Admission | [Blueprint](modules/admission/BLUEPRINT.md) · [Workflow](modules/admission/WORKFLOW.md) |
| Examination | [Blueprint](modules/examination/BLUEPRINT.md) · [Workflow](modules/examination/WORKFLOW.md) |
| Certificate (NTC) | [Certificate workflow](CERTIFICATE_WORKFLOW.md) |
| SIDH / DET integration | [SIDH integration](SIDH_INTEGRATION.md) |
| Fee Management | [Blueprint](modules/fee-management/BLUEPRINT.md) · [Workflow](modules/fee-management/WORKFLOW.md) |

## Source-of-truth order

1. [Master Blueprint](MASTER_BLUEPRINT.md) and confirmed owner decisions.
2. Module blueprint (data and business rules for that module).
3. Module workflow (operational transitions and failure paths).
4. `backend/database/schema.sql` (current DDL representation).
5. The API implementation in `backend/src/Modules/**`.

A module document must not override the Master Blueprint. If documents disagree, the Master Blueprint and the confirmed decisions win until the conflict is resolved and recorded in the [Changelog](CHANGELOG.md).

## Documentation maintenance

- Keep one authoritative statement per rule; link to it instead of copying it.
- Label implemented, historical/proposed and **OPEN** behaviour separately.
- Record unresolved questions in [Open Decisions](OPEN_DECISIONS.md), not as guesses.
- Do not document features that were removed. The retired imports, seat matrix, instructor IPRN and other removals are listed in the [Changelog](CHANGELOG.md).
