<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/MessageSenderApi.php';

/**
 * SMS other than fee reminders, such as a notice or an invitation. A college SMS can only carry a text approved on
 * DLT, so the Principal saves each approved text as a type; staff choose one, fill its blanks and send it.
 */
final class SmsTypeApi extends ApiModule
{
    /** Kind of these messages in email_outbox. */
    public const KIND = 'CUSTOM_SMS';
    /** A blank in an approved text: {#var#}, or a tagged one such as {#numeric#}. */
    private const BLANK = '/\{#[a-z]+#\}/i';
    private const MAX_BLANKS = 5;
    /** Typed into a blank, it becomes the name of each trainee. */
    private const NAME = '{name}';

    public function smsTypeRoutes(string $method, string $path, ?array $session): bool
    {
        if (!preg_match('#^/api/institutes/([1-9][0-9]*)/sms-types(?:/(trainees|send|[1-9][0-9]*)(/delete)?)?$#', $path, $m)) return false;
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
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');
        $this->respond($instituteId);
    }

    private function respond(int $instituteId): never
    {
        $query = $this->db->prepare('SELECT id, title, template_id, message FROM institute_sms_types WHERE institute_id = ? ORDER BY title');
        $query->execute([$instituteId]);
        ApiResponse::json(['data' => $query->fetchAll(), 'ready' => MessageSenderApi::ready($this->db, $instituteId)['SMS']]);
    }

    private function trainees(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');
        ApiResponse::json(['data' => $this->current($instituteId)]);
    }

    /** Trainees whose enrollment is running, with the session and trade they are in. @return list<array<string, mixed>> */
    private function current(int $instituteId): array
    {
        $query = $this->db->prepare(
            "SELECT e.id AS enrollment_id, st.full_name, st.mobile_number, ad.application_number, b.batch_code,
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

    /** Saves a type. When the college SMS account is set up, a test SMS must be accepted first. */
    private function save(array $session, int $instituteId, ?int $typeId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'users.manage');
        $body = $this->validatedBody();
        $sender = MessageSenderApi::settings($this->db, $instituteId, 'SMS');
        ApiValidator::requireValid($body, [
            'title' => ['required' => true, 'type' => 'string', 'max' => 60, 'label' => 'Title'],
            'template_id' => ['required' => true, 'type' => 'string', 'pattern' => '/\A[0-9]{1,30}\z/', 'label' => 'Message ID'],
            'message' => ['required' => true, 'type' => 'string', 'max' => 1000, 'label' => 'Message'],
            'test_mobile' => ['required' => $sender !== null, 'type' => 'string', 'pattern' => '/\A[6-9][0-9]{9}\z/', 'label' => 'Test mobile number'],
        ]);
        $title = trim($body['title']);
        $message = trim(str_replace("\r\n", "\n", $body['message']));
        $blanks = preg_match_all(self::BLANK, $message);
        if ($blanks > self::MAX_BLANKS) {
            ApiResponse::error('VALIDATION_FAILED', 'The message can have at most ' . self::MAX_BLANKS . ' blanks.', 422);
        }
        if ($typeId !== null) $this->type($instituteId, $typeId);
        $same = $this->db->prepare('SELECT 1 FROM institute_sms_types WHERE institute_id = ? AND title = ? AND id <> ?');
        $same->execute([$instituteId, $title, $typeId ?? 0]);
        if ($same->fetchColumn()) ApiResponse::error('SMS_TYPE_EXISTS', 'An SMS type with this title already exists.', 409);
        if ($sender !== null) {
            // "1" is accepted by a numeric blank as well as by a text one.
            $test = MessageGateway::send('SMS', ['template_id' => $body['template_id']] + $sender, $body['test_mobile'], array_fill(0, $blanks, '1'));
            if (!$test['sent']) {
                ApiResponse::error('MESSAGE_TEST_FAILED', 'The test message was not accepted, so nothing was saved. The service said: ' . $test['error'], 422);
            }
        }
        $values = [$title, $body['template_id'], $message, $session['user_id'], $instituteId];
        $this->change($session, $instituteId, 'SMS_TYPE_SAVED', $typeId === null
            ? ['INSERT INTO institute_sms_types (title, template_id, message, updated_by, institute_id) VALUES (?, ?, ?, ?, ?)', $values]
            : ['UPDATE institute_sms_types SET title = ?, template_id = ?, message = ?, updated_by = ? WHERE institute_id = ? AND id = ?', [...$values, $typeId]]);
    }

    private function delete(array $session, int $instituteId, int $typeId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'users.manage');
        $this->type($instituteId, $typeId);
        // Messages already queued keep their own copy of the message ID.
        $this->change($session, $instituteId, 'SMS_TYPE_DELETED', ['DELETE FROM institute_sms_types WHERE institute_id = ? AND id = ?', [$instituteId, $typeId]]);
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
        $query = $this->db->prepare('SELECT title, template_id, message FROM institute_sms_types WHERE institute_id = ? AND id = ?');
        $query->execute([$instituteId, $typeId]);
        return $query->fetch() ?: ApiResponse::error('SMS_TYPE_NOT_FOUND', 'This SMS type does not exist any more.', 404);
    }

