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

    // Add consent form columns to students table
    $alterSql = "
ALTER TABLE students
ADD COLUMN apaar_consent_form_attached BOOLEAN NOT NULL DEFAULT FALSE,
ADD COLUMN apaar_consent_form_reference VARCHAR(200) NULL,
ADD COLUMN apaar_consent_signed_at DATETIME NULL,
ADD COLUMN apaar_consent_signed_by VARCHAR(100) NULL;  -- 'PARENT', 'GUARDIAN', 'SELF'
";
    $pdo->exec($alterSql);
    echo "Students table updated with APAAR consent form fields.\n";

    // Add consent form columns to admissions table (for audit trail)
    $alterSql2 = "
ALTER TABLE admissions
ADD COLUMN apaar_consent_form_verified BOOLEAN NOT NULL DEFAULT FALSE,
ADD COLUMN apaar_consent_form_verified_by BIGINT UNSIGNED NULL,
ADD COLUMN apaar_consent_form_verified_at DATETIME NULL,
ADD CONSTRAINT fk_admission_apaar_consent_verifier FOREIGN KEY (apaar_consent_form_verified_by) REFERENCES users(id) ON DELETE SET NULL;
";
    $pdo->exec($alterSql2);
    echo "Admissions table updated with APAAR consent verification fields.\n";

    // Create consent form attachments tracking table
    $exists = $pdo->prepare(
        "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'apaar_consent_forms'"
    );
    $exists->execute([$database]);
    if (!$exists->fetchColumn()) {
        if (!$nonInteractive) {
            echo "This will create the apaar_consent_forms table in {$database}.\n";
            echo "Type APPLY {$database} to continue: ";
            $confirmation = trim(fgets(STDIN) ?: '');
            if ($confirmation !== "APPLY {$database}") {
                echo "Cancelled; no schema changes made.\n";
                exit(0);
            }
        } else {
            echo "Non-interactive mode: creating apaar_consent_forms table in {$database}...\n";
        }

        $sql = "
CREATE TABLE apaar_consent_forms (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    admission_id BIGINT UNSIGNED NULL,
    form_type ENUM('PARENT_CONSENT','GUARDIAN_CONSENT','SELF_CONSENT') NOT NULL,
    reference_number VARCHAR(200) NOT NULL,  -- Document reference/ID
    file_path VARCHAR(500) NULL,  -- Optional: path to stored document
    signed_by_name VARCHAR(100) NOT NULL,
    signed_by_relation ENUM('FATHER','MOTHER','GUARDIAN','SELF') NOT NULL,
    signed_at DATETIME NOT NULL,
    verified BOOLEAN NOT NULL DEFAULT FALSE,
    verified_by BIGINT UNSIGNED NULL,
    verified_at DATETIME NULL,
    notes TEXT NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_apaar_consent_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_apaar_consent_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE RESTRICT,
    CONSTRAINT fk_apaar_consent_admission FOREIGN KEY (admission_id) REFERENCES admissions(id) ON DELETE SET NULL,
    CONSTRAINT fk_apaar_consent_verifier FOREIGN KEY (verified_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_apaar_consent_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    UNIQUE KEY uq_apaar_consent_student_admission (student_id, admission_id, form_type),
    INDEX idx_apaar_consent_institute (institute_id, verified),
    INDEX idx_apaar_consent_student (student_id),
    INDEX idx_apaar_consent_admission (admission_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
";
        $pdo->exec($sql);
        echo "Table apaar_consent_forms created successfully.\n";
    } else {
        echo "Table apaar_consent_forms already exists.\n";
    }

} catch (Throwable $error) {
    fwrite(STDERR, 'Schema application failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}