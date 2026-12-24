<?php
declare(strict_types=1);

/**
 * An institute's sender secrets (mailbox password, SMS and WhatsApp keys) are stored encrypted (AES-256-GCM). The key is derived with its own label from
 * AADHAAR_ENCRYPTION_KEY (prefix "v2:"), or from AUTH_HMAC_KEY while that key is not set (prefix "v1:").
 * If the key is replaced, they can no longer be read and the Principal saves the settings again.
 */
final class SenderVault
{
    private const CIPHER = 'aes-256-gcm';
    private const KEYS = ['v2:' => 'AADHAAR_ENCRYPTION_KEY', 'v1:' => 'AUTH_HMAC_KEY'];

    public static function protect(string $secret): string
    {
        $prefix = AadhaarVault::hasDedicatedKey() ? 'v2:' : 'v1:';
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($secret, self::CIPHER, self::key($prefix), OPENSSL_RAW_DATA, $nonce, $tag);
        if ($cipher === false || strlen($tag) !== 16) {
            throw new RuntimeException('Sender secret encryption failed.');
        }
        return $prefix . base64_encode($nonce . $tag . $cipher);
    }

    public static function reveal(string $stored): string
    {
        $prefix = substr($stored, 0, 3);
        $raw = isset(self::KEYS[$prefix]) ? base64_decode(substr($stored, 3), true) : false;
        $plain = $raw === false || strlen($raw) < 29 ? false
            : openssl_decrypt(substr($raw, 28), self::CIPHER, self::key($prefix), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        if ($plain === false) {
            throw new RuntimeException('The saved sender password or key cannot be read; save the college setting again.');
        }
        return $plain;
    }

    private static function key(string $prefix): string
    {
        $secret = ApiConfig::get(self::KEYS[$prefix]);
        if (!is_string($secret) || strlen($secret) < 32) {
            throw new RuntimeException(self::KEYS[$prefix] . ' must contain at least 32 characters.');
        }
        return hash_hkdf('sha256', $secret, 32, 'iti-erp institute mailbox');
    }
}
