<?php
declare(strict_types=1);

// Security hardening follow-up (additive, idempotent, local databases only):
//   - email_outbox.expires_at (short expiry for pending rows) and wider encrypted token column;
//   - bulk_operations.claim_token and bulk_operation_items.claim_token (worker claim fencing).
//   php backend/bin/upgrade-security-hardening.php --database=<name> [--apply]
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
    if ($apply && $target !== $database) {
        throw new RuntimeException('Apply requires --database matching the configured database. Back up first.');
    }

    $scalar = static function (string $sql, array $params) use ($db): bool {
        $query = $db->prepare($sql);
        $query->execute($params);
        return (bool) $query->fetchColumn();
    };
    $columnExists = static fn(string $table, string $column): bool => $scalar(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$table, $column]
    );
    $columnType = static function (string $table, string $column) use ($db): string {
        $query = $db->prepare(
            'SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $query->execute([$table, $column]);
        return (string) $query->fetchColumn();
    };

    $steps = [];
    if (!$columnExists('email_outbox', 'expires_at')) {
        $steps[] = 'ALTER TABLE email_outbox ADD COLUMN expires_at DATETIME(6) NULL AFTER available_at';
    }
    if (str_contains(strtolower($columnType('email_outbox', 'token')), 'varchar(128)')) {
        $steps[] = 'ALTER TABLE email_outbox MODIFY COLUMN token VARCHAR(256) NULL';
    }
    if (!$columnExists('bulk_operations', 'claim_token')) {
        $steps[] = 'ALTER TABLE bulk_operations ADD COLUMN claim_token VARCHAR(64) NULL AFTER started_at';
    }
    if (!$columnExists('bulk_operation_items', 'claim_token')) {
        $steps[] = 'ALTER TABLE bulk_operation_items ADD COLUMN claim_token VARCHAR(64) NULL AFTER processed_at';
    }

    foreach ($steps as $sql) {
        echo $sql, ";\n";
        if ($apply) $db->exec($sql);
    }
    echo ($steps === []) ? "Nothing to do.\n" : ($apply ? "Security hardening upgrade complete.\n" : "Preview only; no changes made.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Security hardening upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
