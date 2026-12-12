<?php
declare(strict_types=1);

// Adds the CANCELLED state and cancellation reason to payment reversals, and cancellation
// details to refunds. A cancelled request keeps the original request row for audit.
//   php backend/bin/upgrade-fee-cancelled-state.php --database=<name> [--apply]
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
    $constraintExists = static function (string $table, string $name) use ($db): bool {
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?'
        );
        $stmt->execute([$table, $name]);
        return (bool) $stmt->fetchColumn();
    };

    $statements = [];
    $status = $db->prepare(
        "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fee_payment_reversals' AND COLUMN_NAME = 'status'"
    );
    $status->execute();
    if (!str_contains((string) $status->fetchColumn(), "'CANCELLED'")) {
        $statements[] = "ALTER TABLE fee_payment_reversals MODIFY COLUMN status ENUM('PENDING','APPROVED','REJECTED','EXECUTED','CANCELLED') NOT NULL DEFAULT 'PENDING'";
    }
    foreach ([
        ['fee_payment_reversals', 'cancelled_reason', 'ALTER TABLE fee_payment_reversals ADD COLUMN cancelled_reason TEXT NULL AFTER reason'],
        ['fee_payment_reversals', 'cancelled_by', 'ALTER TABLE fee_payment_reversals ADD COLUMN cancelled_by BIGINT UNSIGNED NULL AFTER approved_by'],
        ['fee_payment_reversals', 'cancelled_at', 'ALTER TABLE fee_payment_reversals ADD COLUMN cancelled_at DATETIME NULL AFTER reversed_at'],
        ['fee_refunds', 'cancelled_reason', 'ALTER TABLE fee_refunds ADD COLUMN cancelled_reason TEXT NULL AFTER reason'],
        ['fee_refunds', 'cancelled_by', 'ALTER TABLE fee_refunds ADD COLUMN cancelled_by BIGINT UNSIGNED NULL AFTER paid_by'],
        ['fee_refunds', 'cancelled_at', 'ALTER TABLE fee_refunds ADD COLUMN cancelled_at DATETIME NULL AFTER refunded_at'],
    ] as [$table, $column, $sql]) {
        if (!$columnExists($table, $column)) $statements[] = $sql;
    }
    if (!$constraintExists('fee_payment_reversals', 'fk_fee_reversal_cancelled_by')) {
        $statements[] = 'ALTER TABLE fee_payment_reversals ADD CONSTRAINT fk_fee_reversal_cancelled_by FOREIGN KEY (cancelled_by) REFERENCES users(id) ON DELETE RESTRICT';
    }
    if (!$constraintExists('fee_refunds', 'fk_fee_refund_cancelled_by')) {
        $statements[] = 'ALTER TABLE fee_refunds ADD CONSTRAINT fk_fee_refund_cancelled_by FOREIGN KEY (cancelled_by) REFERENCES users(id) ON DELETE RESTRICT';
    }

    if ($statements === []) {
        echo "Nothing to do.\n";
    } else {
        foreach ($statements as $sql) {
            echo $sql, ";\n";
            if ($apply) $db->exec($sql);
        }
        echo $apply ? "Fee cancellation upgrade complete.\n" : "Preview only; no changes made.\n";
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Fee cancellation upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
