<?php
declare(strict_types=1);

// Delivers queued email, and SMS and WhatsApp messages, outside the HTTP request.
// Run from cron every minute, for example:
//   * * * * * cd /path/to/backend && php bin/send-email-outbox.php >> /tmp/iti-email-outbox.log 2>&1
// A process-wide named lock keeps overlapping cron runs from sending the same row twice.
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}
require_once __DIR__ . '/../src/Core/bootstrap.php';
require_once __DIR__ . '/../src/Modules/Fees/FeeReminders.php';
require_once __DIR__ . '/../src/Modules/Institute/InstituteMailboxApi.php';
require_once __DIR__ . '/../src/Modules/Institute/MessageSenderApi.php';
require_once __DIR__ . '/../src/Modules/Institute/ReminderMessageApi.php';
require_once __DIR__ . '/../src/Modules/Institute/MessageTypeApi.php';

const OUTBOX_MAX_ATTEMPTS = 5;
/** Seconds of one run for college messages; the rest wait for the next run, so account emails are never held up for long. */
const COLLEGE_SECONDS = 45;

/** An error text that fits the column. A provider may explain itself in Hindi, so it is cut by letters, not bytes. */
$short = static fn(?string $error): string => mb_substr(mb_scrub((string) $error, 'UTF-8'), 0, 500, 'UTF-8');

