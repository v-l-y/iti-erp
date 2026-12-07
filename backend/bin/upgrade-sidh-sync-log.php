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

    // Check if table already exists
    $exists = $pdo->prepare(
        "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'sidh_sync_log'"
    );
    $exists->execute([$database]);
    if ($exists->fetchColumn()) {
        fwrite(STDOUT, "Table sidh_sync_log already exists. No changes made.\n");
        exit(0);
    }

    if (!$nonInteractive) {
        echo "This will create the sidh_sync_log table in {$database}.\n";
        echo "Type APPLY {$database} to continue: ";
        $confirmation = trim(fgets(STDIN) ?: '');
        if ($confirmation !== "APPLY {$database}") {
            echo "Cancelled; no schema changes made.\n";
            exit(0);
        }
    } else {
        echo "Non-interactive mode: creating sidh_sync_log table in {$database}...\n";
    }

    $sql = "
CREATE TABLE sidh_sync_log (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    sync_type ENUM('FULL', 'SINGLE_SRN', 'TEST') NOT NULL,
    status ENUM('STARTED', 'COMPLETED', 'FAILED') NOT NULL DEFAULT 'STARTED',
    records_fetched INT UNSIGNED DEFAULT 0,
    records_updated INT UNSIGNED DEFAULT 0,
    records_skipped INT UNSIGNED DEFAULT 0,
    records_failed INT UNSIGNED DEFAULT 0,
    error_message TEXT NULL,
    started_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    completed_at DATETIME(6) NULL,
    CONSTRAINT fk_sidh_sync_log_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
    INDEX idx_sidh_sync_log_institute_time (institute_id, started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
";

    $pdo->exec($sql);
    echo "Table sidh_sync_log created successfully.\n";

} catch (Throwable $error) {
    fwrite(STDERR, 'Schema application failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}