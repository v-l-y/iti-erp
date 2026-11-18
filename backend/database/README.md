# Database baseline

`schema.sql` is pre-existing and unchanged. Apply only after review, on an explicitly selected database; never auto-run or reset it on application startup.

Place future reviewed, ordered migrations in `migrations/` using timestamped filenames. A migration runner and migration ledger have **not** been implemented. Preserve institute foreign keys and historical accounting records; migrations require rollback planning and isolation tests.
