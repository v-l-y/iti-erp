<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Core/bootstrap.php';

final class RolePermissionCommand
{
    public function run(array $arguments): void
    {

        if (PHP_SAPI !== 'cli') {
            fwrite(STDERR, "This command can only run from the trusted server shell.\n");
            exit(1);
        }

        $action = strtolower(trim($arguments[1] ?? ''));
        $roleCode = strtoupper(trim($arguments[2] ?? ''));
        $permission = strtolower(trim($arguments[3] ?? ''));
        $catalog = [
            'institute.view','institute.manage','masters.manage',
            'users.manage',
            'admission.view','admission.manage','admission.review',
            'examination.view','examination.manage','certificate.issue',
            'fees.view','fees.manage','fees.approve',
        ];
        if (!in_array($action, ['grant','revoke'], true)
            || !in_array($roleCode, ['PRINCIPAL','ADMINISTRATOR'], true)
            || !in_array($permission, $catalog, true)) {
            fwrite(STDERR, "Usage: php backend/bin/role-permission.php <grant|revoke> <PRINCIPAL|ADMINISTRATOR> <permission-code>\n");
            fwrite(STDERR, "Allowed codes: " . implode(', ', $catalog) . "\n");
            exit(2);
        }

        $pdo=Database::connection();
        $role=$pdo->prepare("SELECT id FROM roles WHERE code=? AND status='ACTIVE'");
        $role->execute([$roleCode]);$roleId=$role->fetchColumn();
        if(!$roleId){fwrite(STDERR,"Active role not found. Run the Principal invitation command first.\n");exit(1);}
        $pdo->beginTransaction();
        try{
            if($action==='grant'){
                $stmt=$pdo->prepare('INSERT INTO role_permissions (role_id,permission_code) VALUES (?,?) ON DUPLICATE KEY UPDATE permission_code=VALUES(permission_code)');
                $stmt->execute([$roleId,$permission]);
                $outcome='SUCCESS';
            }else{
                $stmt=$pdo->prepare('DELETE FROM role_permissions WHERE role_id=? AND permission_code=?');
                $stmt->execute([$roleId,$permission]);
                $outcome='SUCCESS';
            }
            (new AuditLogger($pdo))->record(null,null,null,'ROLE_PERMISSION_'.strtoupper($action),'SUCCESS');
            $pdo->commit();
        }catch(Throwable $error){
            if($pdo->inTransaction())$pdo->rollBack();
            fwrite(STDERR,$error->getMessage()."\n");exit(1);
        }
        fwrite(STDOUT,strtoupper($action)." {$permission} for {$roleCode}.\n");
    }
}

(new RolePermissionCommand())->run($argv);
