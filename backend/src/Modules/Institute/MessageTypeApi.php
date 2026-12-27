<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/MessageSenderApi.php';

/**
 * Messages other than fee reminders, such as a notice or an invitation, by the college's email, SMS or WhatsApp.
 * An email can carry any text. An SMS or WhatsApp message can only carry one approved beforehand (DLT, Meta), so the
 * Principal saves each text as a type, with its approvals; staff choose one, fill its blanks and send it.
 */
final class MessageTypeApi extends ApiModule
{
    /** Ways to send, each with its kind in email_outbox. */
    public const CHANNELS = ['EMAIL' => 'CUSTOM_EMAIL', 'SMS' => 'CUSTOM_SMS', 'WHATSAPP' => 'CUSTOM_WHATSAPP'];
    private const LABELS = ['EMAIL' => 'email', 'SMS' => 'SMS', 'WHATSAPP' => 'WhatsApp'];
    /** A blank in a saved text: {#var#}, or a tagged one such as {#numeric#}. */
    private const BLANK = '/\{#[a-z]+#\}/i';
    private const MAX_BLANKS = 5;
    /** Letters in one blank: DLT allows 30. */
    private const MAX_VALUE = ['EMAIL' => 500, 'SMS' => 30, 'WHATSAPP' => 500];
    /** Meta allows 1024 letters in all; the rest is room for a long name. */
    private const MAX_WHATSAPP = 850;
    /** Becomes the name of each trainee. */
    private const NAME = '{name}';

    public function messageTypeRoutes(string $method, string $path, ?array $session): bool
    {
        if (!preg_match('#^/api/institutes/([1-9][0-9]*)/message-types(?:/(trainees|send|[1-9][0-9]*)(/delete)?)?$#', $path, $m)) return false;
        $instituteId = (int) $m[1];
        $action = $m[2] ?? '';
        if ($method === 'GET' && $action === '') $this->types($session, $instituteId);
        if ($method === 'GET' && $action === 'trainees') $this->trainees($session, $instituteId);
        if ($method !== 'POST') return false;
        if (isset($m[3])) {
            if (!ctype_digit($action)) return false;
            $this->delete($session, $instituteId, (int) $action);
        }
        if ($action === 'send') $this->send($session, $instituteId);
        if ($action !== 'trainees') $this->save($session, $instituteId, $action === '' ? null : (int) $action);
        return false;
    }

