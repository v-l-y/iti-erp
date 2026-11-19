<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

function api_reset_password(): never
{
    api_require_origin();
    $body=api_body();$token=$body['token']??null;$password=$body['password']??null;
    if(!is_string($token)||strlen($token)<40||strlen($token)>128)
        api_error('INVALID_RESET_TOKEN','Reset token is invalid or expired.',400);
    if(!api_password_is_valid($password))
        api_error('PASSWORD_POLICY_FAILED','Password must contain at least 12 characters.',422);

    $pdo=api_db();$pdo->beginTransaction();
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
            $pdo->rollBack();api_error('INVALID_RESET_TOKEN','Reset token or password is invalid.',400);
        }
        $update=$pdo->prepare('UPDATE users SET password_hash=?,password_changed_at=UTC_TIMESTAMP(6),auth_version=auth_version+1 WHERE id=? AND status="ACTIVE"');
        $update->execute([password_hash($password,PASSWORD_ARGON2ID),$row['user_id']]);
        $pdo->prepare("UPDATE password_reset_tokens SET consumed_at=UTC_TIMESTAMP(6) WHERE id=? AND consumed_at IS NULL")->execute([$row['token_id']]);
        $pdo->prepare("UPDATE password_reset_tokens SET invalidated_at=UTC_TIMESTAMP(6) WHERE user_id=? AND id<>? AND consumed_at IS NULL AND invalidated_at IS NULL")->execute([$row['user_id'],$row['token_id']]);
        $pdo->prepare("UPDATE auth_sessions SET revoked_at=UTC_TIMESTAMP(6),revoke_reason='PASSWORD_RESET' WHERE user_id=? AND revoked_at IS NULL")->execute([$row['user_id']]);
        api_audit(null,(int)$row['user_id'],null,'PASSWORD_RESET','SUCCESS');
        $pdo->commit();
    }catch(Throwable $error){
        if($pdo->inTransaction())$pdo->rollBack();
        throw $error;
    }
    api_clear_session_cookie();
    api_json(['ok'=>true]);
}

function api_recovery_routes(string $method,string $path):bool
{
    if($method==='POST'&&$path==='/api/auth/password-reset'){
        api_reset_password();
    }
    return false;
}
