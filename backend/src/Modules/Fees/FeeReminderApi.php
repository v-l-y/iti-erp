<?php
declare(strict_types=1);

require_once __DIR__ . '/FeeReminders.php';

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
            'email_ready' => EmailService::getInstance()->isConfigured(),
        ]);
    }

    /** Emails the trainees of one trade and session who should get a reminder, or only the trainee of `account_id`. */
    private function send(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.manage');
        if (!EmailService::getInstance()->isConfigured()) {
            ApiResponse::error('EMAIL_NOT_SENT', 'Email sending is not set up on the server, so no reminder was sent.', 422);
        }
        $body = $this->validatedBody();
        $id = static fn(string $key): int|false => filter_var($body[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $accountId = $tradeId = $sessionId = null;
        if (array_key_exists('account_id', $body)) {
            $accountId = $id('account_id');
            if ($accountId === false) ApiResponse::error('VALIDATION_FAILED', 'Choose the fee account to remind.', 422);
        } else {
            // There is no "everyone" send: a bulk reminder always names its trade and session.
            $tradeId = $id('trade_id');
            $sessionId = $id('session_id');
            if ($tradeId === false || $sessionId === false) ApiResponse::error('VALIDATION_FAILED', 'Choose the trade and the session to remind.', 422);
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
                "INSERT INTO email_outbox (kind, institute_id, student_fee_account_id, recipient_email, recipient_name, institute_name, expires_at)
                 VALUES ('FEE_REMINDER', ?, ?, ?, ?, ?, UTC_TIMESTAMP(6) + INTERVAL 24 HOUR)"
            );
            $queued = 0;
            foreach (FeeReminders::owing($pdo, $instituteId, $accountId) as $row) {
                if ($row['state'] !== FeeReminders::READY) continue;
                if ($accountId === null && ((int) $row['trade_id'] !== $tradeId || (int) $row['session_id'] !== $sessionId)) continue;
                $queue->execute([$instituteId, $row['id'], $row['email'], $row['full_name'], $instituteName]);
                $queued++;
            }
            if ($accountId !== null && $queued === 0) {
                $pdo->rollBack();
                ApiResponse::error('FEE_REMINDER_NOT_NEEDED', 'This trainee cannot get an email reminder now: the fee is paid or due later, there is no email, or one was already sent today.', 409);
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
