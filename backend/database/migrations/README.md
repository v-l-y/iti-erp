# Migrations

One file per schema change after the 19 December 2026 baseline, named `NNNN_short_name.php` (for example
`0001_add_batch_note.php`) and run in number order by `php backend/bin/migrate.php`. Each file returns a function:

```php
<?php
declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec('ALTER TABLE batches ADD COLUMN note VARCHAR(255) NULL AFTER status');
};
```

- Make the same change in `schema.sql`. Never edit `baseline.sql`, or a migration that has been applied anywhere. (Once, on
  23 December 2026, the column name `row_number` was put in backticks there, because MariaDB 10.7+ and MySQL 8 reserve
  that word; the table it creates is the same.)
- MySQL commits each `ALTER` at once, so keep one schema change per file. A failed file is not recorded and runs again.
- `php backend/tests/schema-parity-test.php` (also in CI) checks that the baseline plus migrations equals `schema.sql`.
