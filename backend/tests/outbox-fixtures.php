<?php
declare(strict_types=1);

// Testing-only fixture for frontend/tests/outbox-worker-test.mjs.
// Seeds a user, a one-time token and a queued email_outbox row, then reads the row back.
// Requires APP_ENV=testing, TEST_DB_DISPOSABLE=1 and a matching disposable iti_erp_test* database.
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

require_once __DIR__ . '/../src/Core/bootstrap.php';
require_once __DIR__ . '/../src/Modules/Institute/MessageTypeApi.php';

$databaseName = ApiConfig::get('DB_NAME');
$expectedDatabase = getenv('TEST_DB_NAME');
if (ApiConfig::get('APP_ENV') !== 'testing'
    || getenv('TEST_DB_DISPOSABLE') !== '1'
    || !is_string($databaseName)
    || !is_string($expectedDatabase)
    || $databaseName !== $expectedDatabase
    || preg_match('/\Aiti_erp_test(?:_[a-z0-9]+)?\z/i', $databaseName) !== 1) {
    fwrite(STDERR, "Outbox fixtures require APP_ENV=testing and the matching dedicated TEST_DB_NAME.\n");
    exit(2);
}

/** Legacy v1 outbox ciphertext (AUTH_HMAC_KEY derivation), for compatibility checks. */
function legacyOutboxCipher(string $token): string
{
    $material = ApiConfig::get('AUTH_HMAC_KEY');
    if (!is_string($material) || strlen($material) < 32) {
        throw new RuntimeException('AUTH_HMAC_KEY must contain at least 32 characters.');
    }
    $key = hash_hmac('sha256', 'iti-erp-outbox-token-from-auth-key', $material, true);
    $nonce = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($token, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
    if ($cipher === false) throw new RuntimeException('Could not encrypt the test token.');
    return 'v1:' . rtrim(strtr(base64_encode($nonce . $tag . $cipher), '+/', '-_'), '=');
}

$action = $argv[1] ?? '';
$pdo = Database::connection();

try {
    if ($action === 'seed') {
        $kind = (string) ($argv[2] ?? '');
        $email = strtolower(trim((string) ($argv[3] ?? '')));
        $username = strtolower(trim((string) ($argv[4] ?? '')));
        $state = (string) ($argv[5] ?? 'valid');
        $version = (string) ($argv[6] ?? 'current');
        $purpose = match ($kind) {
            'PASSWORD_RESET' => 'PASSWORD_RESET',
            'PRINCIPAL_INVITATION', 'STUDENT_ACTIVATION' => 'INVITATION',
            default => throw new InvalidArgumentException('Unsupported outbox kind.'),
        };
        if (!in_array($state, ['valid', 'superseded', 'consumed', 'expired_token'], true)
            || !in_array($version, ['current', 'legacy'], true)
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || preg_match('/\A[a-z0-9][a-z0-9_]{2,49}\z/', $username) !== 1) {
            throw new InvalidArgumentException('Invalid seed arguments.');
        }
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $tokenCipher = $version === 'legacy' ? legacyOutboxCipher($token) : OutboxTokens::encrypt($token);
        $tokenLifetime = $purpose === 'PASSWORD_RESET' ? '30 MINUTE' : '24 HOUR';

        $pdo->beginTransaction();
        $active = $purpose === 'PASSWORD_RESET';
        $insertUser = $pdo->prepare(
            "INSERT INTO users (username, email, password_hash, status, email_verified_at)
             VALUES (?, ?, ?, ?, ?)"
        );
        $insertUser->execute([
            $username,
            $email,
            $active ? password_hash('OutboxFixturePass123!', PASSWORD_ARGON2ID) : null,
            $active ? 'ACTIVE' : 'INVITED',
            $active ? gmdate('Y-m-d H:i:s') : null,
        ]);
        $userId = (int) $pdo->lastInsertId();

        $expired = $state === 'expired_token';
        $insertToken = $pdo->prepare(
            "INSERT INTO password_reset_tokens
                (user_id, token_purpose, token_hash, created_at, expires_at, consumed_at, invalidated_at)
             VALUES (?, ?, UNHEX(?), UTC_TIMESTAMP(6) - INTERVAL " . ($expired ? '2 HOUR' : '0 SECOND') . ",
                     UTC_TIMESTAMP(6) - INTERVAL " . ($expired ? '1 HOUR' : '0 SECOND') . " + INTERVAL {$tokenLifetime},
                     ?, ?)"
        );
        $insertToken->execute([
            $userId, $purpose, hash('sha256', $token),
            $state === 'consumed' ? gmdate('Y-m-d H:i:s') : null,
            $state === 'superseded' ? gmdate('Y-m-d H:i:s') : null,
        ]);
        $tokenId = (int) $pdo->lastInsertId();

        $insertOutbox = $pdo->prepare(
            "INSERT INTO email_outbox (kind, user_id, recipient_email, recipient_name, institute_name, token, expires_at)
             VALUES (?, ?, ?, ?, NULL, ?, UTC_TIMESTAMP(6) + INTERVAL {$tokenLifetime})"
        );
        $insertOutbox->execute([$kind, $userId, $email, $username, $tokenCipher]);
        $outboxId = (int) $pdo->lastInsertId();
        $pdo->commit();

        echo json_encode([
            'outbox_id' => $outboxId,
            'user_id' => $userId,
            'token_id' => $tokenId,
            'token' => $token,
            'cipher_version' => str_starts_with($tokenCipher, 'v2:') ? 'v2' : 'v1',
        ], JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }

    // Queues one college SMS to each given mobile number, from an SMS account that exists only for this test.
    if ($action === 'seed-sms') {
        $actor = (int) $pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
        $institute = (int) $pdo->query("SELECT MIN(id) FROM institutes WHERE status = 'ACTIVE'")->fetchColumn();
        $pdo->prepare(
            "INSERT INTO institute_message_senders (institute_id, channel, sender_id, template_id, secret_cipher, updated_by) VALUES (?, 'SMS', 'TESTIT', '1', ?, ?)
             ON DUPLICATE KEY UPDATE secret_cipher = VALUES(secret_cipher)"
        )->execute([$institute, SenderVault::protect('key'), $actor]);
        $insert = $pdo->prepare(
            "INSERT INTO email_outbox (kind, institute_id, recipient_mobile, recipient_name, institute_name, message_title, message_text, template_id, template_values, queued_by, expires_at)
             VALUES (?, ?, ?, 'Trainee', 'Test ITI', 'Notice', 'x', '1', '[\"x\"]', ?, UTC_TIMESTAMP(6) + INTERVAL 1 HOUR)"
        );
        $ids = [];
        foreach (array_slice($argv, 2) as $mobile) {
            $insert->execute([MessageTypeApi::CHANNELS['SMS'], $institute, $mobile, $actor]);
            $ids[$mobile] = (int) $pdo->lastInsertId();
        }
        echo json_encode($ids, JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }

    // The state a worker leaves behind when it is stopped while sending.
    if ($action === 'mark-sending') {
        $pdo->prepare("UPDATE email_outbox SET status = 'SENDING', attempts = 1 WHERE id = ? AND status = 'PENDING'")->execute([(int) ($argv[2] ?? 0)]);
        echo json_encode(true), PHP_EOL;
        exit(0);
    }

    if ($action === 'remove-sms-account') {
        $pdo->exec("DELETE FROM institute_message_senders WHERE channel = 'SMS' AND sender_id = 'TESTIT'");
        echo json_encode(true), PHP_EOL;
        exit(0);
    }

    if ($action === 'row') {
        $outboxId = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($outboxId === false) throw new InvalidArgumentException('A valid outbox id is required.');
        $stmt = $pdo->prepare(
            'SELECT status, attempts, token IS NOT NULL AS token_stored, last_error, sent_at
             FROM email_outbox WHERE id = ?'
        );
        $stmt->execute([$outboxId]);
        $row = $stmt->fetch();
        if (!$row) throw new RuntimeException('Outbox row not found.');
        $row['attempts'] = (int) $row['attempts'];
        $row['token_stored'] = (bool) $row['token_stored'];
        echo json_encode($row, JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }

    throw new InvalidArgumentException('Unknown outbox fixture action.');
} catch (Throwable $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
