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

    // Check if STUDENT role already exists
    $roleCheck = $pdo->prepare("SELECT id FROM roles WHERE code = 'STUDENT'");
    $roleCheck->execute();
    if (!$roleCheck->fetchColumn()) {
        if (!$nonInteractive) {
            echo "This will add the STUDENT role and link students to users in {$database}.\n";
            echo "Type APPLY {$database} to continue: ";
            $confirmation = trim(fgets(STDIN) ?: '');
            if ($confirmation !== "APPLY {$database}") {
                echo "Cancelled; no schema changes made.\n";
                exit(0);
            }
        } else {
            echo "Non-interactive mode: adding STUDENT role and student-user link in {$database}...\n";
        }

        // Add STUDENT role
        $pdo->exec("
            INSERT INTO roles (code, name, status) VALUES ('STUDENT', 'Student', 'ACTIVE')
            ON DUPLICATE KEY UPDATE code = VALUES(code)
        ");
        echo "STUDENT role added.\n";

        // Add user_id column to students table
        $pdo->exec("
            ALTER TABLE students
            ADD COLUMN user_id BIGINT UNSIGNED NULL,
            ADD CONSTRAINT fk_student_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
            ADD UNIQUE KEY uq_student_user (user_id)
        ");
        echo "Added user_id column to students table.\n";

        // Add student-specific permissions to PermissionPolicy (handled in PHP code)
        echo "Database schema updated for student users.\n";
    } else {
        echo "STUDENT role already exists. Checking user_id column...\n";
        
        // Check if user_id column exists
        $colCheck = $pdo->prepare("
            SELECT 1 FROM information_schema.COLUMNS 
            WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'students' AND COLUMN_NAME = 'user_id'
        ");
        $colCheck->execute([$database]);
        if (!$colCheck->fetchColumn()) {
            $pdo->exec("
                ALTER TABLE students
                ADD COLUMN user_id BIGINT UNSIGNED NULL,
                ADD CONSTRAINT fk_student_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
                ADD UNIQUE KEY uq_student_user (user_id)
            ");
            echo "Added user_id column to students table.\n";
        } else {
            echo "user_id column already exists.\n";
        }
    }

    // Create student_portal_audit_logs table for tracking student access
    $exists = $pdo->prepare(
        "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'student_portal_audit_logs'"
    );
    $exists->execute([$database]);
    if (!$exists->fetchColumn()) {
        if (!$nonInteractive) {
            echo "This will create the student_portal_audit_logs table in {$database}.\n";
            echo "Type APPLY {$database} to continue: ";
            $confirmation = trim(fgets(STDIN) ?: '');
            if ($confirmation !== "APPLY {$database}") {
                echo "Cancelled; no schema changes made.\n";
                exit(0);
            }
        } else {
            echo "Non-interactive mode: creating student_portal_audit_logs table in {$database}...\n";
        }

        $sql = "
CREATE TABLE student_portal_audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    event_code VARCHAR(60) NOT NULL,
    outcome ENUM('SUCCESS','DENIED','FAILURE') NOT NULL,
    occurred_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    ip_address VARBINARY(16) NULL,
    user_agent_summary VARCHAR(255) NULL,
    CONSTRAINT fk_student_portal_audit_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_student_portal_audit_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE RESTRICT,
    CONSTRAINT fk_student_portal_audit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    INDEX idx_student_portal_audit_student_time (student_id, occurred_at),
    INDEX idx_student_portal_audit_institute_time (institute_id, occurred_at),
    INDEX idx_student_portal_audit_event_time (event_code, occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
";
        $pdo->exec($sql);
        echo "Table student_portal_audit_logs created successfully.\n";
    } else {
        echo "Table student_portal_audit_logs already exists.\n";
    }

} catch (Throwable $error) {
    fwrite(STDERR, 'Schema application failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}