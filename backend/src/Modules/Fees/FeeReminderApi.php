<?php
declare(strict_types=1);

require_once __DIR__ . '/FeeReminders.php';
require_once __DIR__ . '/../Institute/InstituteMailboxApi.php';
require_once __DIR__ . '/../Institute/MessageSenderApi.php';
require_once __DIR__ . '/../Institute/ReminderMessageApi.php';

final class FeeReminderApi extends ApiModule
{
    public function feeReminderRoutes(string $method, string $path, ?array $session): bool
    {
        if (!preg_match('#^/api/institutes/([1-9][0-9]*)/fee-reminders(/send)?$#', $path, $m)) return false;
        $send = isset($m[2]);
        if ($method !== ($send ? 'POST' : 'GET')) return false;
        $send ? $this->send($session, (int) $m[1]) : $this->preview($session, (int) $m[1]);
    }

    /** Everyone who owes fees, with who would get a reminder now and why the others would not. */
    private function preview(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'fees.manage');
        ApiResponse::json([
            'data' => FeeReminders::owing($this->db, $instituteId),
            'channels' => $this->channels($instituteId),
            'message' => ReminderMessageApi::message($this->db, $instituteId),
        ]);
    }

    /** Which channels the college has set up. @return array{EMAIL: bool, SMS: bool, WHATSAPP: bool} */
    private function channels(int $instituteId): array
    {
        return ['EMAIL' => InstituteMailboxApi::exists($this->db, $instituteId), ...MessageSenderApi::ready($this->db, $instituteId)];
    }

    /**
     * Queues a reminder by `channel` (EMAIL, SMS or WHATSAPP) to the trainee of `account_id`, or to everyone of one
     * session and one trade who should get it.
     */
    private function send(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.manage');
        $body = $this->validatedBody();
        $channel = $body['channel'] ?? null;
        if (!is_string($channel) || !isset(FeeReminders::CHANNELS[$channel])) {
            ApiResponse::error('VALIDATION_FAILED', 'Choose Email, SMS or WhatsApp.', 422);
        }
        $id = static fn(string $key): int|false => filter_var($body[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $accountId = $sessionId = $tradeId = null;
        if (array_key_exists('account_id', $body)) {
            $accountId = $id('account_id');
            if ($accountId === false) ApiResponse::error('VALIDATION_FAILED', 'Choose the fee account to remind.', 422);
        } else {
            [$sessionId, $tradeId] = [$id('academic_session_id'), $id('cts_trade_id')];
            if ($sessionId === false || $tradeId === false) {
                ApiResponse::error('VALIDATION_FAILED', 'Choose the session and the trade to remind.', 422);
            }
        }
        if ($accountId === null) $this->authorizeInstitute($session, $instituteId, 'messages.bulk');
        if (!$this->channels($instituteId)[$channel]) {
            $label = ['EMAIL' => 'email', 'SMS' => 'SMS', 'WHATSAPP' => 'WhatsApp'][$channel];
            ApiResponse::error('REMINDER_CHANNEL_NOT_SET_UP', "The college {$label} is not set up, so no reminder was sent. The Principal adds it on the Institute profile page.", 422);
        }
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            // Two people pressing Send together must not queue the same reminder twice.
            $institute = $pdo->prepare('SELECT official_name FROM institutes WHERE id = ? FOR UPDATE');
            $institute->execute([$instituteId]);
            $instituteName = (string) $institute->fetchColumn();
            // A reminder that could not be delivered within a day is dropped; the next send starts afresh.
            $queue = $pdo->prepare(
                "INSERT INTO email_outbox (kind, institute_id, student_fee_account_id, recipient_email, recipient_mobile, recipient_name, institute_name, queued_by, expires_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6) + INTERVAL 24 HOUR)"
            );
            $rows = array_filter(FeeReminders::owing($pdo, $instituteId, $accountId), static fn(array $row): bool =>
                in_array($row['states'][$channel], FeeReminders::CAN_SEND, true)
                && ($accountId !== null || ((int) $row['academic_session_id'] === $sessionId && (int) $row['cts_trade_id'] === $tradeId)));
            $queued = count($rows);
            if ($channel === 'SMS') MessageSenderApi::requireSmsLeft($pdo, $instituteId, $queued);
            foreach ($rows as $row) {
                $queue->execute([
                    FeeReminders::CHANNELS[$channel], $instituteId, $row['id'],
                    $channel === 'EMAIL' ? $row['email'] : null, $channel === 'EMAIL' ? null : $row['mobile_number'],
                    $row['full_name'], $instituteName, $session['user_id'],
                ]);
            }
            if ($accountId !== null && $queued === 0) {
                $pdo->rollBack();
                ApiResponse::error('FEE_REMINDER_NOT_NEEDED', 'This trainee cannot get this reminder now: the fee is paid or due later, there is no email, or one is waiting or was already sent today.', 409);
            }
            // One entry for the send; email_outbox keeps each trainee's reminder.
            if ($queued > 0) $this->audit((int) $session['user_id'], null, $instituteId, 'FEE_REMINDERS_QUEUED', 'SUCCESS', $accountId === null ? null : 'fee_account', $accountId);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['queued' => $queued]);
    }
}
