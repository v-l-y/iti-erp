<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

require_once __DIR__ . '/../src/Core/ApiConfig.php';
$host = ApiConfig::get('DB_HOST', '127.0.0.1');
$port = ApiConfig::get('DB_PORT', '3306');
$database = ApiConfig::get('DB_NAME', '');
$user = ApiConfig::get('DB_USER', 'root');
$password = ApiConfig::get('DB_PASSWORD', '');
if ($database === '' || preg_match('/\A[A-Za-z0-9_]+\z/', $database) !== 1) {
    fwrite(STDERR, "Set a valid DB_NAME in backend/.env.\n");
    exit(2);
}

try {
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4", $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $tables = array_flip($pdo->query(
        'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
    )->fetchAll(PDO::FETCH_COLUMN));
    foreach (['fee_payments', 'fee_due_updates'] as $table) {
        if (!isset($tables[$table])) throw new RuntimeException("Required table '{$table}' is missing; this focused upgrade cannot initialize the full fee schema.");
    }

    $column = static function (string $table, string $name) use ($pdo): ?array {
        $query = $pdo->prepare('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
        $query->execute([$table, $name]);
        return $query->fetch() ?: null;
    };
    $hasIndex = static function (string $table, string $name, array $expectedColumns) use ($pdo): bool {
        $query = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? ORDER BY SEQ_IN_INDEX');
        $query->execute([$table, $name]);
        return $query->fetchAll(PDO::FETCH_COLUMN) === $expectedColumns;
    };

    echo "Target database: {$database}\n";
    echo "This focused additive upgrade adds payment retry metadata and due-history source values. Historical payments receive non-replayable legacy keys; financial records and balances are not changed.\n";
    echo "Back up and verify the database before continuing.\n";
    echo "Type UPGRADE-FEE {$database} to continue: ";
    if (trim(fgets(STDIN) ?: '') !== "UPGRADE-FEE {$database}") {
        echo "Cancelled; no changes made.\n";
        exit(0);
    }

    foreach ([
        'idempotency_key' => 'VARCHAR(100) NULL',
        'request_fingerprint' => 'CHAR(64) NULL',
        'posting_balance' => 'DECIMAL(12,2) NULL',
    ] as $name => $definition) {
        if ($column('fee_payments', $name) === null) {
            $pdo->exec("ALTER TABLE fee_payments ADD COLUMN {$name} {$definition}");
        }
    }
    $pdo->exec("UPDATE fee_payments SET idempotency_key=CONCAT('legacy-', id) WHERE idempotency_key IS NULL OR idempotency_key=''");
    $idempotencyColumn = $column('fee_payments', 'idempotency_key');
    if ($idempotencyColumn['IS_NULLABLE'] === 'YES') {
        $pdo->exec('ALTER TABLE fee_payments MODIFY idempotency_key VARCHAR(100) NOT NULL');
    }
    if (!$hasIndex('fee_payments', 'uq_payment_idempotency', ['institute_id', 'idempotency_key'])) {
        $pdo->exec('ALTER TABLE fee_payments ADD UNIQUE KEY uq_payment_idempotency (institute_id, idempotency_key)');
    }

    $dueSource = $column('fee_due_updates', 'change_source');
    if ($dueSource === null) throw new RuntimeException('fee_due_updates.change_source is missing; refusing to guess its existing schema.');
    $allowed = ['PAYMENT', 'MANUAL', 'POLICY', 'SETTLEMENT', 'REVERSAL', 'WAIVER', 'ADJUSTMENT'];
    preg_match_all("/'([^']+)'/", (string) $dueSource['COLUMN_TYPE'], $matches);
    $existingValues = $matches[1] ?? [];
    if (array_diff($existingValues, $allowed)) {
        throw new RuntimeException('fee_due_updates.change_source contains unrecognized enum values; inspect it before upgrading.');
    }
    if (array_diff($allowed, $existingValues)) {
        $values = implode(',', array_map(static fn(string $value): string => "'{$value}'", $allowed));
        $pdo->exec("ALTER TABLE fee_due_updates MODIFY change_source ENUM({$values}) NOT NULL");
    }

    echo "Focused fee schema upgrade completed for {$database}. Run schema-upgrade-check.php next.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Fee schema upgrade failed: ' . $error->getMessage() . PHP_EOL);
    fwrite(STDERR, "MySQL DDL may already have committed; inspect the targeted columns and index before retrying.\n");
    exit(1);
}
