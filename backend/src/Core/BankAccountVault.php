<?php
declare(strict_types=1);

/**
 * Trainee bank account numbers are stored encrypted (AES-256-GCM) with the last four digits for masked display.
 *
 * The key is derived from AADHAAR_ENCRYPTION_KEY with its own label (ciphertext prefix "v2:"), or from AUTH_HMAC_KEY
 * while that key is not set (no prefix). reencrypt-aadhaar.php moves the older rows to v2 together with Aadhaar.
 */
final class BankAccountVault
{
    private const CIPHER = 'aes-256-gcm';
    private const CONTEXT = 'bank-account';
    public const CURRENT_PREFIX = 'v2:';

    private static function key(bool $current): string
    {
        $name = $current ? 'AADHAAR_ENCRYPTION_KEY' : 'AUTH_HMAC_KEY';
        $secret = ApiConfig::get($name);
        if (!is_string($secret) || strlen($secret) < 32) {
            throw new RuntimeException("{$name} must contain at least 32 characters.");
        }
        return hash_hkdf('sha256', $secret, 32, 'iti-erp bank account encryption ' . ($current ? 'v2' : 'v1'));
    }

    /** @return array{bank_account_cipher: ?string, bank_account_last4: ?string} */
    public static function protect(?string $number): array
    {
        if ($number === null) return ['bank_account_cipher' => null, 'bank_account_last4' => null];
        $current = AadhaarVault::hasDedicatedKey();
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($number, self::CIPHER, self::key($current), OPENSSL_RAW_DATA, $nonce, $tag, self::CONTEXT, 16);
        if ($cipher === false || strlen($tag) !== 16) {
            throw new RuntimeException('Bank account encryption failed.');
        }
        return [
            'bank_account_cipher' => ($current ? self::CURRENT_PREFIX : '') . base64_encode($nonce . $tag . $cipher),
            'bank_account_last4' => substr($number, -4),
        ];
    }

    public static function reveal(string $stored): string
    {
        $current = str_starts_with($stored, self::CURRENT_PREFIX);
        $raw = base64_decode($current ? substr($stored, strlen(self::CURRENT_PREFIX)) : $stored, true);
        $plain = $raw === false || strlen($raw) < 29 ? false
            : openssl_decrypt(substr($raw, 28), self::CIPHER, self::key($current), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), self::CONTEXT);
        if ($plain === false) {
            throw new RuntimeException('Bank account could not be decrypted.');
        }
        return $plain;
    }

    /** Whether two stored values hold the same number; the ciphertext itself differs on every encryption. */
    public static function same(?string $a, ?string $b): bool
    {
        if ($a === null || $b === null) return $a === $b;
        return hash_equals(self::reveal($a), self::reveal($b));
    }

    public static function mask(?string $last4): ?string
    {
        return $last4 === null ? null : 'XXXXXX' . $last4;
    }
}
