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
        "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'admission_quota_config'"
    );
    $exists->execute([$database]);
    if ($exists->fetchColumn()) {
        fwrite(STDOUT, "Table admission_quota_config already exists. No changes made.\n");
        exit(0);
    }

    if (!$nonInteractive) {
        echo "This will create the admission_quota_config table in {$database}.\n";
        echo "Type APPLY {$database} to continue: ";
        $confirmation = trim(fgets(STDIN) ?: '');
        if ($confirmation !== "APPLY {$database}") {
            echo "Cancelled; no schema changes made.\n";
            exit(0);
        }
    } else {
        echo "Non-interactive mode: creating admission_quota_config table in {$database}...\n";
    }

    $sql = "
CREATE TABLE admission_quota_config (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    quota_type ENUM('UR','MANAGEMENT','DISTRICT','STATE') NOT NULL,
    percentage TINYINT UNSIGNED NOT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    description VARCHAR(500) NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_quota_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_quota_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    UNIQUE KEY uq_quota_institute_type (institute_id, quota_type),
    CHECK (percentage BETWEEN 0 AND 100),
    INDEX idx_quota_institute_active (institute_id, is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
";

    $pdo->exec($sql);
    echo "Table admission_quota_config created successfully.\n";

    // Add non_domicile_quota_flag to admissions table
    $alterSql = "
ALTER TABLE admissions
ADD COLUMN non_domicile_quota_flag BOOLEAN NOT NULL DEFAULT FALSE,
ADD COLUMN quota_type_applied ENUM('UR','MANAGEMENT','DISTRICT','STATE') NULL;
";
    $pdo->exec($alterSql);
    echo "Admissions table updated with quota fields.\n";

    // Insert default quota config for existing institutes (UR 100% by default)
    $institutes = $pdo->query("SELECT id FROM institutes WHERE status = 'ACTIVE'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($institutes as $instId) {
        $stmt = $pdo->prepare(
            "INSERT INTO admission_quota_config (institute_id, quota_type, percentage, is_active, description, created_by)
             VALUES (?, 'UR', 100, TRUE, 'Default UR quota for private direct admissions', NULL)
             ON DUPLICATE KEY UPDATE quota_type = VALUES(quota_type)"
        );
        $stmt->execute([$instId]);
    }
    echo "Default UR quota (100%) inserted for " . count($institutes) . " institutes.\n";

} catch (Throwable $error) {
    fwrite(STDERR, 'Schema application failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}