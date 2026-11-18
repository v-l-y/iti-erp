# Database foundation

`schema.sql` is the authoritative initial database creation script for the foundation. It now defines 5 baseline tables and 18 Fee Management V1 tables (23 total), in dependency order. It is **not** a migration; do not run automatically, reset existing databases or use it on nonempty production databases.

Fee structures are Institute + CTS Trade only. No academic year, session, course year, batch type or applicability table is included. The old standalone fee-structure migration was retired to prevent duplicate CREATE TABLE statements.

**Foundation gaps:** `users` and `enrollments` are not created yet; their corresponding actor/enrollment ID columns are placeholders and will need foreign keys when the parent tables are defined. The `fee_refund_allocations.source_id` polymorphic reference and event `source_id` fields require validated application-side relationships. Financial immutability, approval transitions, account/charge association, amount allocation limits, date policies and same-institute authorization are not established by DDL alone.

Do not implement a migration runner, run the schema, or add tests until separately requested. Future migrations belong in `migrations/` once the implementation phase starts.

## Financial integrity review (2026-11-18)

Schema now uses composite tenant/account keys for payment and waiver allocations and adjustments, plus same-structure/head source charge consistency. DB CHECK constraints verify core approval/drawer closing fields. **The initial schema is not a runtime financial engine**: aggregate allocations, refund availability, immutable posted rows, cash drawer status at transaction time, transactional ledger and receipts still require service-level locking and atomic posting; these are explicitly contracted at the end of schema.sql. Users and enrollments remain pending tables. No DB execution or migration was done.

### Foundation database triggers

The initial schema includes MySQL CLI `DELIMITER` trigger guards for activated fee structure immutability, immutable posted ledger/cash movements, and closed drawer protections. The schema is intended for MySQL CLI import; a naïve PDO SQL splitter cannot parse `DELIMITER`. It has **not** been executed. Domain services must also lock the relevant fee account and cash drawer rows, enforce aggregate payment/waiver/refund limits, verify all polymorphic source references, apply actor/RBAC checks, and atomically post receipts, ledger and money movements. These runtime behaviors are not complete while authentication/enrollment APIs are missing.

## Protected service layer (foundation)

\`backend/src/Fee/Money.php\`, \`FeeAccountService.php\`, and \`FeePostingService.php\` now contain core transaction-oriented commands. They are not exposed through HTTP. Account locking, amount checks, idempotency, independent approval, immutable ledger posting, receipt creation and cash reconciliation are implemented in those classes. Effective application requires a verified Principal/Administrator session authorizer and completed users/enrollments schema. For source verification and concurrent mutations, the runtime code still needs MySQL and adversarial tests.

This repository has NOT executed the database script or verified its triggers with a MySQL server.
