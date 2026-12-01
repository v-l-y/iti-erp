<?php
declare(strict_types=1);

// Drops the legacy role_permissions table from an upgraded database. Permissions are held per membership
// in user_institute_permissions (copied there by bin/upgrade-auth-schema.php); fresh installs never had it.
//
//   php backend/bin/upgrade-remove-role-permissions.php                     preview only
//   php backend/bin/upgrade-remove-role-permissions.php --apply <backup-dir>
//
// --apply writes every row to <backup-dir>/<database>.role_permissions.json (outside git), verifies the file,
// confirms each legacy grant of an active membership already exists in user_institute_permissions, and only
// then drops the table. If any grant is missing, run bin/upgrade-auth-schema.php first; nothing is dropped.
if (PHP_SAPI !== 'cli') exit(2);
require __DIR__ . '/../src/Core/bootstrap.php';

try {
    $db = Database::connection();
    $database = (string) $db->query('SELECT DATABASE()')->fetchColumn();
    echo "Target database: {$database}" . PHP_EOL;
    $exists = (int) $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'role_permissions'")->fetchColumn();
    if ($exists === 0) {
        echo "role_permissions is not present; nothing to do." . PHP_EOL;
        exit(0);
    }
    $rows = (int) $db->query('SELECT COUNT(*) FROM role_permissions')->fetchColumn();
    $missing = (int) $db->query(
        "SELECT COUNT(*) FROM user_institute_roles m
         JOIN roles r ON r.id = m.role_id AND r.status = 'ACTIVE'
         JOIN role_permissions rp ON rp.role_id = r.id
         WHERE m.status = 'ACTIVE'
           AND NOT EXISTS (SELECT 1 FROM user_institute_permissions p
                           WHERE p.membership_id = m.id AND p.permission_code = rp.permission_code)"
    )->fetchColumn();
    echo "role_permissions: {$rows} row(s); active-membership grants not yet copied: {$missing}." . PHP_EOL;
    if ($missing > 0) {
        fwrite(STDERR, "Run php backend/bin/upgrade-auth-schema.php first; nothing was dropped." . PHP_EOL);
        exit(1);
    }
    if (($argv[1] ?? '') !== '--apply') {
        echo "Preview only. Run with --apply <backup-dir> to back up the rows and drop the table." . PHP_EOL;
        exit(0);
    }
    $dir = $argv[2] ?? '';
    if ($dir === '' || !is_dir($dir) || !is_writable($dir)) {
        fwrite(STDERR, "Give an existing, writable backup directory outside the repository." . PHP_EOL);
        exit(1);
    }
    $data = $db->query('SELECT * FROM role_permissions ORDER BY id')->fetchAll();
    $file = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $database . '.role_permissions.json';
    $json = json_encode(['database' => $database, 'table' => 'role_permissions', 'exported_at' => gmdate('c'), 'rows' => $data],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (file_put_contents($file, $json) === false) {
        fwrite(STDERR, "Could not write {$file}; nothing was dropped." . PHP_EOL);
        exit(1);
    }
    $check = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    if (count($check['rows']) !== $rows) {
        fwrite(STDERR, "Backup row count does not match; nothing was dropped." . PHP_EOL);
        exit(1);
    }
    echo "Backed up {$rows} row(s) to {$file}" . PHP_EOL;
    $db->exec('DROP TABLE role_permissions');
    echo "Dropped role_permissions. Memberships and their permissions are unchanged." . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