    private function types(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'admission.view');
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');
        $this->respond($instituteId);
    }

    private function respond(int $instituteId): never
    {
        $query = $this->db->prepare('SELECT id, title, message, sms_template_id, whatsapp_template, whatsapp_language FROM institute_message_types WHERE institute_id = ? ORDER BY title');
        $query->execute([$instituteId]);
        ApiResponse::json(['data' => $query->fetchAll(), 'channels' => MessageSenderApi::channels($this->db, $instituteId)]);
    }

    private function trainees(array $session, int $instituteId): never
    {
        // This directory exposes trainee names and contact details, so operation authority alone is not enough.
        $this->authorizeInstitute($session, $instituteId, 'admission.view');
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');
        ApiResponse::json(['data' => $this->current($instituteId)]);
    }

    /** Trainees whose enrollment is running, with the session and trade they are in. @return list<array<string, mixed>> */
    private function current(int $instituteId): array
    {
        $query = $this->db->prepare(
            "SELECT e.id AS enrollment_id, st.full_name, st.mobile_number, NULLIF(TRIM(st.email), '') AS email, ad.application_number, b.batch_code,
                    ses.id AS academic_session_id, ses.session_year, t.id AS cts_trade_id, t.trade_name
             FROM enrollments e
             JOIN students st ON st.id = e.student_id AND st.institute_id = e.institute_id
             JOIN admissions ad ON ad.id = e.admission_id AND ad.institute_id = e.institute_id
             JOIN batches b ON b.id = ad.batch_id AND b.institute_id = ad.institute_id
             JOIN academic_intakes ai ON ai.id = b.academic_intake_id
             JOIN academic_sessions ses ON ses.id = ai.academic_session_id
             JOIN itsu_register ir ON ir.id = b.itsu_register_id AND ir.institute_id = b.institute_id
             JOIN trade_units tu ON tu.id = ir.trade_unit_id AND tu.institute_id = ir.institute_id
             JOIN cts_trades t ON t.id = tu.cts_trade_id
             WHERE e.institute_id = ? AND e.status IN ('PROVISIONAL', 'ACTIVE')
             ORDER BY st.full_name, e.id"
        );
        $query->execute([$instituteId]);
        return $query->fetchAll();
    }

    /** Saves a type. A test message must be accepted first by SMS and WhatsApp, each when it is approved and its account is set up. */
    private function save(array $session, int $instituteId, ?int $typeId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'users.manage');
        $body = $this->validatedBody();
        $sms = trim((string) ($body['sms_template_id'] ?? '')) !== '' ? $body['sms_template_id'] : null;
        $whatsapp = trim((string) ($body['whatsapp_template'] ?? '')) !== '' ? $body['whatsapp_template'] : null;
        $tests = array_filter([
            'SMS' => $sms === null ? null : MessageSenderApi::settings($this->db, $instituteId, 'SMS'),
            'WHATSAPP' => $whatsapp === null ? null : MessageSenderApi::settings($this->db, $instituteId, 'WHATSAPP'),
        ]);
        ApiValidator::requireValid($body, [
            'title' => ['required' => true, 'type' => 'string', 'max' => 60, 'label' => 'Title'],
            'message' => ['required' => true, 'type' => 'string', 'max' => 1000, 'label' => 'Message'],
            'sms_template_id' => ['type' => 'string', 'pattern' => '/\A[0-9]{1,30}\z/', 'label' => 'SMS message ID'],
            'whatsapp_template' => ['type' => 'string', 'pattern' => '/\A[a-z0-9_]{1,512}\z/', 'label' => 'WhatsApp template name'],
            'whatsapp_language' => ['required' => $whatsapp !== null, 'type' => 'string', 'values' => MessageSenderApi::LANGUAGES, 'label' => 'WhatsApp template language'],
            'test_mobile' => ['required' => $tests !== [], 'type' => 'string', 'pattern' => '/\A[6-9][0-9]{9}\z/', 'label' => 'Test mobile number'],
        ]);
        $title = trim($body['title']);
        $message = trim(str_replace("\r\n", "\n", $body['message']));
        $language = $whatsapp === null ? null : $body['whatsapp_language'];
        $blanks = preg_match_all(self::BLANK, $message);
        if ($blanks > self::MAX_BLANKS) {
            ApiResponse::error('VALIDATION_FAILED', 'The message can have at most ' . self::MAX_BLANKS . ' blanks.', 422);
        }
        if ($typeId !== null) $this->type($instituteId, $typeId);
        $same = $this->db->prepare('SELECT 1 FROM institute_message_types WHERE institute_id = ? AND title = ? AND id <> ?');
        $same->execute([$instituteId, $title, $typeId ?? 0]);
        if ($same->fetchColumn()) ApiResponse::error('MESSAGE_TYPE_EXISTS', 'A message type with this title already exists.', 409);
        foreach ($tests as $channel => $sender) {
            $template = $channel === 'SMS' ? ['template_id' => $sms] : ['template_id' => $whatsapp, 'template_language' => $language];
            // "1" is accepted by a numeric blank as well as by a text one.
            $test = MessageGateway::send($channel, $template + $sender, $body['test_mobile'], array_fill(0, $blanks, '1'));
            if (!$test['sent']) {
                ApiResponse::error('MESSAGE_TEST_FAILED', 'The test ' . self::LABELS[$channel] . ' was not accepted, so nothing was saved. The service said: ' . $test['error'], 422);
            }
        }
        $values = [$title, $message, $sms, $whatsapp, $language, $session['user_id'], $instituteId];
        $this->change($session, $instituteId, 'MESSAGE_TYPE_SAVED', $typeId === null
            ? ['INSERT INTO institute_message_types (title, message, sms_template_id, whatsapp_template, whatsapp_language, updated_by, institute_id) VALUES (?, ?, ?, ?, ?, ?, ?)', $values]
            : ['UPDATE institute_message_types SET title = ?, message = ?, sms_template_id = ?, whatsapp_template = ?, whatsapp_language = ?, updated_by = ? WHERE institute_id = ? AND id = ?', [...$values, $typeId]]);
    }

    private function delete(array $session, int $instituteId, int $typeId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'users.manage');
        $this->type($instituteId, $typeId);
        // Messages already queued keep their own copy of the text and its approval.
        $this->change($session, $instituteId, 'MESSAGE_TYPE_DELETED', ['DELETE FROM institute_message_types WHERE institute_id = ? AND id = ?', [$instituteId, $typeId]]);
    }

    /** @param array{0: string, 1: list<mixed>} $statement */
    private function change(array $session, int $instituteId, string $event, array $statement): never
    {
        $this->db->beginTransaction();
        try {
            $this->db->prepare($statement[0])->execute($statement[1]);
            $this->audit((int) $session['user_id'], null, $instituteId, $event, 'SUCCESS');
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
        $this->respond($instituteId);
    }

    private function type(int $instituteId, int $typeId): array
    {
        $query = $this->db->prepare('SELECT title, message, sms_template_id, whatsapp_template, whatsapp_language FROM institute_message_types WHERE institute_id = ? AND id = ?');
        $query->execute([$instituteId, $typeId]);
        return $query->fetch() ?: ApiResponse::error('MESSAGE_TYPE_NOT_FOUND', 'This message type does not exist any more.', 404);
    }

    /**
     * Queues a message by `channel` to `enrollment_id`, or to one session and one trade: the type `type_id` with its
     * `blanks` filled, or by email also a free `message` with its `subject`.
     */
    private function send(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');
        $body = $this->validatedBody();
        $target = array_key_exists('enrollment_id', $body) ? ['enrollment_id'] : ['academic_session_id', 'cts_trade_id'];
        $saved = array_key_exists('type_id', $body);
        $id = ['required' => true, 'type' => 'integer', 'min' => 1];
        ApiValidator::requireValid($body, [
            'channel' => ['required' => true, 'type' => 'string', 'values' => array_keys(self::CHANNELS), 'label' => 'Way to send'],
            'enrollment_id' => ['required' => $target === ['enrollment_id']] + $id + ['label' => 'Trainee'],
            'academic_session_id' => ['required' => $target !== ['enrollment_id']] + $id + ['label' => 'Session'],
            'cts_trade_id' => ['required' => $target !== ['enrollment_id']] + $id + ['label' => 'Trade'],
        ] + ($saved ? [
            'type_id' => $id + ['label' => 'Message type'],
            'blanks' => ['required' => true, 'type' => 'array', 'label' => 'Blanks'],
        ] : [
            'subject' => ['required' => true, 'type' => 'string', 'max' => 100, 'pattern' => '/\A[^\r\n]+\z/u', 'label' => 'Subject'],
            'message' => ['required' => true, 'type' => 'string', 'max' => 3000, 'label' => 'Message'],
        ]));
        $channel = $body['channel'];
        if ($target !== ['enrollment_id']) $this->authorizeInstitute($session, $instituteId, 'messages.bulk');
        if (!$saved && $channel !== 'EMAIL') {
            ApiResponse::error('MESSAGE_NOT_APPROVED', 'Your own text can go from the college only by email. SMS and WhatsApp need a saved, approved message.', 422);
        }
        $type = $saved ? $this->type($instituteId, (int) $body['type_id']) : ['title' => trim($body['subject']), 'message' => trim(str_replace("\r\n", "\n", $body['message']))];
        [$template, $language] = match ($channel) {
            'EMAIL' => [null, null],
            'SMS' => [$type['sms_template_id'], null],
            'WHATSAPP' => [$type['whatsapp_template'], $type['whatsapp_language']],
        };
        if ($channel !== 'EMAIL' && $template === null) {
            ApiResponse::error('MESSAGE_NOT_APPROVED', 'This message has no ' . self::LABELS[$channel] . ' approval saved. The Principal adds it in Send message → Settings.', 422);
        }
        $values = $saved ? $this->filledBlanks($body['blanks'], $type['message'], $channel) : [];
        if (!MessageSenderApi::channels($this->db, $instituteId)[$channel]) {
            ApiResponse::error('REMINDER_CHANNEL_NOT_SET_UP', 'The college ' . self::LABELS[$channel] . ' is not set up, so nothing was sent. The Principal adds it in Send message → Settings.', 422);
        }

        $dayStart = (new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $recipient = $channel === 'EMAIL' ? 'recipient_email' : 'recipient_mobile';
        $repeated = 0;
        $withoutEmail = 0;
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            // Two people pressing Send together must not queue the same message twice.
            $institute = $pdo->prepare('SELECT official_name FROM institutes WHERE id = ? FOR UPDATE');
            $institute->execute([$instituteId]);
            $instituteName = (string) $institute->fetchColumn();
            // Two trainees may share a number or an email; a message without a name in it then goes there once.
            $already = $pdo->prepare(
                "SELECT 1 FROM email_outbox
                 WHERE institute_id = ? AND student_fee_account_id IS NULL AND kind = ? AND created_at >= ? AND status NOT IN ('FAILED', 'CANCELLED')
                   AND {$recipient} = ? AND BINARY message_title = ? AND BINARY message_text = ? LIMIT 1"
            );
            $queue = $pdo->prepare(
                "INSERT INTO email_outbox (kind, institute_id, {$recipient}, recipient_name, institute_name, message_title, message_text,
                    template_id, template_language, template_values, queued_by, expires_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6) + INTERVAL 24 HOUR)"
            );
            $messages = [];
            foreach ($this->current($instituteId) as $row) {
                foreach ($target as $key) if ((int) $row[$key] !== (int) $body[$key]) continue 2;
                $to = $channel === 'EMAIL' ? $row['email'] : $row['mobile_number'];
                if ($to === null) {
                    $withoutEmail++;
                    continue;
                }
                $own = array_map(static fn(string $value): string => $value === self::NAME ? $row['full_name'] : $value, $values);
                $text = $saved ? self::fill($type['message'], $own) : str_replace(self::NAME, $row['full_name'], $type['message']);
                $already->execute([$instituteId, self::CHANNELS[$channel], $dayStart, $to, $type['title'], $text]);
                $sentToday = (bool) $already->fetchColumn();
                $already->closeCursor();
                if ($sentToday || isset($messages["{$to}\n{$text}"])) {
                    $repeated++;
                    continue;
                }
                $messages["{$to}\n{$text}"] = [
                    self::CHANNELS[$channel], $instituteId, $to, $row['full_name'], $instituteName, $type['title'], $text,
                    $template, $language, $channel === 'EMAIL' ? null : json_encode($own, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $session['user_id'],
                ];
            }
            $queued = count($messages);
            MessageSenderApi::requireLeft($pdo, $instituteId, $channel, $queued);
            foreach ($messages as $message) $queue->execute($message);
            if ($queued > 0) $this->audit((int) $session['user_id'], null, $instituteId, 'MESSAGES_QUEUED', 'SUCCESS', $saved ? 'message_type' : null, $saved ? (int) $body['type_id'] : null);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['queued' => $queued, 'repeated' => $repeated, 'without_email' => $withoutEmail]);
    }

    /** The blanks as typed, checked against the message and the way it is sent. @return list<string> */
    private function filledBlanks(array $blanks, string $message, string $channel): array
    {
        $values = array_map(static fn(mixed $value): string => is_string($value) ? trim($value) : '', $blanks);
        if (count($values) !== preg_match_all(self::BLANK, $message)) {
            ApiResponse::error('VALIDATION_FAILED', 'Fill in every blank of the message.', 422);
        }
        $max = self::MAX_VALUE[$channel];
        foreach ($values as $value) {
            // Fast2SMS separates the blanks with "|".
            if (preg_match('/\A[^\r\n]{1,' . $max . '}\z/u', $value) !== 1 || ($channel === 'SMS' && str_contains($value, '|'))) {
                ApiResponse::error('VALIDATION_FAILED', "By " . self::LABELS[$channel] . " each blank needs 1 to {$max} characters, on one line" . ($channel === 'SMS' ? ' and without "|".' : '.'), 422);
            }
        }
        if ($channel === 'WHATSAPP' && preg_match_all('/./us', self::fill($message, $values)) > self::MAX_WHATSAPP) {
            ApiResponse::error('VALIDATION_FAILED', 'The message is too long for WhatsApp: at most ' . self::MAX_WHATSAPP . ' characters.', 422);
        }
        return $values;
    }

    /** @param list<string> $values */
    private static function fill(string $message, array $values): string
    {
        return preg_replace_callback(self::BLANK, static function () use (&$values): string { return (string) array_shift($values); }, $message);
    }
}
