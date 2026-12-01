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
    $pdo = new PDO(
        "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4",
        $user,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $tables = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()")
        ->fetchAll(PDO::FETCH_COLUMN);
    if (array_diff(['students', 'admissions', 'batches'], $tables)) {
        throw new RuntimeException('A required students, admissions or batches table is missing.');
    }

    $duplicateMobile = (int) $pdo->query(
        'SELECT COUNT(*) FROM (SELECT mobile_number FROM students GROUP BY mobile_number HAVING COUNT(*) > 1) d'
    )->fetchColumn();
    $duplicateEmail = (int) $pdo->query(
        'SELECT COUNT(*) FROM (SELECT email FROM students GROUP BY email HAVING COUNT(*) > 1) d'
    )->fetchColumn();
    if ($duplicateMobile || $duplicateEmail) {
        throw new RuntimeException("Cannot enforce DGT trainee contact uniqueness: {$duplicateMobile} duplicate mobile group(s), {$duplicateEmail} duplicate email group(s). Resolve duplicates before retrying.");
    }

    echo "Target database: {$database}\n";
    echo "This upgrade adds admission evidence, preserves portal history, and enforces the trainee contact and undertaking rules.\n";
    echo "Existing data is retained. A verified backup is recommended before applying DDL.\n";
    echo "Type UPGRADE-ADMISSION {$database} to continue: ";
    if (trim(fgets(STDIN) ?: '') !== "UPGRADE-ADMISSION {$database}") {
        echo "Cancelled; no changes made.\n";
        exit(0);
    }

    $indexes = [];
    foreach ($pdo->query('SHOW INDEX FROM students')->fetchAll() as $index) {
        $indexes[$index['Key_name']] = true;
    }
    if (isset($indexes['idx_student_mobile'])) $pdo->exec('ALTER TABLE students DROP INDEX idx_student_mobile');
    if (isset($indexes['idx_student_email'])) $pdo->exec('ALTER TABLE students DROP INDEX idx_student_email');
    if (!isset($indexes['uq_student_mobile'])) $pdo->exec('ALTER TABLE students ADD UNIQUE KEY uq_student_mobile (mobile_number)');
    if (!isset($indexes['uq_student_email'])) $pdo->exec('ALTER TABLE students ADD UNIQUE KEY uq_student_email (email)');

    $definitions = [
        'active_admission_undertaking_received' => 'BOOLEAN NOT NULL DEFAULT FALSE AFTER is_dual_mode',
        'recorded_admission_reference' => 'VARCHAR(191) NULL',
        'portal_status' => "ENUM('NOT_TRACKED','SENT_BACK','MIGRATED','SIDH_VERIFIED') NOT NULL DEFAULT 'NOT_TRACKED'",
        'portal_reference' => 'VARCHAR(191) NULL',
        'portal_updated_at' => 'DATETIME NULL',
        'portal_updated_by' => 'BIGINT UNSIGNED NULL',
    ];
    $existing = array_column($pdo->query('SHOW COLUMNS FROM admissions')->fetchAll(), 'Field');
    $changes = [];
    foreach (array_diff_key($definitions, array_flip($existing)) as $name => $definition) {
        $changes[] = "ADD COLUMN {$name} {$definition}";
    }
    if ($changes) {
        $pdo->exec('ALTER TABLE admissions ' . implode(', ', $changes));
    }
    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS admission_portal_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    admission_id BIGINT UNSIGNED NOT NULL,
    event_type ENUM('OBSERVED','RESET_FOR_RESUBMISSION') NOT NULL,
    portal_status ENUM('NOT_TRACKED','SENT_BACK','MIGRATED','SIDH_VERIFIED') NOT NULL,
    portal_reference VARCHAR(191) NULL,
    prn VARCHAR(30) NULL,
    recorded_by BIGINT UNSIGNED NOT NULL,
    recorded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    KEY idx_admission_portal_history_time (institute_id, admission_id, recorded_at, id),
    CONSTRAINT fk_admission_portal_history_admission FOREIGN KEY (institute_id, admission_id)
        REFERENCES admissions(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_admission_portal_history_actor FOREIGN KEY (recorded_by)
        REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    $pdo->exec(
        "INSERT INTO admission_portal_history
         (institute_id, admission_id, event_type, portal_status, portal_reference, prn, recorded_by)
         SELECT a.institute_id, a.id, 'OBSERVED', a.portal_status, a.portal_reference, a.prn,
                COALESCE(a.portal_updated_by, a.created_by)
         FROM admissions a
         WHERE a.portal_status <> 'NOT_TRACKED'
           AND NOT EXISTS (
               SELECT 1 FROM admission_portal_history h
               WHERE h.institute_id = a.institute_id AND h.admission_id = a.id
           )"
    );
    echo "Admission schema upgrade completed for {$database}.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Admission schema upgrade failed: ' . $error->getMessage() . PHP_EOL);
    fwrite(STDERR, "DDL may partially apply; run the schema preflight before retrying.\n");
    exit(1);
}
