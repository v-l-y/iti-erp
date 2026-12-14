<?php
declare(strict_types=1);

// Certificate issuing authorities (institute) and their admissions references.
// Idempotent and resumable: the table, each admissions column and the foreign key are checked
// independently, so a partial earlier run is repaired by re-running the same command.
//   php backend/bin/upgrade-certificate-authority.php --database=<name>            preview
//   php backend/bin/upgrade-certificate-authority.php --database=<name> --apply    apply (asks for confirmation)
//   php backend/bin/upgrade-certificate-authority.php --database=<name> --yes      apply without a prompt
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/../src/Core/ApiConfig.php';

$host = ApiConfig::get('DB_HOST', '127.0.0.1');
$port = ApiConfig::get('DB_PORT', '3306');
$database = ApiConfig::get('DB_NAME', '');
$user = ApiConfig::get('DB_USER', 'root');
$password = ApiConfig::get('DB_PASSWORD', '');
$apply = false;
$assumeYes = false;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--apply') {
        $apply = true;
    } elseif ($arg === '--yes' || $arg === '-y') {
        $apply = true;
        $assumeYes = true;
    } elseif (preg_match('/^--database=([A-Za-z0-9_]+)$/D', $arg, $match)) {
        $database = $match[1];
    } else {
        fwrite(STDERR, "Use --database=<name> [--apply] [--yes].\n");
        exit(2);
    }
}

if ($database === '' || preg_match('/\A[A-Za-z0-9_]+\z/', $database) !== 1) {
    fwrite(STDERR, "Set a valid DB_NAME in backend/.env or use --database=<name> (letters, numbers, and underscores only).\n");
    exit(2);
}
if (!in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
    fwrite(STDERR, "This upgrade supports local databases only.\n");
    exit(2);
}

try {
    $pdo = new PDO(
        "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4",
        $user,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );

    $tableExists = static function (string $table) use ($pdo): bool {
        $query = $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $query->execute([$table]);
        return $query->fetchColumn() !== false;
    };
    $columnExists = static function (string $table, string $column) use ($pdo): bool {
        $query = $pdo->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $query->execute([$table, $column]);
        return $query->fetchColumn() !== false;
    };

    if (!$tableExists('admissions') || !$tableExists('institutes') || !$tableExists('users')) {
        throw new RuntimeException('Required tables (admissions, institutes, users) are missing; run the earlier schema upgrades first.');
    }

    echo "Target database: {$database}\n";
    echo 'Mode: ', $apply ? 'APPLY' : 'PREVIEW', "\n";

    $statements = [];
    if (!$tableExists('certificate_issuing_authorities')) {
        $statements[] = "CREATE TABLE certificate_issuing_authorities (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    }
    foreach ([
        'bc_ebc_certificate_authority_id' => 'BIGINT UNSIGNED NULL AFTER decision_note',
        'bc_ebc_certificate_number' => 'VARCHAR(100) NULL AFTER bc_ebc_certificate_authority_id',
        'bc_ebc_certificate_issue_date' => 'DATE NULL AFTER bc_ebc_certificate_number',
    ] as $column => $definition) {
        if (!$columnExists('admissions', $column)) {
            $statements[] = "ALTER TABLE admissions ADD COLUMN {$column} {$definition}";
        }
    }

    $foreignKey = $pdo->prepare(
        "SELECT 1 FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admissions'
           AND COLUMN_NAME = 'bc_ebc_certificate_authority_id'
           AND REFERENCED_TABLE_NAME = 'certificate_issuing_authorities' LIMIT 1"
    );
    $foreignKey->execute();
    if ($foreignKey->fetchColumn() === false) {
        $statements[] = 'ALTER TABLE admissions ADD CONSTRAINT fk_admission_cert_auth FOREIGN KEY (bc_ebc_certificate_authority_id) REFERENCES certificate_issuing_authorities(id) ON DELETE SET NULL';
    }

    if ($statements === []) {
        echo "Nothing to do: certificate issuing authorities table, admissions columns and foreign key are present.\n";
        exit(0);
    }
    foreach ($statements as $sql) {
        echo $sql, ";\n";
    }
    if (!$apply) {
        echo "Preview only. Back up the database, then re-run with --apply --database={$database}.\n";
        exit(0);
    }
    if (!$assumeYes) {
        echo "Type APPLY {$database} to continue: ";
        if (trim(fgets(STDIN) ?: '') !== "APPLY {$database}") {
            echo "Cancelled; no changes made.\n";
            exit(0);
        }
    }
    foreach ($statements as $sql) {
        $pdo->exec($sql);
    }
    echo "Certificate authority upgrade complete.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Certificate authority upgrade failed: ' . $error->getMessage() . PHP_EOL);
    fwrite(STDERR, "DDL may partially apply; run schema-upgrade-check.php and re-run this script to finish.\n");
    exit(1);
}
