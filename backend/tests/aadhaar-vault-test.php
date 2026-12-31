<?php
declare(strict_types=1);

// AadhaarVault and OutboxTokens key-version checks. No database or web server is needed.
//   php backend/tests/aadhaar-vault-test.php
//
// Covers the legacy AUTH_HMAC_KEY-derived v1 keys, the dedicated v2 keys (AADHAAR_ENCRYPTION_KEY,
// OUTBOX_ENCRYPTION_KEY), reads of old rows while the new keys are configured, and the refusal to
// read a v2 row when its dedicated key is missing.
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

require_once __DIR__ . '/../src/Core/bootstrap.php';

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$passed, &$failed): void {
    if ($ok) {
        $passed++;
        echo "  PASS {$label}\n";
    } else {
        $failed++;
        echo "  FAIL {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
};
$throws = static function (callable $work): bool {
    try {
        $work();
        return false;
    } catch (Throwable) {
        return true;
    }
};

$authKey = 'vault-test-auth-hmac-key-minimum-32-characters';
$aadhaarKey = 'vault-test-aadhaar-key-0123456789abcdef';
$outboxKey = 'vault-test-outbox-key-0123456789abcdef';

// Fixed first values, so the .env file loader never overrides this test's variables.
putenv('AUTH_HMAC_KEY=' . $authKey);
putenv('AADHAAR_ENCRYPTION_KEY=');
putenv('OUTBOX_ENCRYPTION_KEY=');

$uid = '234567890123';

// --- Legacy Aadhaar v1 (derived from AUTH_HMAC_KEY) -----------------------------------------
$legacy = AadhaarVault::protect($uid);
$legacyLookupKey = hash_hkdf('sha256', $authKey, 32, 'iti-erp aadhaar lookup v1');
$check(!str_starts_with($legacy['uid_cipher'], 'v2:'), 'legacy ciphertext has no v2 prefix');
$check(!str_starts_with($legacy['uid_cipher'], AadhaarVault::CURRENT_PREFIX), 'legacy ciphertext is version v1');
$check(AadhaarVault::hasDedicatedKey() === false, 'no dedicated key yet');
$check(AadhaarVault::reveal($legacy['uid_cipher']) === $uid, 'legacy ciphertext decrypts');
$check(hash_equals(hash_hmac('sha256', $uid, $legacyLookupKey), $legacy['uid_hash']), 'legacy lookup hash unchanged');
$check($legacy['uid_last4'] === '0123', 'last four digits kept');

// --- Dedicated Aadhaar v2 key ----------------------------------------------------------------
putenv('AADHAAR_ENCRYPTION_KEY=short-key');
$check(AadhaarVault::hasDedicatedKey() === false, 'a key shorter than 32 characters is ignored');
putenv('AADHAAR_ENCRYPTION_KEY=' . $aadhaarKey);
$check(AadhaarVault::hasDedicatedKey() === true, 'dedicated Aadhaar key detected');

$current = AadhaarVault::protect($uid);
$check(str_starts_with($current['uid_cipher'], 'v2:'), 'new ciphertext carries the v2 prefix');
$check(str_starts_with($current['uid_cipher'], AadhaarVault::CURRENT_PREFIX), 'new ciphertext is version v2');
$check(AadhaarVault::reveal($current['uid_cipher']) === $uid, 'v2 ciphertext decrypts');
$check($current['uid_cipher'] !== $legacy['uid_cipher'], 'v2 ciphertext differs from the v1 ciphertext');
$check(hash_equals(AadhaarVault::lookup($uid), $current['uid_hash']), 'lookup() is the current-version hash');
$check($current['uid_hash'] !== $legacy['uid_hash'], 'v2 lookup hash differs from the legacy hash');
$candidates = AadhaarVault::lookupCandidates($uid);
$check(count($candidates) === 2 && in_array($current['uid_hash'], $candidates, true) && in_array($legacy['uid_hash'], $candidates, true), 'lookupCandidates covers v2 and legacy v1');
$check(AadhaarVault::reveal($legacy['uid_cipher']) === $uid, 'legacy ciphertext still decrypts while v2 is configured');

// A v2 ciphertext requires its dedicated key to be readable.
putenv('AADHAAR_ENCRYPTION_KEY=');
$check($throws(static fn() => AadhaarVault::reveal($current['uid_cipher'])), 'v2 ciphertext is unreadable without AADHAAR_ENCRYPTION_KEY');
$check(AadhaarVault::reveal($legacy['uid_cipher']) === $uid, 'legacy ciphertext still decrypts without the v2 key');

// --- Bank account numbers ---------------------------------------------------------------------
$account = '012345678901';
$legacyBank = BankAccountVault::protect($account)['bank_account_cipher'];
$check(!str_starts_with($legacyBank, 'v2:') && BankAccountVault::reveal($legacyBank) === $account, 'bank account round trip without a dedicated key');
putenv('AADHAAR_ENCRYPTION_KEY=' . $aadhaarKey);
$bank = BankAccountVault::protect($account);
$check(str_starts_with($bank['bank_account_cipher'], 'v2:') && $bank['bank_account_last4'] === '8901', 'bank account uses the dedicated key and keeps the last four digits');
$check(!str_contains($bank['bank_account_cipher'], $account) && BankAccountVault::reveal($bank['bank_account_cipher']) === $account, 'bank account v2 round trip');
$check(BankAccountVault::same($bank['bank_account_cipher'], $legacyBank), 'the same account matches across key versions');
$check(!BankAccountVault::same($bank['bank_account_cipher'], BankAccountVault::protect('012345678902')['bank_account_cipher'])
    && !BankAccountVault::same(null, $legacyBank) && BankAccountVault::same(null, null), 'a different or missing account does not match');
$check($throws(static fn() => AadhaarVault::reveal($bank['bank_account_cipher'])), 'an Aadhaar read cannot open a bank account');
putenv('AADHAAR_ENCRYPTION_KEY=');

// --- Outbox tokens ---------------------------------------------------------------------------
putenv('OUTBOX_ENCRYPTION_KEY=');
$legacyTokenCipher = OutboxTokens::encrypt('legacy-token-value-0000000000000000000001');
$check(str_starts_with($legacyTokenCipher, 'v1:'), 'outbox without a dedicated key writes v1');
$check(OutboxTokens::decrypt($legacyTokenCipher) === 'legacy-token-value-0000000000000000000001', 'outbox v1 round trip');

putenv('OUTBOX_ENCRYPTION_KEY=' . $outboxKey);
$v2TokenCipher = OutboxTokens::encrypt('new-token-value-000000000000000000000002');
$check(str_starts_with($v2TokenCipher, 'v2:'), 'outbox with a dedicated key writes v2');
$check(OutboxTokens::decrypt($v2TokenCipher) === 'new-token-value-000000000000000000000002', 'outbox v2 round trip');
$check(OutboxTokens::decrypt($legacyTokenCipher) === 'legacy-token-value-0000000000000000000001', 'outbox v1 from AUTH_HMAC_KEY still decrypts while v2 key is set');

// Rows encrypted before versioning with OUTBOX_ENCRYPTION_KEY set are also v1 (old derivation).
$oldKey = hash_hmac('sha256', 'iti-erp-outbox-token', $outboxKey, true);
$nonce = random_bytes(12);
$tag = '';
$oldCipher = openssl_encrypt('old-dedicated-token-0000000000000000000003', 'aes-256-gcm', $oldKey, OPENSSL_RAW_DATA, $nonce, $tag);
$oldRow = 'v1:' . rtrim(strtr(base64_encode($nonce . $tag . $oldCipher), '+/', '-_'), '=');
$check(OutboxTokens::decrypt($oldRow) === 'old-dedicated-token-0000000000000000000003', 'old v1 row made with OUTBOX_ENCRYPTION_KEY decrypts');

putenv('OUTBOX_ENCRYPTION_KEY=');
$check($throws(static fn() => OutboxTokens::decrypt($v2TokenCipher)), 'outbox v2 ciphertext is unreadable without OUTBOX_ENCRYPTION_KEY');

echo "\nAadhaar vault checks: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
