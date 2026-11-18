# Fee Structure V1.0 — Frozen Design

Date: 2026-11-18
Scope: Fee Structure configuration within the complete 18-table Fee Management foundation schema.
Database: MySQL 8.0.16+
Status: Design frozen; foundation schema is written but not executed.

## Business identity

A fee structure belongs to exactly one **Institute** and one **CTS Trade**.

**Do not attach fee structures to academic years, sessions, course years, batches, or batch types.** In particular, no `fee_structure_applicabilities` table is permitted.

Fees are broken down by institute-scoped fee heads. Each structure has numbered, immutable active/inactive historical versions. Only one ACTIVE version is allowed for an Institute + CTS Trade at a time. To revise a fee structure, create a DRAFT new version; when activating it, mark the old version INACTIVE and activate the new version in one locked database transaction. Once a version has been activated it is never modified, even after becoming INACTIVE. Keep past student fee charges unchanged.

## Storage

- `fee_heads`: institute-owned categories, unique `(institute_id, head_code)`; non-destructive deactivation.
- `fee_structures`: Institute + CTS Trade, version, unique `(institute_id, structure_code, version_no)`; generated `active_trade_id` plus unique `(institute_id, active_trade_id)` enforces at most one ACTIVE version per trade/institute in MySQL.
- `fee_structure_items`: head-wise monetary amounts, composite FKs enforce same-institute references, unique head per structure.

`effective_from` and `effective_to` record historical business validity only; they do not create a year/session/batch link. Application must validate coherent effective periods and ensure the new version is appropriate when activated. Future-dated activation should not automatically select a different version unless a separate reviewed scheduling workflow is added.

`created_by` and `activated_by` are stored as actor identifiers, but no users table exists in the repository baseline yet, so user foreign keys must be added when the users table is introduced. All other presently resolvable FKs are included.

## Rules

1. All fees use `DECIMAL(12,2)` in INR; amounts must be nonnegative, and activation requires at least one item with total greater than zero.
2. Fee head codes are unique per institute. A head referenced by existing structure items cannot be deleted.
3. Structure versions are positive integers. Structure codes must remain stable across revisions of the same structure; institute/trade/version conflicts are rejected.
4. All cross-table writes validate institute ownership server-side in addition to composite FKs.
5. No overlapping ACTIVE versions for the same institute/trade; no in-place edits after activation.
6. Applying a structure to student fees creates independent historical charge snapshots. Subsequent edits/versions never rewrite those charges.
7. No schema execution, seed data, test runner, payment services, or frontend implementation in this change.

## Files

- Initial SQL: `backend/database/schema.sql` (contains all 18 fee tables)
- Initial foundation schema now includes fee management. The standalone fee migration is retired.

## Implementation acceptance review

- Tables and foreign keys reference the existing `institutes(id)` and `cts_trades(id)` only.
- No academic-year/session/course-year/batch columns or applicability table.
- Version history retained and unique active Institute + CTS Trade enforced at DB layer.
- Deployment requires a future migration runner and explicit review of current live schema before execution.

## Financial dependency integrity

The full foundation schema now guards payment/waiver allocations and charge adjustments by same-institute + same-account composite FKs. A student charge's source item must match its fee structure and fee head. Further immutable-version, cash drawer open-state and money-aggregation validation is a mandatory transactional service implementation gate; static DDL alone is not a production verification.

### Foundation trigger guards

MySQL triggers now reject updates/deletes to posted ledgers and cash movements, modification of activated fee structure versions/items, and movements on closed drawers. Financial posting, aggregate limits, user/enrollment foreign keys, refund source verification and concurrency controls still require later application integration and runtime verification; do not describe them as implemented.
