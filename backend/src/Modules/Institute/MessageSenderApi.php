<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/InstituteMailboxApi.php';

/** The college's own SMS and WhatsApp accounts, for fee reminders and other messages. Only the Principal sees or sets them. */
final class MessageSenderApi extends ApiModule
{
    /** Languages of a WhatsApp template. */
    public const LANGUAGES = ['en', 'en_US', 'hi'];

    public function messageSenderRoutes(string $method, string $path, ?array $session): bool
    {
        if (!preg_match('#^/api/institutes/([1-9][0-9]*)/message-senders(?:/(sms|whatsapp))?$#', $path, $m)) return false;
        if ($method === 'GET' && !isset($m[2])) $this->senders($session, (int) $m[1]);
        if ($method === 'POST' && isset($m[2])) $this->saveSender($session, (int) $m[1], strtoupper($m[2]));
        return false;
    }

    /** The account with its key, or null when the institute has not set it up. */
    public static function settings(PDO $db, int $instituteId, string $channel): ?array
    {
        $query = $db->prepare('SELECT sender_id, template_id, template_language, secret_cipher FROM institute_message_senders WHERE institute_id = ? AND channel = ?');
        $query->execute([$instituteId, $channel]);
        $row = $query->fetch();
        if (!$row) return null;
        $secret = SenderVault::reveal($row['secret_cipher']);
        unset($row['secret_cipher']);
        return $row + ['secret' => $secret];
    }

    /** Which ways the college has set up. @return array{EMAIL: bool, SMS: bool, WHATSAPP: bool} */
    public static function channels(PDO $db, int $instituteId): array
    {
        $query = $db->prepare('SELECT channel FROM institute_message_senders WHERE institute_id = ?');
        $query->execute([$instituteId]);
        $channels = $query->fetchAll(PDO::FETCH_COLUMN);
        return ['EMAIL' => InstituteMailboxApi::exists($db, $instituteId), 'SMS' => in_array('SMS', $channels, true), 'WHATSAPP' => in_array('WHATSAPP', $channels, true)];
    }

    /**
     * Stops a send that would pass the college's daily limit of SMS or WhatsApp messages; each one costs money. Call it
     * inside the transaction that queues the messages, with the institute row locked. A refused or cancelled message does not count.
     */
    public static function requireLeft(PDO $db, int $instituteId, string $channel, int $wanted): void
    {
        if ($channel === 'EMAIL') return;
        $limit = (int) ApiConfig::get("{$channel}_DAILY_LIMIT", '500');
        $dayStart = (new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $query = $db->prepare(
            "SELECT COUNT(*) FROM email_outbox
             WHERE institute_id = ? AND kind IN (?, ?) AND status NOT IN ('FAILED', 'CANCELLED') AND created_at >= ?"
        );
        $query->execute([$instituteId, "FEE_REMINDER_{$channel}", "CUSTOM_{$channel}", $dayStart]);
        $left = max(0, $limit - (int) $query->fetchColumn());
        if ($wanted <= $left) return;
        $db->rollBack();
        $label = $channel === 'SMS' ? 'SMS' : 'WhatsApp messages';
        ApiResponse::error('MESSAGE_DAILY_LIMIT', "Nothing was sent: this needs {$wanted} {$label}, and only {$left} of today's {$limit} are left. Send again tomorrow, or to a smaller group.", 409);
    }

    private function senders(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'users.manage');
        $this->respond($instituteId);
    }

    private function respond(int $instituteId): never
    {
        $query = $this->db->prepare('SELECT channel, sender_id, template_id, template_language, updated_at FROM institute_message_senders WHERE institute_id = ?');
        $query->execute([$instituteId]);
        ApiResponse::json(['data' => ['SMS' => null, 'WHATSAPP' => null, ...array_column($query->fetchAll(), null, 'channel')]]);
    }

    /** Sends a test message to `test_mobile` and saves the account only when the service accepted it. */
    private function saveSender(array $session, int $instituteId, string $channel): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'users.manage');
        $this->security->requireStepUp($session);
        $body = $this->validatedBody();
        $sms = $channel === 'SMS';
        ApiValidator::requireValid($body, [
            'sender_id' => ['required' => true, 'type' => 'string', 'pattern' => $sms ? '/\A[A-Za-z0-9]{3,6}\z/' : '/\A[0-9]{5,30}\z/', 'label' => $sms ? 'Sender ID' : 'Phone number ID'],
            'template_id' => ['required' => true, 'type' => 'string', 'pattern' => $sms ? '/\A[0-9]{1,30}\z/' : '/\A[a-z0-9_]{1,512}\z/', 'label' => $sms ? 'Message ID' : 'Template name'],
            // A header value: no spaces or line breaks.
            'secret' => ['required' => true, 'type' => 'string', 'max' => 1000, 'pattern' => '/\A[\x21-\x7E]+\z/', 'label' => $sms ? 'API key' : 'Access token'],
            'test_mobile' => ['required' => true, 'type' => 'string', 'pattern' => '/\A[6-9][0-9]{9}\z/', 'label' => 'Test mobile number'],
        ] + ($sms ? [] : [
            'template_language' => ['required' => true, 'type' => 'string', 'values' => self::LANGUAGES, 'label' => 'Template language'],
        ]));
        $sender = [
            'sender_id' => $body['sender_id'],
            'template_id' => $body['template_id'],
            'template_language' => $sms ? null : $body['template_language'],
            'secret' => $body['secret'],
        ];
        $test = MessageGateway::send($channel, $sender, $body['test_mobile'], ['Test', '1.00']);
        if (!$test['sent']) {
            ApiResponse::error('MESSAGE_TEST_FAILED', 'The test message was not accepted, so nothing was saved. The service said: ' . $test['error'], 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'INSERT INTO institute_message_senders (institute_id, channel, sender_id, template_id, template_language, secret_cipher, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE sender_id = VALUES(sender_id), template_id = VALUES(template_id),
                    template_language = VALUES(template_language), secret_cipher = VALUES(secret_cipher), updated_by = VALUES(updated_by)'
            )->execute([$instituteId, $channel, $sender['sender_id'], $sender['template_id'], $sender['template_language'], SenderVault::protect($sender['secret']), $session['user_id']]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'MESSAGE_SENDER_SAVED', 'SUCCESS');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        $this->respond($instituteId);
    }
}
