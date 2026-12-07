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
        "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'certificate_issuing_authorities'"
    );
    $exists->execute([$database]);
    if ($exists->fetchColumn()) {
        fwrite(STDOUT, "Table certificate_issuing_authorities already exists. No changes made.\n");
        exit(0);
    }

    if (!$nonInteractive) {
        echo "This will create the certificate_issuing_authorities table in {$database}.\n";
        echo "Type APPLY {$database} to continue: ";
        $confirmation = trim(fgets(STDIN) ?: '');
        if ($confirmation !== "APPLY {$database}") {
            echo "Cancelled; no schema changes made.\n";
            exit(0);
        }
    } else {
        echo "Non-interactive mode: creating certificate_issuing_authorities table in {$database}...\n";
    }

    $sql = "
CREATE TABLE certificate_issuing_authorities (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    category ENUM('BC','EBC','SC','ST','EWS') NOT NULL,
    authority_name VARCHAR(200) NOT NULL,
    authority_code VARCHAR(50) NULL,
    designation VARCHAR(100) NULL,
    district VARCHAR(100) NULL,
    state VARCHAR(100) NOT NULL DEFAULT 'Bihar',
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    valid_from DATE NOT NULL,
    valid_to DATE NULL,
    notes TEXT NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_cert_auth_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_cert_auth_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    UNIQUE KEY uq_cert_auth_institute_category_name (institute_id, category, authority_name),
    INDEX idx_cert_auth_institute_category (institute_id, category, is_active),
    INDEX idx_cert_auth_validity (valid_from, valid_to)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
";

    $pdo->exec($sql);
    echo "Table certificate_issuing_authorities created successfully.\n";

    // Also add columns to admissions table for certificate authority tracking
    $alterSql = "
ALTER TABLE admissions
ADD COLUMN bc_ebc_certificate_authority_id BIGINT UNSIGNED NULL,
ADD COLUMN bc_ebc_certificate_number VARCHAR(100) NULL,
ADD COLUMN bc_ebc_certificate_issue_date DATE NULL,
ADD CONSTRAINT fk_admission_cert_auth FOREIGN KEY (bc_ebc_certificate_authority_id) REFERENCES certificate_issuing_authorities(id) ON DELETE SET NULL;
";
    $pdo->exec($alterSql);
    echo "Admissions table updated with certificate authority fields.\n";

} catch (Throwable $error) {
    fwrite(STDERR, 'Schema application failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}