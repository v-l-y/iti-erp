<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require __DIR__ . '/../src/Core/bootstrap.php';
$db = Database::connection();
$name = $db->query('SELECT DATABASE()')->fetchColumn();
echo "Target: $name\n";
if (!in_array($name, ['iti_erp_test', 'iti_postman_test'], true)) throw new RuntimeException('Only explicitly isolated test databases are supported. Production must use a separately reviewed deployment.');
$memberships = $db->query("SELECT m.id,m.user_id,m.institute_id FROM user_institute_roles m JOIN roles r ON r.id=m.role_id WHERE r.code='ADMINISTRATOR' AND m.status='ACTIVE'")->fetchAll();
echo count($memberships) . " Administrator memberships; Principal grants untouched.\n";
if (($argv[1] ?? '') !== '--apply') exit(0);
$db->beginTransaction();
try {
    $security = new ApiSecurity(new ApiRequest('CLI', '/migration/administrator-policy'));
    $audit = new AuditLogger($db, $security);
    foreach ($memberships as $m) {
        $q=$db->prepare('SELECT permission_code FROM user_institute_permissions WHERE membership_id=? AND revoked_at IS NULL FOR UPDATE');
        $q->execute([$m['id']]); $current=$q->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_diff($current, PermissionPolicy::ADMINISTRATOR) as $code) {
            $db->prepare('UPDATE user_institute_permissions SET revoked_at=UTC_TIMESTAMP(6) WHERE membership_id=? AND permission_code=? AND revoked_at IS NULL')->execute([$m['id'],$code]);
        }
        foreach (array_diff(PermissionPolicy::ADMINISTRATOR,$current) as $code) {
            $db->prepare('INSERT INTO user_institute_permissions (membership_id,permission_code,granted_at) VALUES (?,?,UTC_TIMESTAMP(6))')->execute([$m['id'],$code]);
        }
        $audit->record(null,(int)$m['user_id'],(int)$m['institute_id'],'ADMINISTRATOR_POLICY_MIGRATED','SUCCESS');
    }
    $db->commit();
} catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
echo "Applied; revoked grants retained for history.\n";

