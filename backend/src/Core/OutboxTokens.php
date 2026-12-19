<?php
declare(strict_types=1);

/**
 * Encrypts the one-time link token while it waits in email_outbox, so a database backup or
 * read-only leak does not expose a working invitation or password-reset token.
 *
 * Ciphertext carries its key version as a prefix:
 *   "v2:" ...  OUTBOX_ENCRYPTION_KEY (own HKDF label). Used for new writes when the key is set.
 *   "v1:" ...  Legacy keys: the old OUTBOX_ENCRYPTION_KEY derivation, or AUTH_HMAC_KEY when no dedicated
 *              key was set. Read only. Queued rows are short-lived, so they drain by themselves.
 */
final class OutboxTokens
{
    private const PREFIX_V1 = 'v1:';
    private const PREFIX_V2 = 'v2:';

    public static function encrypt(string $token): string
    {
        $v2Key = self::v2Key();
        if ($v2Key !== null) {
            return self::PREFIX_V2 . self::seal($token, $v2Key);
        }
        return self::PREFIX_V1 . self::seal($token, self::legacyAuthKey());
    }

    public static function decrypt(string $stored): string
    {
        if (str_starts_with($stored, self::PREFIX_V2)) {
            $key = self::v2Key();
            if ($key === null) {
                throw new RuntimeException('OUTBOX_ENCRYPTION_KEY is required to read this queued email token.');
            }
            return self::open(substr($stored, strlen(self::PREFIX_V2)), $key);
        }
        if (!str_starts_with($stored, self::PREFIX_V1)) {
            throw new RuntimeException('Queued email token is not encrypted.');
        }
        $payload = substr($stored, strlen(self::PREFIX_V1));
        $failure = null;
        foreach (self::legacyKeys() as $key) {
            try {
                return self::open($payload, $key);
            } catch (RuntimeException $error) {
                $failure = $error;
            }
        }
        throw $failure ?? new RuntimeException('Queued email token could not be decrypted.');
    }

    /** New dedicated key (version v2), or null when OUTBOX_ENCRYPTION_KEY is not configured. */
    private static function v2Key(): ?string
    {
        $material = ApiConfig::get('OUTBOX_ENCRYPTION_KEY');
        if ($material === null || strlen($material) < 32) {
            return null;
        }
        return hash_hkdf('sha256', $material, 32, 'iti-erp outbox token v2');
    }

    private static function legacyAuthKey(): string
    {
        $material = ApiConfig::get('AUTH_HMAC_KEY');
        if ($material === null || strlen($material) < 32) {
            throw new RuntimeException('OUTBOX_ENCRYPTION_KEY or AUTH_HMAC_KEY must contain at least 32 characters.');
        }
        return hash_hmac('sha256', 'iti-erp-outbox-token-from-auth-key', $material, true);
    }

    /**
     * Keys that may have produced a legacy "v1:" row: first the old OUTBOX_ENCRYPTION_KEY derivation
     * (used when the dedicated key was set before versioning), then the AUTH_HMAC_KEY derivation.
     *
     * @return list<string>
     */
    private static function legacyKeys(): array
    {
        $keys = [];
        $material = ApiConfig::get('OUTBOX_ENCRYPTION_KEY');
        if ($material !== null && strlen($material) >= 32) {
            $keys[] = hash_hmac('sha256', 'iti-erp-outbox-token', $material, true);
        }
        $auth = ApiConfig::get('AUTH_HMAC_KEY');
        if ($auth !== null && strlen($auth) >= 32) {
            $keys[] = hash_hmac('sha256', 'iti-erp-outbox-token-from-auth-key', $auth, true);
        }
        return $keys;
    }

    private static function seal(string $token, string $key): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($token, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($cipher === false || strlen($tag) !== 16) {
            throw new RuntimeException('Could not protect the queued email token.');
        }
        return rtrim(strtr(base64_encode($nonce . $tag . $cipher), '+/', '-_'), '=');
    }

    private static function open(string $encoded, string $key): string
    {
        $raw = base64_decode(strtr($encoded, '-_', '+/'), true);
        if ($raw === false || strlen($raw) < 29) {
            throw new RuntimeException('Queued email token is damaged.');
        }
        $plain = openssl_decrypt(
            substr($raw, 28),
            'aes-256-gcm',
            $key,
            OPENSSL_RAW_DATA,
            substr($raw, 0, 12),
            substr($raw, 12, 16)
        );
        if ($plain === false) {
            throw new RuntimeException('Queued email token could not be decrypted.');
        }
        return $plain;
    }
}
