<?php
declare(strict_types=1);

/**
 * Encrypts the one-time link token while it waits in email_outbox, so a database backup or
 * read-only leak does not expose a working invitation or password-reset token.
 * The key comes from OUTBOX_ENCRYPTION_KEY; when it is not set, it is derived from AUTH_HMAC_KEY.
 */
final class OutboxTokens
{
    private const PREFIX = 'v1:';

    public static function encrypt(string $token): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($token, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $nonce, $tag);
        if ($cipher === false || strlen($tag) !== 16) {
            throw new RuntimeException('Could not protect the queued email token.');
        }
        return self::PREFIX . rtrim(strtr(base64_encode($nonce . $tag . $cipher), '+/', '-_'), '=');
    }

    public static function decrypt(string $stored): string
    {
        if (!str_starts_with($stored, self::PREFIX)) {
            throw new RuntimeException('Queued email token is not encrypted.');
        }
        $raw = base64_decode(strtr(substr($stored, strlen(self::PREFIX)), '-_', '+/'), true);
        if ($raw === false || strlen($raw) < 29) {
            throw new RuntimeException('Queued email token is damaged.');
        }
        $nonce = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $cipher = substr($raw, 28);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $nonce, $tag);
        if ($plain === false) {
            throw new RuntimeException('Queued email token could not be decrypted.');
        }
        return $plain;
    }

    private static function key(): string
    {
        $material = ApiConfig::get('OUTBOX_ENCRYPTION_KEY');
        $context = 'iti-erp-outbox-token';
        if ($material === null || strlen($material) < 32) {
            $material = ApiConfig::get('AUTH_HMAC_KEY');
            $context = 'iti-erp-outbox-token-from-auth-key';
        }
        if ($material === null || strlen($material) < 32) {
            throw new RuntimeException('OUTBOX_ENCRYPTION_KEY or AUTH_HMAC_KEY must contain at least 32 characters.');
        }
        return hash_hmac('sha256', $context, $material, true);
    }
}
