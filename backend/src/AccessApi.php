<?php
declare(strict_types=1);

require_once __DIR__ . '/CoreApi.php';

function api_membership_list(array $session, int $instituteId): never
{
    api_authorize_institute($session, $instituteId, 'users.manage');
    $stmt = api_db()->prepare(
        "SELECT m.id, u.id AS user_id, u.display_name, u.email, r.code AS role,
                m.status, m.granted_at
         FROM user_institute_roles m
         JOIN users u ON u.id = m.user_id
         JOIN roles r ON r.id = m.role_id
         WHERE m.institute_id = ? AND m.status = 'ACTIVE'
         ORDER BY r.code, u.display_name, u.email"
    );
    $stmt->execute([$instituteId]);
    api_json(['data' => $stmt->fetchAll()]);
}

function api_membership_grant(array $session, int $instituteId): never
{
    api_csrf_guard($session);
    $access = api_authorize_institute($session, $instituteId, 'users.manage');
    if ($access['role'] !== 'PRINCIPAL') {
        api_error('PRINCIPAL_REQUIRED', 'Only an institute Principal can grant Administrator access.', 403);
    }
    $body = api_body();
    $email = strtolower(trim((string) ($body['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 191) {
        api_error('VALIDATION_FAILED', 'Enter a valid account email.', 422);
    }

    $pdo = api_db();
    $pdo->beginTransaction();
    try {
        $target = $pdo->prepare("SELECT id FROM users WHERE email = ? AND status = 'ACTIVE' AND email_verified_at IS NOT NULL FOR UPDATE");
        $target->execute([$email]);
        $userId = $target->fetchColumn();
        if (!$userId) {
            $pdo->rollBack();
            api_error('ACTIVE_USER_REQUIRED', 'The account must be invited and activated before institute access can be granted.', 422);
        }
        $role = $pdo->query("SELECT id FROM roles WHERE code = 'ADMINISTRATOR' AND status = 'ACTIVE' LIMIT 1")->fetchColumn();
        if (!$role) throw new RuntimeException('The ADMINISTRATOR role is not provisioned.');
        $insert = $pdo->prepare("INSERT INTO user_institute_roles (user_id,institute_id,role_id,status,granted_by,granted_at) VALUES (?,?,?,'ACTIVE',?,UTC_TIMESTAMP(6))");
        $insert->execute([$userId,$instituteId,$role,$session['user_id']]);
        api_audit((int)$session['user_id'],(int)$userId,$instituteId,'MEMBERSHIP_GRANTED','SUCCESS');
        $membershipId = (int)$pdo->lastInsertId();
        $pdo->commit();
    } catch (PDOException $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ((string)$error->getCode() === '23000') api_error('MEMBERSHIP_EXISTS','This account already has active access to the institute.',409);
        throw $error;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    api_json(['id'=>$membershipId,'user_id'=>(int)$userId,'role'=>'ADMINISTRATOR','status'=>'ACTIVE'],201);
}

function api_membership_revoke(array $session, int $instituteId, int $membershipId): never
{
    api_csrf_guard($session);
    $access = api_authorize_institute($session, $instituteId, 'users.manage');
    if ($access['role'] !== 'PRINCIPAL') {
        api_error('PRINCIPAL_REQUIRED', 'Only an institute Principal can revoke Administrator access.', 403);
    }
    $body = api_body();
    $reason = trim((string)($body['reason'] ?? ''));
    if ($reason === '' || strlen($reason) > 100) api_error('VALIDATION_FAILED','Enter a reason of 100 characters or fewer.',422);

    $pdo = api_db();
    $pdo->beginTransaction();
    try {
        $membership = $pdo->prepare(
            "SELECT m.user_id,r.code AS role FROM user_institute_roles m
             JOIN roles r ON r.id=m.role_id
             WHERE m.id=? AND m.institute_id=? AND m.status='ACTIVE' FOR UPDATE"
        );
        $membership->execute([$membershipId,$instituteId]);
        $row = $membership->fetch();
        if (!$row) {
            $pdo->rollBack();
            api_error('MEMBERSHIP_NOT_FOUND','Active institute membership was not found.',404);
        }
        if ((int)$row['user_id'] === (int)$session['user_id']) {
            $pdo->rollBack();
            api_error('SELF_REVOCATION_DENIED','You cannot revoke your own institute membership.',409);
        }
        if ($row['role'] !== 'ADMINISTRATOR') {
            $pdo->rollBack();
            api_error('PRINCIPAL_REVOCATION_DENIED','Principal access must be changed through the trusted provisioning process.',409);
        }
        $update = $pdo->prepare("UPDATE user_institute_roles SET status='REVOKED',revoked_at=UTC_TIMESTAMP(6),revoked_by=?,revoked_reason=? WHERE id=? AND institute_id=? AND status='ACTIVE'");
        $update->execute([$session['user_id'],$reason,$membershipId,$instituteId]);
        api_audit((int)$session['user_id'],(int)$row['user_id'],$instituteId,'MEMBERSHIP_REVOKED','SUCCESS');
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    api_json(['ok'=>true,'status'=>'REVOKED']);
}

function api_access_routes(string $method, string $path, ?array $session): bool
{
    if (preg_match('#^/api/institutes/([1-9][0-9]*)/memberships$#',$path,$m)===1) {
        if (!$session) api_error('UNAUTHENTICATED','Sign in to continue.',401);
        $instituteId=(int)$m[1];
        if ($method==='GET') api_membership_list($session,$instituteId);
        if ($method==='POST') api_membership_grant($session,$instituteId);
        api_error('METHOD_NOT_ALLOWED','Method is not allowed for this endpoint.',405);
    }
    if (preg_match('#^/api/institutes/([1-9][0-9]*)/memberships/([1-9][0-9]*)/revoke$#',$path,$m)===1&&$method==='POST') {
        if (!$session) api_error('UNAUTHENTICATED','Sign in to continue.',401);
        api_membership_revoke($session,(int)$m[1],(int)$m[2]);
    }
    return false;
}
