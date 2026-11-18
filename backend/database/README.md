# Database foundation

`schema.sql` is the authoritative initial database creation script for the foundation. It now defines 5 baseline tables and 18 Fee Management V1 tables (23 total), in dependency order. It is **not** a migration; do not run automatically, reset existing databases or use it on nonempty production databases.

Fee structures are Institute + CTS Trade only. No academic year, session, course year, batch type or applicability table is included. The old standalone fee-structure migration was retired to prevent duplicate CREATE TABLE statements.

**Foundation gaps:** `users` and `enrollments` are not created yet; their corresponding actor/enrollment ID columns are placeholders and will need foreign keys when the parent tables are defined. The `fee_refund_allocations.source_id` polymorphic reference and event `source_id` fields require validated application-side relationships. Financial immutability, approval transitions, account/charge association, amount allocation limits, date policies and same-institute authorization are not established by DDL alone.

Do not implement a migration runner, run the schema, or add tests until separately requested. Future migrations belong in `migrations/` once the implementation phase starts.
