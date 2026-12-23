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
$nonInteractive = false;

$args = $argv;
array_shift($args);
foreach ($args as $arg) {
    if (str_starts_with($arg, '--database=')) {
        $database = substr($arg, 11);
    } elseif ($arg === '--yes' || $arg === '-y') {
        $nonInteractive = true;
    }
}

if ($database === '' || preg_match('/\A[A-Za-z0-9_]+\z/', $database) !== 1) {
    fwrite(STDERR, "Set a valid DB_NAME in backend/.env or use --database=<name> (letters, numbers, and underscores only).\n");
    exit(2);
}

try {
    $pdo = new PDO(
        "mysql:host={$host};port={$port};charset=utf8mb4",
        $user,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
        ]
    );

    $pdo->exec('USE `' . $database . '`');

    // Create bulk_operations table
    $exists = $pdo->prepare(
        "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'bulk_operations'"
    );
    $exists->execute([$database]);
    if (!$exists->fetchColumn()) {
        if (!$nonInteractive) {
            echo "This will create the bulk_operations table in {$database}.\n";
            echo "Type APPLY {$database} to continue: ";
            $confirmation = trim(fgets(STDIN) ?: '');
            if ($confirmation !== "APPLY {$database}") {
                echo "Cancelled; no schema changes made.\n";
                exit(0);
            }
        } else {
            echo "Non-interactive mode: creating bulk_operations table in {$database}...\n";
        }

        $sql = "
CREATE TABLE bulk_operations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    operation_type ENUM('ADMISSION_IMPORT','PAYMENT_POSTING','WAIVER_REQUEST','REFUND_REQUEST') NOT NULL,
    status ENUM('PENDING','PROCESSING','COMPLETED','FAILED','PARTIAL') NOT NULL DEFAULT 'PENDING',
    source_filename VARCHAR(255) NULL,
    total_records INT UNSIGNED NOT NULL DEFAULT 0,
    processed_records INT UNSIGNED NOT NULL DEFAULT 0,
    successful_records INT UNSIGNED NOT NULL DEFAULT 0,
    failed_records INT UNSIGNED NOT NULL DEFAULT 0,
    error_summary TEXT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    started_at DATETIME NULL,
    completed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_bulk_op_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_bulk_op_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT,
    INDEX idx_bulk_op_institute_status (institute_id, status),
    INDEX idx_bulk_op_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
";
        $pdo->exec($sql);
        echo "Table bulk_operations created successfully.\n";
    } else {
        echo "Table bulk_operations already exists.\n";
    }

    // Create bulk_operation_items table
    $exists2 = $pdo->prepare(
        "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'bulk_operation_items'"
    );
    $exists2->execute([$database]);
    if (!$exists2->fetchColumn()) {
        $sql = "
CREATE TABLE bulk_operation_items (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    bulk_operation_id BIGINT UNSIGNED NOT NULL,
    `row_number` INT UNSIGNED NOT NULL,
    input_data JSON NOT NULL,
    status ENUM('PENDING','PROCESSING','SUCCESS','FAILED','SKIPPED') NOT NULL DEFAULT 'PENDING',
    result_data JSON NULL,
    error_message TEXT NULL,
    created_record_id BIGINT UNSIGNED NULL,
    created_record_type VARCHAR(50) NULL,
    processed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_bulk_item_operation FOREIGN KEY (bulk_operation_id) REFERENCES bulk_operations(id) ON DELETE CASCADE,
    INDEX idx_bulk_item_operation (bulk_operation_id),
    INDEX idx_bulk_item_status (bulk_operation_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
";
        $pdo->exec($sql);
        echo "Table bulk_operation_items created successfully.\n";
    } else {
        echo "Table bulk_operation_items already exists.\n";
    }

} catch (Throwable $error) {
    fwrite(STDERR, 'Schema application failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}