<?php
declare(strict_types=1);

// Adds the Principal's decision reason (required when rejecting) to fee adjustments, waivers,
// refunds and payment reversals. Additive and nullable: existing rows keep no reason.
//   php backend/bin/upgrade-fee-decision-reason.php --database=<name> [--apply]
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

    $columnExists = static function (string $table, string $column) use ($db): bool {
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $stmt->execute([$table, $column]);
        return (bool) $stmt->fetchColumn();
    };

    $statements = [];
    foreach ([
        'student_fee_charge_adjustments' => 'reason',
        'fee_waivers' => 'reason',
        'fee_refunds' => 'cancelled_reason',
        'fee_payment_reversals' => 'cancelled_reason',
    ] as $table => $after) {
        if (!$columnExists($table, 'decision_reason')) {
            $statements[] = "ALTER TABLE {$table} ADD COLUMN decision_reason TEXT NULL AFTER {$after}";
        }
    }

    if ($statements === []) {
        echo "Nothing to do.\n";
    } else {
        foreach ($statements as $sql) {
            echo $sql, ";\n";
            if ($apply) $db->exec($sql);
        }
        echo $apply ? "Fee decision reason upgrade complete.\n" : "Preview only; no changes made.\n";
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Fee decision reason upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
