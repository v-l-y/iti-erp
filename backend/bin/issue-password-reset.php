<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Core/bootstrap.php';

final class IssuePasswordResetCommand
{
    public function run(array $arguments): void
    {

        if(PHP_SAPI!=='cli'){fwrite(STDERR,"This command can only run from the trusted server shell.\n");exit(1);}
        $email=strtolower(trim($arguments[1]??''));
        if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>191){
            fwrite(STDERR,"Usage: php backend/bin/issue-password-reset.php <email>\n");exit(2);
        }
        $pdo=Database::connection();
        $q=$pdo->prepare("SELECT id,status FROM users WHERE email=? LIMIT 1");$q->execute([$email]);$user=$q->fetch();
        if(!$user||$user['status']!=='ACTIVE'){
            fwrite(STDERR,"Active account not found.\n");exit(1);
        }
        $token=rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'=');
        $pdo->beginTransaction();
        try{
            $pdo->prepare("UPDATE password_reset_tokens SET invalidated_at=UTC_TIMESTAMP(6) WHERE user_id=? AND token_purpose='PASSWORD_RESET' AND consumed_at IS NULL AND invalidated_at IS NULL")->execute([$user['id']]);
            $insert=$pdo->prepare("INSERT INTO password_reset_tokens (user_id,token_purpose,token_hash,created_at,expires_at) VALUES (?,'PASSWORD_RESET',UNHEX(?),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)+INTERVAL 30 MINUTE)");
            $insert->execute([$user['id'],hash('sha256',$token)]);
            (new AuditLogger($pdo))->record(null,(int)$user['id'],null,'PASSWORD_RESET_ISSUED','SUCCESS');
            $pdo->commit();
        }catch(Throwable $error){
            if($pdo->inTransaction())$pdo->rollBack();
            fwrite(STDERR,$error->getMessage()."\n");exit(1);
        }
        fwrite(STDOUT,"Deliver this password-reset token through a trusted channel; it is shown only once:\n{$token}\n");
    }
}

(new IssuePasswordResetCommand())->run($argv);