try {
    $db = Database::connection();
    $lock = $db->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute(['iti-erp-email-outbox']);
    if ((int) $lock->fetchColumn() !== 1) {
        fwrite(STDOUT, "Another outbox worker is running; nothing done.\n");
        exit(0);
    }

    $emailService = EmailService::getInstance();
    // A pending row that outlives its short expiry is cancelled and its token discarded.
    $db->prepare(
        "UPDATE email_outbox SET status = 'CANCELLED', token = NULL, last_error = 'Queued email expired'
         WHERE status = 'PENDING' AND expires_at IS NOT NULL AND expires_at <= UTC_TIMESTAMP(6)"
    )->execute();
    // A college message left in SENDING belongs to a run that stopped halfway. It may have gone out, so it is not sent again.
    $db->prepare(
        "UPDATE email_outbox SET status = 'UNCLEAR', last_error = 'The sending program stopped while sending this message'
         WHERE status = 'SENDING'"
    )->execute();
    // Account emails first. College accounts take turns, 50 messages each at most, so a long queue of one never holds up another.
    // Who goes first changes with each run: accounts that hang cannot use up the time of the others every time.
    $select = $db->prepare(
        "SELECT o.id, o.kind, o.user_id, o.recipient_email, o.recipient_mobile, o.recipient_name, o.institute_name, o.token, o.attempts,
                o.expires_at, o.institute_id, o.student_fee_account_id, o.message_title, o.message_text, o.template_id, o.template_language,
                o.template_values, u.username, i.status AS institute_status
         FROM (SELECT q.*, q.kind LIKE 'FEE_REMINDER%' OR q.kind LIKE 'CUSTOM%' AS college,
                      ROW_NUMBER() OVER (PARTITION BY q.institute_id,
                          CASE WHEN q.kind LIKE '%SMS' THEN 'SMS' WHEN q.kind LIKE '%WHATSAPP' THEN 'WHATSAPP' ELSE 'EMAIL' END ORDER BY q.id) AS turn
               FROM email_outbox q WHERE q.status = 'PENDING' AND q.available_at <= UTC_TIMESTAMP(6)) o
         LEFT JOIN users u ON u.id = o.user_id
         LEFT JOIN institutes i ON i.id = o.institute_id
         WHERE NOT o.college OR o.turn <= 50
         ORDER BY o.college, IF(o.college, o.turn, 0), IF(o.college, RAND(), 0), o.id
         LIMIT 500"
    );
    $select->execute();
    $rows = $select->fetchAll();

    $counts = ['sent' => 0, 'retry' => 0, 'failed' => 0, 'unclear' => 0, 'cancelled' => 0, 'waiting' => 0];
    $cancel = $db->prepare(
        "UPDATE email_outbox SET status = 'CANCELLED', token = NULL, last_error = ?
         WHERE id = ? AND status = 'PENDING'"
    );
    $tokenUsable = $db->prepare(
        "SELECT 1 FROM password_reset_tokens
         WHERE token_hash = UNHEX(?) AND user_id = ? AND token_purpose = ?
           AND consumed_at IS NULL AND invalidated_at IS NULL AND expires_at > UTC_TIMESTAMP(6)"
    );

    $down = []; // college accounts that failed in this run: their other messages wait for the next one
    $startedAt = microtime(true);
    foreach ($rows as $row) {
        try {
            $reminder = null;
            $channel = array_search($row['kind'], FeeReminders::CHANNELS, true);
            $custom = $channel === false; // a notice or other message, unless it is an account email
            if ($custom) $channel = array_search($row['kind'], MessageTypeApi::CHANNELS, true);
            $account = $channel === false ? null : "{$row['institute_id']} {$channel}";
            if ($account !== null && (isset($down[$account]) || microtime(true) - $startedAt > COLLEGE_SECONDS)) {
                $counts['waiting']++;
                continue;
            }
            if ($channel !== false && $row['institute_status'] !== 'ACTIVE') {
                $cancel->execute(['The institute is not active', $row['id']]);
                $counts['cancelled']++;
                continue;
            }
            if ($channel !== false && !$custom) {
                // The amount is read now: a trainee who paid since the reminder was queued gets none.
                $reminder = FeeReminders::stillOwing($db, (int) $row['institute_id'], (int) $row['student_fee_account_id']);
                if ($reminder === null) {
                    $cancel->execute(['Fee was paid or is due later', $row['id']]);
                    $counts['cancelled']++;
                    continue;
                }
            } elseif ($channel === false) {
                $purpose = match ($row['kind']) {
                    'PASSWORD_RESET' => 'PASSWORD_RESET',
                    'PRINCIPAL_INVITATION', 'STUDENT_ACTIVATION' => 'INVITATION',
                    default => null,
                };
                if ($purpose === null || !is_string($row['token']) || $row['token'] === '') {
                    $cancel->execute(['Unsupported or empty outbox payload', $row['id']]);
                    $counts['cancelled']++;
                    continue;
                }
                try {
                    $token = OutboxTokens::decrypt($row['token']);
                } catch (Throwable) {
                    $cancel->execute(['Queued email token is unreadable', $row['id']]);
                    $counts['cancelled']++;
                    continue;
                }
                // Never send a link whose token was superseded, consumed or expired.
                $tokenUsable->execute([hash('sha256', $token), $row['user_id'], $purpose]);
                if (!$tokenUsable->fetchColumn()) {
                    $tokenUsable->closeCursor();
                    $cancel->execute(['Token is no longer valid', $row['id']]);
                    $counts['cancelled']++;
                    continue;
                }
                $tokenUsable->closeCursor();
            }

            // A college message is marked first: if this run stops halfway, the next one must not send it a second time.
            // An account email stays PENDING, because a second copy of it does no harm and a missing one does.
            $claim = $db->prepare("UPDATE email_outbox SET attempts = attempts + 1, status = ?, message_text = COALESCE(?, message_text) WHERE id = ? AND status = 'PENDING'");
            // The history shows what a reminder asked for.
            $asked = $reminder === null ? null : 'Fee due: ₹' . $reminder['balance'] . ($reminder['next_due_date'] === null ? '' : ', due date ' . date('d/m/Y', strtotime($reminder['next_due_date'])));
            $claim->execute([$channel === false ? 'PENDING' : 'SENDING', $asked, $row['id']]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            $attempts = (int) $row['attempts'] + 1;
            $error = null;
            $sent = false;
            $retry = true;
            $unclear = false;
            try {
                // A fee reminder or a notice leaves from the college's own mailbox or number, everything else from the ERP's mailbox.
                $sender = match ($channel) {
                    false => null,
                    'EMAIL' => InstituteMailboxApi::settings($db, (int) $row['institute_id']),
                    default => MessageSenderApi::settings($db, (int) $row['institute_id'], $channel),
                };
                if ($channel !== false && $sender === null) {
                    $error = 'The college ' . $channel . ' is not set up';
                } elseif ($channel === 'SMS' || $channel === 'WHATSAPP') {
                    // A notice carries its own approved text; a reminder uses the one saved with the account.
                    $values = $reminder === null
                        ? json_decode((string) $row['template_values'], true, 2, JSON_THROW_ON_ERROR)
                        : [(string) $row['recipient_name'], (string) $reminder['balance']];
                    if ($reminder === null) $sender = ['template_id' => $row['template_id'], 'template_language' => $row['template_language']] + $sender;
                    ['sent' => $sent, 'retry' => $retry, 'unclear' => $unclear, 'error' => $error] = MessageGateway::send($channel, $sender, $row['recipient_mobile'], $values);
                } elseif ($channel === false && !$emailService->isConfigured()) {
                    $error = 'Email service is not configured';
                } else {
                    $mailer = $channel === false ? $emailService : $emailService->fromMailbox($sender, (string) $row['institute_name']);
                    $sent = match ($row['kind']) {
                        'PASSWORD_RESET' => $emailService->sendPasswordReset(
                            $row['recipient_email'],
                            (string) ($row['recipient_name'] ?? ''),
                            $token,
                            30,
                            $row['institute_name']
                        ),
                        'PRINCIPAL_INVITATION' => $emailService->sendPrincipalInvitation(
                            $row['recipient_email'],
                            (string) ($row['recipient_name'] ?? ''),
                            $token,
                            24
                        ),
                        'STUDENT_ACTIVATION' => $emailService->sendStudentActivation(
                            $row['recipient_email'],
                            (string) ($row['recipient_name'] ?? ''),
                            (string) ($row['username'] ?? ''),
                            $token,
                            24,
                            $row['institute_name']
                        ),
                        'FEE_REMINDER' => $mailer->sendFeeReminder(
                            $row['recipient_email'],
                            (string) ($row['recipient_name'] ?? ''),
                            (string) $reminder['application_number'],
                            (string) $reminder['balance'],
                            $reminder['next_due_date'],
                            ReminderMessageApi::message($db, (int) $row['institute_id']),
                            $row['institute_name']
                        ),
                        'CUSTOM_EMAIL' => $mailer->sendNotice(
                            $row['recipient_email'],
                            (string) ($row['recipient_name'] ?? ''),
                            (string) $row['message_title'],
                            (string) $row['message_text'],
                            $row['institute_name']
                        ),
                        default => false,
                    };
                    if (!$sent) {
                        ['error' => $error, 'retry' => $retry, 'unclear' => $unclear] = $mailer->failure();
                        // A second copy of an account email does no harm, and a missing one does.
                        if ($channel === false) [$retry, $unclear] = [true, false];
                    }
                }
            } catch (Throwable $exception) {
                $error = $exception->getMessage();
            }

            if (!$sent && ($retry || $unclear) && $account !== null) $down[$account] = true;

            if ($sent) {
                $db->prepare(
                    "UPDATE email_outbox SET status = 'SENT', token = NULL, sent_at = UTC_TIMESTAMP(6), last_error = NULL
                     WHERE id = ? AND status IN ('PENDING', 'SENDING')"
                )->execute([$row['id']]);
                $counts['sent']++;
            } elseif ($unclear) {
                $db->prepare("UPDATE email_outbox SET status = 'UNCLEAR', last_error = ? WHERE id = ? AND status = 'SENDING'")
                    ->execute([$short($error), $row['id']]);
                $counts['unclear']++;
            } elseif (!$retry || $attempts >= OUTBOX_MAX_ATTEMPTS) {
                $db->prepare(
                    "UPDATE email_outbox SET status = 'FAILED', token = NULL, last_error = ?
                     WHERE id = ? AND status IN ('PENDING', 'SENDING')"
                )->execute([$short($error), $row['id']]);
                $counts['failed']++;
            } else {
                $delaySeconds = min(3600, 60 * (2 ** ($attempts - 1)));
                $db->prepare(
                    "UPDATE email_outbox
                     SET status = 'PENDING', last_error = ?, available_at = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL {$delaySeconds} SECOND)
                     WHERE id = ? AND status IN ('PENDING', 'SENDING')"
                )->execute([$short($error), $row['id']]);
                $counts['retry']++;
            }
        } catch (Throwable $exception) {
            // One bad row must not hold back the messages behind it. A college message that was already on its way
            // stays in SENDING, and the next run marks it UNCLEAR.
            fwrite(STDERR, "Email outbox row {$row['id']}: " . $exception->getMessage() . PHP_EOL);
            $db->prepare("UPDATE email_outbox SET status = 'FAILED', token = NULL, last_error = ? WHERE id = ? AND status = 'PENDING'")
                ->execute([$short($exception->getMessage()), $row['id']]);
            $counts['failed']++;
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
