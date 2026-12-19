<?php
declare(strict_types=1);

/**
 * Aadhaar numbers are stored encrypted (AES-256-GCM), with a keyed hash for duplicate checks and the last four
 * digits for masked display.
 *
 * Ciphertext carries its key version as a prefix:
 *   "v2:" ...  AADHAAR_ENCRYPTION_KEY (own HKDF labels for encryption and lookup). Used for every new write
 *              once AADHAAR_ENCRYPTION_KEY is set.
 *   no prefix  Legacy v1: keys derived from AUTH_HMAC_KEY. Read only; new writes use it only while
 *              AADHAAR_ENCRYPTION_KEY is not set.
 *
 * Run `php backend/bin/reencrypt-aadhaar.php --apply` after setting AADHAAR_ENCRYPTION_KEY and before changing
 * or removing AUTH_HMAC_KEY. The lookup hash is versioned with the ciphertext too, so duplicate checks compare
 * every configured version during the transition (see lookupCandidates()).
 */
final class AadhaarVault
{
    private const CIPHER = 'aes-256-gcm';
    public const CURRENT_PREFIX = 'v2:';
    private const LEGACY_PREFIX = 'v1:';

    /** @return array{0: string, 1: string} v2 [encryption key, lookup key] from AADHAAR_ENCRYPTION_KEY */
    private static function v2Keys(): ?array
    {
        $secret = ApiConfig::get('AADHAAR_ENCRYPTION_KEY');
        if (!is_string($secret) || strlen($secret) < 32) {
            return null;
        }
        return [
            hash_hkdf('sha256', $secret, 32, 'iti-erp aadhaar encryption v2'),
            hash_hkdf('sha256', $secret, 32, 'iti-erp aadhaar lookup v2'),
        ];
    }

    /** @return array{0: string, 1: string} legacy v1 [encryption key, lookup key] from AUTH_HMAC_KEY */
    private static function legacyKeys(): array
    {
        $secret = ApiConfig::get('AUTH_HMAC_KEY');
        if (!is_string($secret) || strlen($secret) < 32) {
            throw new RuntimeException('AUTH_HMAC_KEY must contain at least 32 characters.');
        }
        return [
            hash_hkdf('sha256', $secret, 32, 'iti-erp aadhaar encryption v1'),
            hash_hkdf('sha256', $secret, 32, 'iti-erp aadhaar lookup v1'),
        ];
    }

    /** Whether a dedicated AADHAAR_ENCRYPTION_KEY is configured (new writes use version v2). */
    public static function hasDedicatedKey(): bool
    {
        return self::v2Keys() !== null;
    }

    /** The version prefix a new ciphertext will receive. */
    public static function currentVersion(): string
    {
        return self::hasDedicatedKey() ? 'v2' : 'v1';
    }

    /** The stored key version of a ciphertext: 'v2', 'v1' (legacy, no prefix) or another explicit prefix. */
    public static function storedVersion(string $stored): string
    {
        if (preg_match('/\A(v[0-9]+):/', $stored, $match) === 1) {
            return $match[1];
        }
        return 'v1';
    }

    private static function encrypt(string $plain, string $key): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::CIPHER, $key, OPENSSL_RAW_DATA, $nonce, $tag, 'aadhaar', 16);
        if ($cipher === false || strlen($tag) !== 16) {
            throw new RuntimeException('Aadhaar encryption failed.');
        }
        return base64_encode($nonce . $tag . $cipher);
    }

    private static function decrypt(string $encoded, string $key): string
    {
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) < 29) {
            throw new RuntimeException('Aadhaar could not be decrypted.');
        }
        $plain = openssl_decrypt(
            substr($raw, 28),
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            substr($raw, 0, 12),
            substr($raw, 12, 16),
            'aadhaar'
        );
        if ($plain === false) {
            throw new RuntimeException('Aadhaar could not be decrypted.');
        }
        return $plain;
    }

    /** @return array{uid_cipher: string, uid_hash: string, uid_last4: string} */
    public static function protect(string $uid): array
    {
        $v2 = self::v2Keys();
        if ($v2 !== null) {
            [$encKey, $lookupKey] = $v2;
            return [
                'uid_cipher' => self::CURRENT_PREFIX . self::encrypt($uid, $encKey),
                'uid_hash' => hash_hmac('sha256', $uid, $lookupKey),
                'uid_last4' => substr($uid, -4),
            ];
        }
        [$encKey, $lookupKey] = self::legacyKeys();
        return [
            'uid_cipher' => self::encrypt($uid, $encKey),
            'uid_hash' => hash_hmac('sha256', $uid, $lookupKey),
            'uid_last4' => substr($uid, -4),
        ];
    }

    /** Lookup hash for the current write version. */
    public static function lookup(string $uid): string
    {
        $v2 = self::v2Keys();
        if ($v2 !== null) {
            return hash_hmac('sha256', $uid, $v2[1]);
        }
        return hash_hmac('sha256', $uid, self::legacyKeys()[1]);
    }

    /**
     * Every lookup hash a stored uid_hash may hold for this number: the current version first, then the legacy
     * v1 hash while AUTH_HMAC_KEY can still derive it. Duplicate checks use this list so a row written before
     * the dedicated key was enabled still matches the same number written after it.
     *
     * @return list<string>
     */
    public static function lookupCandidates(string $uid): array
    {
        $hashes = [self::lookup($uid)];
        try {
            $hashes[] = hash_hmac('sha256', $uid, self::legacyKeys()[1]);
        } catch (RuntimeException) {
            // AUTH_HMAC_KEY is required in practice; without it only the current version exists.
        }
        return array_values(array_unique($hashes));
    }

    public static function reveal(string $stored): string
    {
        if (str_starts_with($stored, self::CURRENT_PREFIX)) {
            $v2 = self::v2Keys();
            if ($v2 === null) {
                throw new RuntimeException('AADHAAR_ENCRYPTION_KEY is required to read this Aadhaar record.');
            }
            return self::decrypt(substr($stored, strlen(self::CURRENT_PREFIX)), $v2[0]);
        }
        $legacy = str_starts_with($stored, self::LEGACY_PREFIX) ? substr($stored, strlen(self::LEGACY_PREFIX)) : $stored;
        return self::decrypt($legacy, self::legacyKeys()[0]);
    }

    public static function mask(?string $last4): string
    {
        return $last4 === null ? 'Not given' : 'XXXX XXXX ' . $last4;
    }
}
