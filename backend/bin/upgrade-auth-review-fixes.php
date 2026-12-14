<?php
declare(strict_types=1);

// Authentication review fixes (additive, idempotent, local databases only):
//   - auth_login_attempts.institute_id + index/FK, with an opportunistic backfill for users
//     who currently have exactly one active institute membership;
//   - email_outbox for worker-delivered password-reset mail;
//   - auth_password_reset_attempts for forgot-password throttling.
//   php backend/bin/upgrade-auth-review-fixes.php --database=<name> [--apply]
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
    $tableExists = static fn(string $table): bool => $scalar(
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
        [$table]
    );
    $columnExists = static fn(string $table, string $column): bool => $scalar(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$table, $column]
    );
    $indexExists = static fn(string $table, string $index): bool => $scalar(
        'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
        [$table, $index]
    );
    $constraintExists = static fn(string $table, string $constraint): bool => $scalar(
        "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
         WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = 'FOREIGN KEY'",
        [$table, $constraint]
    );

    $steps = [];

    if (!$tableExists('email_outbox')) {
        $steps[] = "CREATE TABLE email_outbox (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    kind VARCHAR(32) NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    recipient_email VARCHAR(191) NOT NULL,
    recipient_name VARCHAR(150) NULL,
    institute_name VARCHAR(200) NULL,
    token VARCHAR(128) NULL,
    status ENUM('PENDING','SENT','FAILED','CANCELLED') NOT NULL DEFAULT 'PENDING',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    available_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    last_error VARCHAR(500) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    sent_at DATETIME(6) NULL,
    KEY idx_email_outbox_status (status, available_at, id),
    KEY idx_email_outbox_user_kind (user_id, kind, status),
    CONSTRAINT fk_email_outbox_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    }
    if (!$tableExists('auth_password_reset_attempts')) {
        $steps[] = "CREATE TABLE auth_password_reset_attempts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    normalized_identifier_hash BINARY(32) NOT NULL,
    ip_address VARBINARY(16) NULL,
    attempted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    KEY idx_auth_pwreset_hash_time (normalized_identifier_hash, attempted_at),
    KEY idx_auth_pwreset_ip_time (ip_address, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    }
    if (!$columnExists('auth_login_attempts', 'institute_id')) {
        $steps[] = 'ALTER TABLE auth_login_attempts ADD COLUMN institute_id BIGINT UNSIGNED NULL AFTER user_id';
    }
    if (!$indexExists('auth_login_attempts', 'idx_auth_login_institute_time')) {
        $steps[] = 'ALTER TABLE auth_login_attempts ADD KEY idx_auth_login_institute_time (institute_id, attempted_at)';
    }
    if (!$indexExists('auth_login_attempts', 'idx_auth_login_user_time')) {
        $steps[] = 'ALTER TABLE auth_login_attempts ADD KEY idx_auth_login_user_time (user_id, attempted_at)';
    }
    if (!$constraintExists('auth_login_attempts', 'fk_auth_login_institute')) {
        $steps[] = 'ALTER TABLE auth_login_attempts ADD CONSTRAINT fk_auth_login_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT';
    }

    // Opportunistic attribution of historical attempts: only users with exactly one active
    // institute membership are unambiguous. Rows for multi-institute users stay NULL.
    $backfill = "UPDATE auth_login_attempts la
JOIN (
    SELECT m.user_id, MIN(m.institute_id) AS institute_id
    FROM user_institute_roles m
    WHERE m.status = 'ACTIVE'
    GROUP BY m.user_id
    HAVING COUNT(DISTINCT m.institute_id) = 1
) single_membership ON single_membership.user_id = la.user_id
SET la.institute_id = single_membership.institute_id
WHERE la.institute_id IS NULL AND la.user_id IS NOT NULL";

    foreach ($steps as $sql) {
        echo $sql, ";\n";
        if ($apply) $db->exec($sql);
    }
    echo $backfill, ";\n";
    if ($apply) {
        $updated = $db->exec($backfill);
        echo "Backfilled {$updated} login-attempt institute value(s).\n";
    }
    echo ($steps === [] && !$apply) ? "Nothing to do in preview.\n" : ($apply ? "Auth review upgrade complete.\n" : "Preview only; no changes made.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Auth review upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
