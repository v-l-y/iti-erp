<?php
declare(strict_types=1);

/**
 * Aadhaar numbers are stored encrypted (AES-256-GCM), with a keyed hash for duplicate checks and the last four
 * digits for masked display. The keys are derived (HKDF) from AUTH_HMAC_KEY with their own labels, so no new
 * secret is needed; rotating AUTH_HMAC_KEY therefore needs the stored Aadhaar numbers re-encrypted first.
 */
final class AadhaarVault
{
    private const CIPHER = 'aes-256-gcm';

    /** @return array{0: string, 1: string} encryption key, lookup key */
    private static function keys(): array
    {
        $secret = ApiConfig::get('AUTH_HMAC_KEY');
        if (!is_string($secret) || strlen($secret) < 32) {
            throw new RuntimeException('AUTH_HMAC_KEY must contain at least 32 characters.');
        }
        return [hash_hkdf('sha256', $secret, 32, 'iti-erp aadhaar encryption v1'), hash_hkdf('sha256', $secret, 32, 'iti-erp aadhaar lookup v1')];
    }

    /** @return array{uid_cipher: string, uid_hash: string, uid_last4: string} */
    public static function protect(string $uid): array
    {
        [$key] = self::keys();
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($uid, self::CIPHER, $key, OPENSSL_RAW_DATA, $nonce, $tag, 'aadhaar', 16);
        if ($cipher === false) throw new RuntimeException('Aadhaar encryption failed.');
        return ['uid_cipher' => base64_encode($nonce . $tag . $cipher), 'uid_hash' => self::lookup($uid), 'uid_last4' => substr($uid, -4)];
    }

    public static function lookup(string $uid): string
    {
        return hash_hmac('sha256', $uid, self::keys()[1]);
    }

    public static function reveal(string $stored): string
    {
        [$key] = self::keys();
        $raw = base64_decode($stored, true);
        $plain = $raw === false || strlen($raw) < 29 ? false
            : openssl_decrypt(substr($raw, 28), self::CIPHER, $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), 'aadhaar');
        if ($plain === false) throw new RuntimeException('Aadhaar could not be decrypted.');
        return $plain;
    }

    public static function mask(?string $last4): string
    {
        return $last4 === null ? 'Not given' : 'XXXX XXXX ' . $last4;
    }
}
