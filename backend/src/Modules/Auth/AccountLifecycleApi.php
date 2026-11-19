<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';

final class AccountLifecycleApi extends ApiModule
{

    public function activateInvitation(): never
    {
        $this->security->requireOrigin();
        $body = $this->validatedBody();
        $token = $body['token'] ?? '';
        $password = $body['password'] ?? '';
        if (!is_string($token) || strlen($token) < 40 || strlen($token) > 128) {
            ApiResponse::error('INVALID_INVITATION', 'Invitation is invalid or expired.', 400);
        }
        if (!PasswordPolicy::isValid($password)) {
            ApiResponse::error('PASSWORD_POLICY_FAILED', 'Password must contain at least 12 characters.', 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $query = $pdo->prepare(
                "SELECT t.id AS token_id, t.user_id, u.status
                 FROM password_reset_tokens t
                 JOIN users u ON u.id = t.user_id
                 WHERE t.token_hash = UNHEX(?) AND t.token_purpose = 'INVITATION'
                   AND t.consumed_at IS NULL AND t.invalidated_at IS NULL
                   AND t.expires_at > UTC_TIMESTAMP(6)
                 FOR UPDATE"
            );
            $query->execute([hash('sha256', $token)]);
            $invite = $query->fetch();
            if (!$invite || $invite['status'] !== 'INVITED') {
                $pdo->rollBack();
                ApiResponse::error('INVALID_INVITATION', 'Invitation is invalid or expired.', 400);
            }

            $update = $pdo->prepare(
                "UPDATE users SET password_hash = ?, status = 'ACTIVE',
                        email_verified_at = UTC_TIMESTAMP(6), password_changed_at = UTC_TIMESTAMP(6)
                 WHERE id = ? AND status = 'INVITED'"
            );
            $update->execute([password_hash($password, PASSWORD_ARGON2ID), $invite['user_id']]);
            $consume = $pdo->prepare(
                'UPDATE password_reset_tokens SET consumed_at = UTC_TIMESTAMP(6) WHERE id = ? AND consumed_at IS NULL'
            );
            $consume->execute([$invite['token_id']]);
            $this->audit(null, (int) $invite['user_id'], null, 'INVITATION_ACTIVATED', 'SUCCESS');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }

        ApiResponse::json(['ok' => true]);
    }

    public function resetPassword(): never
    {
        $this->security->requireOrigin();
        $body=$this->validatedBody();$token=$body['token']??null;$password=$body['password']??null;
        if(!is_string($token)||strlen($token)<40||strlen($token)>128)
            ApiResponse::error('INVALID_RESET_TOKEN','Reset token is invalid or expired.',400);
        if(!PasswordPolicy::isValid($password))
            ApiResponse::error('PASSWORD_POLICY_FAILED','Password must contain at least 12 characters.',422);

        $pdo=$this->db;$pdo->beginTransaction();
        try{
            $q=$pdo->prepare(
                "SELECT t.id AS token_id,t.user_id,u.status
                 FROM password_reset_tokens t JOIN users u ON u.id=t.user_id
                 WHERE t.token_hash=UNHEX(?) AND t.token_purpose='PASSWORD_RESET'
                   AND t.consumed_at IS NULL AND t.invalidated_at IS NULL
                   AND t.expires_at>UTC_TIMESTAMP(6)
                 FOR UPDATE"
            );
            $q->execute([hash('sha256',$token)]);$row=$q->fetch();
            if(!$row||$row['status']!=='ACTIVE'){
                $pdo->rollBack();ApiResponse::error('INVALID_RESET_TOKEN','Reset token or password is invalid.',400);
            }
            $update=$pdo->prepare('UPDATE users SET password_hash=?,password_changed_at=UTC_TIMESTAMP(6),auth_version=auth_version+1 WHERE id=? AND status="ACTIVE"');
            $update->execute([password_hash($password,PASSWORD_ARGON2ID),$row['user_id']]);
            $pdo->prepare("UPDATE password_reset_tokens SET consumed_at=UTC_TIMESTAMP(6) WHERE id=? AND consumed_at IS NULL")->execute([$row['token_id']]);
            $pdo->prepare("UPDATE password_reset_tokens SET invalidated_at=UTC_TIMESTAMP(6) WHERE user_id=? AND id<>? AND consumed_at IS NULL AND invalidated_at IS NULL")->execute([$row['user_id'],$row['token_id']]);
            $pdo->prepare("UPDATE auth_sessions SET revoked_at=UTC_TIMESTAMP(6),revoke_reason='PASSWORD_RESET' WHERE user_id=? AND revoked_at IS NULL")->execute([$row['user_id']]);
            $this->audit(null,(int)$row['user_id'],null,'PASSWORD_RESET','SUCCESS');
            $pdo->commit();
        }catch(Throwable $error){
            if($pdo->inTransaction())$pdo->rollBack();
            throw $error;
        }
        $this->security->clearSessionCookie();
        ApiResponse::json(['ok'=>true]);
    }
}
