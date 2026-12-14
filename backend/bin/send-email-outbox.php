<?php
declare(strict_types=1);

// Delivers queued email (currently password-reset links) outside the HTTP request.
// Run from cron every minute, for example:
//   * * * * * cd /path/to/backend && php bin/send-email-outbox.php >> /tmp/iti-email-outbox.log 2>&1
// A process-wide named lock keeps overlapping cron runs from sending the same row twice.
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}
require_once __DIR__ . '/../src/Core/bootstrap.php';

const OUTBOX_MAX_ATTEMPTS = 5;

try {
    $db = Database::connection();
    $lock = $db->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute(['iti-erp-email-outbox']);
    if ((int) $lock->fetchColumn() !== 1) {
        fwrite(STDOUT, "Another outbox worker is running; nothing done.\n");
        exit(0);
    }

    $emailService = EmailService::getInstance();
    $select = $db->prepare(
        "SELECT id, kind, user_id, recipient_email, recipient_name, institute_name, token, attempts
         FROM email_outbox
         WHERE status = 'PENDING' AND available_at <= UTC_TIMESTAMP(6)
         ORDER BY id
         LIMIT 50"
    );
    $select->execute();
    $rows = $select->fetchAll();

    $counts = ['sent' => 0, 'retry' => 0, 'failed' => 0, 'cancelled' => 0];
    $cancel = $db->prepare(
        "UPDATE email_outbox SET status = 'CANCELLED', token = NULL, last_error = ?
         WHERE id = ? AND status = 'PENDING'"
    );
    $tokenUsable = $db->prepare(
        "SELECT 1 FROM password_reset_tokens
         WHERE token_hash = UNHEX(?) AND user_id = ? AND token_purpose = 'PASSWORD_RESET'
           AND consumed_at IS NULL AND invalidated_at IS NULL AND expires_at > UTC_TIMESTAMP(6)"
    );

    foreach ($rows as $row) {
        if ($row['kind'] !== 'PASSWORD_RESET' || !is_string($row['token']) || $row['token'] === '') {
            $cancel->execute(['Unsupported or empty outbox payload', $row['id']]);
            $counts['cancelled']++;
            continue;
        }
        // Never send a reset link whose token was superseded, consumed or expired.
        $tokenUsable->execute([hash('sha256', $row['token']), $row['user_id']]);
        if (!$tokenUsable->fetchColumn()) {
            $tokenUsable->closeCursor();
            $cancel->execute(['Reset code is no longer valid', $row['id']]);
            $counts['cancelled']++;
            continue;
        }
        $tokenUsable->closeCursor();

        $claim = $db->prepare("UPDATE email_outbox SET attempts = attempts + 1 WHERE id = ? AND status = 'PENDING'");
        $claim->execute([$row['id']]);
        if ($claim->rowCount() !== 1) {
            continue;
        }
        $attempts = (int) $row['attempts'] + 1;
        $error = null;
        $sent = false;
        try {
            if (!$emailService->isConfigured()) {
                $error = 'Email service is not configured';
            } else {
                $sent = $emailService->sendPasswordReset(
                    $row['recipient_email'],
                    (string) ($row['recipient_name'] ?? ''),
                    $row['token'],
                    30,
                    $row['institute_name']
                );
                if (!$sent) {
                    $error = 'Email send failed';
                }
            }
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
        }

        if ($sent) {
            $db->prepare(
                "UPDATE email_outbox SET status = 'SENT', token = NULL, sent_at = UTC_TIMESTAMP(6), last_error = NULL
                 WHERE id = ? AND status = 'PENDING'"
            )->execute([$row['id']]);
            $counts['sent']++;
        } elseif ($attempts >= OUTBOX_MAX_ATTEMPTS) {
            $db->prepare(
                "UPDATE email_outbox SET status = 'FAILED', token = NULL, last_error = ?
                 WHERE id = ? AND status = 'PENDING'"
            )->execute([substr((string) $error, 0, 500), $row['id']]);
            $counts['failed']++;
        } else {
            $delaySeconds = min(3600, 60 * (2 ** ($attempts - 1)));
            $db->prepare(
                "UPDATE email_outbox
                 SET last_error = ?, available_at = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL {$delaySeconds} SECOND)
                 WHERE id = ? AND status = 'PENDING'"
            )->execute([substr((string) $error, 0, 500), $row['id']]);
            $counts['retry']++;
        }
    }

    $release = $db->prepare('SELECT RELEASE_LOCK(?)');
    $release->execute(['iti-erp-email-outbox']);
    $release->fetchColumn();

    echo json_encode(['processed' => count($rows)] + $counts, JSON_UNESCAPED_SLASHES), PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Email outbox worker: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
