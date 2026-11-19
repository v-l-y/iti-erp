<?php
declare(strict_types=1);

require_once __DIR__ . '/InstituteOperationsApi.php';

final class MembershipApi extends ApiModule
{

    public function membershipList(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'users.manage');
        $stmt = $this->db->prepare(
            "SELECT m.id, u.id AS user_id, u.display_name, u.email, r.code AS role,
                    m.status, m.granted_at
             FROM user_institute_roles m
             JOIN users u ON u.id = m.user_id
             JOIN roles r ON r.id = m.role_id
             WHERE m.institute_id = ? AND m.status = 'ACTIVE'
             ORDER BY r.code, u.display_name, u.email"
        );
        $stmt->execute([$instituteId]);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function membershipGrant(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $access = $this->authorizeInstitute($session, $instituteId, 'users.manage');
        if ($access['role'] !== 'PRINCIPAL') {
            ApiResponse::error('PRINCIPAL_REQUIRED', 'Only an institute Principal can grant Administrator access.', 403);
        }
        $body = $this->validatedBody();
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 191) {
            ApiResponse::error('VALIDATION_FAILED', 'Enter a valid account email.', 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $target = $pdo->prepare("SELECT id FROM users WHERE email = ? AND status = 'ACTIVE' AND email_verified_at IS NOT NULL FOR UPDATE");
            $target->execute([$email]);
            $userId = $target->fetchColumn();
            if (!$userId) {
                $pdo->rollBack();
                ApiResponse::error('ACTIVE_USER_REQUIRED', 'The account must be invited and activated before institute access can be granted.', 422);
            }
            $role = $pdo->query("SELECT id FROM roles WHERE code = 'ADMINISTRATOR' AND status = 'ACTIVE' LIMIT 1")->fetchColumn();
            if (!$role) throw new RuntimeException('The ADMINISTRATOR role is not provisioned.');
            $insert = $pdo->prepare("INSERT INTO user_institute_roles (user_id,institute_id,role_id,status,granted_by,granted_at) VALUES (?,?,?,'ACTIVE',?,UTC_TIMESTAMP(6))");
            $insert->execute([$userId,$instituteId,$role,$session['user_id']]);
            $membershipId = (int)$pdo->lastInsertId();
            $this->audit((int)$session['user_id'],(int)$userId,$instituteId,'MEMBERSHIP_GRANTED','SUCCESS');
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string)$error->getCode() === '23000') ApiResponse::error('MEMBERSHIP_EXISTS','This account already has active access to the institute.',409);
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id'=>$membershipId,'user_id'=>(int)$userId,'role'=>'ADMINISTRATOR','status'=>'ACTIVE'],201);
    }

    public function membershipRevoke(array $session, int $instituteId, int $membershipId): never
    {
        $this->security->csrfGuard($session);
        $access = $this->authorizeInstitute($session, $instituteId, 'users.manage');
        if ($access['role'] !== 'PRINCIPAL') {
            ApiResponse::error('PRINCIPAL_REQUIRED', 'Only an institute Principal can revoke Administrator access.', 403);
        }
        $body = $this->validatedBody();
        $reason = trim((string)($body['reason'] ?? ''));
        if ($reason === '' || strlen($reason) > 100) ApiResponse::error('VALIDATION_FAILED','Enter a reason of 100 characters or fewer.',422);

        $pdo = $this->db;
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
                ApiResponse::error('MEMBERSHIP_NOT_FOUND','Active institute membership was not found.',404);
            }
            if ((int)$row['user_id'] === (int)$session['user_id']) {
                $pdo->rollBack();
                ApiResponse::error('SELF_REVOCATION_DENIED','You cannot revoke your own institute membership.',409);
            }
            if ($row['role'] !== 'ADMINISTRATOR') {
                $pdo->rollBack();
                ApiResponse::error('PRINCIPAL_REVOCATION_DENIED','Principal access must be changed through the trusted provisioning process.',409);
            }
            $update = $pdo->prepare("UPDATE user_institute_roles SET status='REVOKED',revoked_at=UTC_TIMESTAMP(6),revoked_by=?,revoked_reason=? WHERE id=? AND institute_id=? AND status='ACTIVE'");
            $update->execute([$session['user_id'],$reason,$membershipId,$instituteId]);
            $this->audit((int)$session['user_id'],(int)$row['user_id'],$instituteId,'MEMBERSHIP_REVOKED','SUCCESS');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['ok'=>true,'status'=>'REVOKED']);
    }

    public function accessRoutes(string $method, string $path, ?array $session): bool
    {
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/memberships$#',$path,$m)===1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED','Sign in to continue.',401);
            $instituteId=(int)$m[1];
            if ($method==='GET') $this->membershipList($session,$instituteId);
            if ($method==='POST') $this->membershipGrant($session,$instituteId);
            ApiResponse::error('METHOD_NOT_ALLOWED','Method is not allowed for this endpoint.',405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/memberships/([1-9][0-9]*)/revoke$#',$path,$m)===1&&$method==='POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED','Sign in to continue.',401);
            $this->membershipRevoke($session,(int)$m[1],(int)$m[2]);
        }
        return false;
    }
}
