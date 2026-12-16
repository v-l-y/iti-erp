<?php
declare(strict_types=1);

// Record that a withdrawal or cancellation freed its batch seat (owner decision, 17 December 2026), so a later
// change of the intake's closing date cannot take a freed (perhaps refilled) seat back.
// Enrollments already withdrawn or cancelled on or before their intake's current closing date are marked as freed.
// Additive and re-runnable.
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
    $released = "FROM enrollments e
        JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
        JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
        JOIN academic_intakes ai ON ai.id = b.academic_intake_id
        WHERE e.status IN ('WITHDRAWN','CANCELLED') AND DATE(e.ended_at + INTERVAL 330 MINUTE) <= ai.admission_end_date";
    $count = (int) $db->query('SELECT COUNT(*) ' . $released . ($exists ? ' AND e.seat_released = FALSE' : ''))->fetchColumn();
    if ($exists && $count === 0) {
        echo "Nothing to do: enrollments.seat_released is present and up to date.\n";
        exit(0);
    }
    $statements = [];
    if (!$exists) $statements[] = 'ALTER TABLE enrollments ADD COLUMN seat_released BOOLEAN NOT NULL DEFAULT FALSE AFTER ended_reason';
    if ($count > 0) {
        $statements[] = "UPDATE enrollments SET seat_released = TRUE, updated_at = updated_at
            WHERE id IN (SELECT id FROM (SELECT e.id {$released}) freed)";
    }
    echo "Enrollments whose seat is marked as freed: {$count}\n";
    foreach ($statements as $sql) {
        echo preg_replace('/\s+/', ' ', trim($sql)), ";\n";
        if ($apply) $db->exec($sql);
    }
    echo $apply ? "Applied.\n" : "Preview only. Back up, then re-run with --apply --database={$database}.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Upgrade failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
