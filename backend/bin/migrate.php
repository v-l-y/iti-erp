<?php
declare(strict_types=1);

// Applies the numbered schema changes in backend/database/migrations that this database does not have yet.
//   php backend/bin/migrate.php                              list applied and pending migrations (changes nothing)
//   php backend/bin/migrate.php --database=<name> --apply    apply the pending ones, after a backup
// A database built before the migration register needs its baseline first: run schema-upgrade-check.php --baseline.
if (PHP_SAPI !== 'cli') {
    exit(2);
}
require_once __DIR__ . '/../src/Core/bootstrap.php';
require_once __DIR__ . '/../src/Core/Migrations.php';

try {
    $apply = false;
    $target = null;
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--apply') {
            $apply = true;
        } elseif (preg_match('/^--database=([A-Za-z0-9_]+)$/D', $arg, $match) === 1) {
            $target = $match[1];
        } else {
            throw new InvalidArgumentException('Use --database=<name> [--apply].');
        }
    }
    $db = Database::connection();
    $database = $db->query('SELECT DATABASE()')->fetchColumn();
    echo "Target: {$database}; mode: ", $apply ? 'APPLY' : 'PREVIEW', PHP_EOL;
    if ($apply && $target !== $database) {
        throw new RuntimeException('Apply requires --database matching the configured database. Back up first.');
    }
    // Two runs at the same time (for example two cron jobs) must not apply the same file.
    if ($apply && (int) $db->query("SELECT GET_LOCK('iti_erp_migrate', 0)")->fetchColumn() !== 1) {
        throw new RuntimeException('Another migration run is in progress.');
    }

    $migrations = new Migrations($db);
    $applied = $migrations->applied();
    if (!in_array(Migrations::BASELINE, $applied, true)) {
        throw new RuntimeException('No baseline is recorded. Run schema-upgrade-check.php --baseline first (DEPLOYMENT.md, section 6).');
    }
    $pending = array_values(array_diff(array_keys(Migrations::files()), $applied));
    echo 'Applied: ', count($applied), '; pending: ', count($pending), PHP_EOL;
    foreach ($pending as $name) {
        if ($apply) {
            $migrations->apply($name);
        }
        echo $apply ? 'applied ' : 'pending ', $name, PHP_EOL;
    }
    echo $pending === [] ? "Nothing to do.\n" : ($apply ? "Migrations complete.\n" : "Preview only; no changes made.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Migration: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
