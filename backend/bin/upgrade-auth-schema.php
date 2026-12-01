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

    $tableExists = static function (string $table) use ($pdo): bool {
        $query = $pdo->prepare(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $query->execute([$table]);
        return $query->fetchColumn() !== false;
    };
    $columnExists = static function (string $table, string $column) use ($pdo): bool {
        $query = $pdo->prepare(
            'SELECT 1 FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $query->execute([$table, $column]);
        return $query->fetchColumn() !== false;
    };

    foreach (['users', 'roles', 'institutes', 'user_institute_roles', 'password_reset_tokens'] as $requiredTable) {
        if (!$tableExists($requiredTable)) {
            throw new RuntimeException("Required table '{$requiredTable}' is missing. This is not a supported authentication upgrade target.");
        }
    }

    echo "Target database: {$database}\n";
    echo "This additive upgrade will add the current authentication columns/tables, preserve existing memberships, "
        . "and copy legacy role permission grants into active institute memberships.\n";
    echo "It will not drop tables, users, memberships, sessions, or tokens. Take and verify a backup first.\n";
    echo "Type UPGRADE-AUTH {$database} to continue: ";
    if (trim(fgets(STDIN) ?: '') !== "UPGRADE-AUTH {$database}") {
        echo "Cancelled; no changes made.\n";
        exit(0);
    }

    if (!$columnExists('users', 'username')) {
        $pdo->exec('ALTER TABLE users ADD COLUMN username VARCHAR(50) NULL AFTER id');
        $users = $pdo->query('SELECT id, email FROM users ORDER BY id')->fetchAll();
        $exists = $pdo->prepare('SELECT 1 FROM users WHERE username = ? LIMIT 1');
        $update = $pdo->prepare('UPDATE users SET username = ? WHERE id = ?');
        foreach ($users as $row) {
            $localPart = strtolower((string) strtok((string) $row['email'], '@'));
            $base = trim((string) preg_replace('/[^a-z0-9_]+/', '_', $localPart), '_');
            if ($base === '' || !preg_match('/\A[a-z0-9]/', $base)) $base = 'user_' . (int) $row['id'];
            if (strlen($base) < 3) $base = 'user_' . $base;
            $base = substr($base, 0, 50);
            $candidate = $base;
            $suffix = '_' . (int) $row['id'];
            $exists->execute([$candidate]);
            if ($exists->fetchColumn()) {
                $candidate = substr($base, 0, 50 - strlen($suffix)) . $suffix;
                $counter = 1;
                while (true) {
                    $exists->execute([$candidate]);
                    if (!$exists->fetchColumn()) break;
                    $extra = '_' . $counter++;
                    $candidate = substr($base, 0, 50 - strlen($suffix) - strlen($extra)) . $suffix . $extra;
                }
            }
            $update->execute([$candidate, $row['id']]);
        }
        $pdo->exec('ALTER TABLE users MODIFY username VARCHAR(50) NOT NULL');
        echo "[OK] Added and backfilled users.username.\n";
    }

    $usernameUnique = $pdo->prepare(
        "SELECT 1 FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'username'
           AND NON_UNIQUE = 0 LIMIT 1"
    );
    if (!$usernameUnique->execute() || $usernameUnique->fetchColumn() === false) {
        $pdo->exec('CREATE UNIQUE INDEX uq_auth_user_username ON users (username)');
    }

    if ($columnExists('users', 'display_name')) {
        $pdo->exec('ALTER TABLE users MODIFY display_name VARCHAR(191) NULL');
        echo "[OK] Made legacy users.display_name optional while preserving its values.\n";
    }
    if (!$columnExists('users', 'must_change_password')) {
        $pdo->exec('ALTER TABLE users ADD COLUMN must_change_password BOOLEAN NOT NULL DEFAULT FALSE AFTER status');
        echo "[OK] Added users.must_change_password.\n";
    }

    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS user_institute_permissions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    membership_id BIGINT UNSIGNED NOT NULL,
    permission_code VARCHAR(100) NOT NULL,
    granted_by BIGINT UNSIGNED NULL,
    granted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    revoked_by BIGINT UNSIGNED NULL,
    revoked_at DATETIME(6) NULL,
    active_permission_code VARCHAR(100) GENERATED ALWAYS AS
        (CASE WHEN revoked_at IS NULL THEN permission_code ELSE NULL END) STORED,
    UNIQUE KEY uq_membership_active_permission (membership_id, active_permission_code),
    KEY idx_membership_permission_active (membership_id, revoked_at, permission_code),
    CONSTRAINT fk_membership_permission_membership FOREIGN KEY (membership_id)
        REFERENCES user_institute_roles(id) ON DELETE RESTRICT,
    CONSTRAINT fk_membership_permission_granter FOREIGN KEY (granted_by)
        REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_membership_permission_revoker FOREIGN KEY (revoked_by)
        REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_membership_permission_revoke CHECK (
        (revoked_at IS NULL AND revoked_by IS NULL) OR revoked_at IS NOT NULL
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS pending_principal_changes (
    token_id BIGINT UNSIGNED PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    current_membership_id BIGINT UNSIGNED NULL,
    new_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT fk_pending_principal_token FOREIGN KEY (token_id)
        REFERENCES password_reset_tokens(id) ON DELETE RESTRICT,
    CONSTRAINT fk_pending_principal_institute FOREIGN KEY (institute_id)
        REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_pending_principal_membership FOREIGN KEY (current_membership_id)
        REFERENCES user_institute_roles(id) ON DELETE RESTRICT,
    CONSTRAINT fk_pending_principal_user FOREIGN KEY (new_user_id)
        REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS pending_principal_permissions (
    token_id BIGINT UNSIGNED NOT NULL,
    permission_code VARCHAR(100) NOT NULL,
    granted_by BIGINT UNSIGNED NULL,
    PRIMARY KEY (token_id, permission_code),
    CONSTRAINT fk_pending_principal_permission_change FOREIGN KEY (token_id)
        REFERENCES pending_principal_changes(token_id) ON DELETE RESTRICT,
    CONSTRAINT fk_pending_principal_permission_granter FOREIGN KEY (granted_by)
        REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

    $legacyGrantsCopied = 0;
    if ($tableExists('role_permissions')) {
        $copy = $pdo->prepare(
            "INSERT INTO user_institute_permissions (membership_id, permission_code, granted_by, granted_at)
             SELECT m.id, rp.permission_code, m.granted_by, UTC_TIMESTAMP(6)
             FROM user_institute_roles m
             JOIN roles r ON r.id = m.role_id AND r.status = 'ACTIVE'
             JOIN role_permissions rp ON rp.role_id = r.id
             WHERE m.status = 'ACTIVE'
               AND NOT EXISTS (
                   SELECT 1 FROM user_institute_permissions existing
                   WHERE existing.membership_id = m.id
                     AND existing.permission_code = rp.permission_code
               )"
        );
        $copy->execute();
        $legacyGrantsCopied = $copy->rowCount();
    }

    echo "[OK] Authentication permission and Principal-handover tables are present.\n";
    echo "[OK] Migrated {$legacyGrantsCopied} legacy role permission grant(s) into active memberships.\n";
    echo "Authentication schema upgrade completed for {$database}.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Authentication schema upgrade failed: ' . $error->getMessage() . PHP_EOL);
    fwrite(STDERR, "No data tables were dropped. Some MySQL DDL may already have committed; inspect schema before retrying.\n");
    exit(1);
}