    /** Queues an SMS of `type_id` with its blanks filled, to `enrollment_id` or to one session and one trade. */
    private function send(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');
        $body = $this->validatedBody();
        $target = array_key_exists('enrollment_id', $body) ? ['enrollment_id'] : ['academic_session_id', 'cts_trade_id'];
        $id = ['required' => true, 'type' => 'integer', 'min' => 1];
        ApiValidator::requireValid($body, [
            'type_id' => $id + ['label' => 'SMS type'],
            'sms_values' => ['required' => true, 'type' => 'array', 'label' => 'Blanks'],
            'enrollment_id' => ['required' => $target === ['enrollment_id']] + $id + ['label' => 'Trainee'],
            'academic_session_id' => ['required' => $target !== ['enrollment_id']] + $id + ['label' => 'Session'],
            'cts_trade_id' => ['required' => $target !== ['enrollment_id']] + $id + ['label' => 'Trade'],
        ]);
        if ($target !== ['enrollment_id']) $this->authorizeInstitute($session, $instituteId, 'messages.bulk');
        $type = $this->type($instituteId, (int) $body['type_id']);
        $values = array_map(static fn(mixed $value): string => is_string($value) ? trim($value) : '', $body['sms_values']);
        if (count($values) !== preg_match_all(self::BLANK, $type['message'])) {
            ApiResponse::error('VALIDATION_FAILED', 'Fill in every blank of the message.', 422);
        }
        foreach ($values as $value) {
            // DLT allows 30 characters in a blank; Fast2SMS separates the blanks with "|".
            if (preg_match('/\A[^|\r\n]{1,30}\z/u', $value) !== 1) {
                ApiResponse::error('VALIDATION_FAILED', 'Each blank needs 1 to 30 characters, on one line and without "|".', 422);
            }
        }
        if (!MessageSenderApi::ready($this->db, $instituteId)['SMS']) {
            ApiResponse::error('REMINDER_CHANNEL_NOT_SET_UP', 'The college SMS is not set up, so nothing was sent. The Principal adds it on the Institute profile page.', 422);
        }

        $dayStart = (new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $repeated = 0;
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            // Two people pressing Send together must not queue the same SMS twice.
            $institute = $pdo->prepare('SELECT official_name FROM institutes WHERE id = ? FOR UPDATE');
            $institute->execute([$instituteId]);
            $instituteName = (string) $institute->fetchColumn();
            $already = $pdo->prepare(
                "SELECT 1 FROM email_outbox
                 WHERE institute_id = ? AND student_fee_account_id IS NULL AND kind = ? AND created_at >= ? AND status NOT IN ('FAILED', 'CANCELLED')
                   AND recipient_mobile = ? AND sms_template_id = ? AND BINARY sms_values = ? LIMIT 1"
            );
            $queue = $pdo->prepare(
                'INSERT INTO email_outbox (kind, institute_id, recipient_mobile, recipient_name, institute_name, sms_title, sms_template_id, sms_values, queued_by, expires_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6) + INTERVAL 24 HOUR)'
            );
            $messages = [];
            foreach ($this->current($instituteId) as $row) {
                foreach ($target as $key) if ((int) $row[$key] !== (int) $body[$key]) continue 2;
                $filled = json_encode(
                    array_map(static fn(string $value): string => $value === self::NAME ? $row['full_name'] : $value, $values),
                    JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
                );
                $already->execute([$instituteId, self::KIND, $dayStart, $row['mobile_number'], $type['template_id'], $filled]);
                if ($already->fetchColumn()) {
                    $already->closeCursor();
                    $repeated++;
                    continue;
                }
                $messages[] = [self::KIND, $instituteId, $row['mobile_number'], $row['full_name'], $instituteName, $type['title'], $type['template_id'], $filled, $session['user_id']];
            }
            $queued = count($messages);
            MessageSenderApi::requireSmsLeft($pdo, $instituteId, $queued);
            foreach ($messages as $message) $queue->execute($message);
            if ($queued > 0) $this->audit((int) $session['user_id'], null, $instituteId, 'SMS_QUEUED', 'SUCCESS', 'sms_type', (int) $body['type_id']);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['queued' => $queued, 'repeated' => $repeated]);
    }
}
