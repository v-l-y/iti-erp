<?php
declare(strict_types=1);

// Record whether a withdrawal or cancellation freed its batch seat. That decision belongs to the day it happened
// (17 December 2026): a later admission-date change must not recalculate it. Existing rows are therefore added as
// FALSE and are never backfilled from today's closing date. Additive and re-runnable.
//   php backend/bin/upgrade-enrollment-seat-release.php --database=<name> [--apply]
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/../src/Core/bootstrap.php';

try {
    $apply = false;
    $target = null;
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--apply') $apply = true;
        elseif (preg_match('/^--database=([A-Za-z0-9_]+)$/D', $arg, $m)) $target = $m[1];
        else throw new InvalidArgumentException('Use --database=<name> [--apply].');
    }
    if (!in_array(ApiConfig::get('DB_HOST'), ['127.0.0.1', 'localhost', '::1'], true)) {
        throw new RuntimeException('This upgrade supports local databases only.');
    }
    $db = Database::connection();
    $database = $db->query('SELECT DATABASE()')->fetchColumn();
    echo "Target: {$database}; mode: ", $apply ? 'APPLY' : 'PREVIEW', PHP_EOL;
    if ($apply && $target !== $database) throw new RuntimeException('Apply requires --database matching the configured database. Back up first.');

    $exists = (bool) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'enrollments' AND COLUMN_NAME = 'seat_released'")->fetchColumn();
    if ($exists) {
        echo "Nothing to do: enrollments.seat_released is present. Existing rows are left as recorded; do not backfill from a later closing-date change.\n";
        exit(0);
    }
    $sql = 'ALTER TABLE enrollments ADD COLUMN seat_released BOOLEAN NOT NULL DEFAULT FALSE AFTER ended_reason';
    echo $sql, ";\n";
    echo "Existing withdrawn or cancelled enrollments stay occupied; the flag is set only by a future status change.\n";
    if ($apply) $db->exec($sql);
    echo $apply ? "Applied.\n" : "Preview only. Back up, then re-run with --apply --database={$database}.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Upgrade failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
