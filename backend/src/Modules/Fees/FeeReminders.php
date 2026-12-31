<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';

/**
 * Who gets a fee reminder: every trainee whose fee account has a balance to pay, except one whose last payment
 * left a due date that has not arrived yet. The screen, the send action and the outbox worker share this rule.
 */
final class FeeReminders
{
    public const READY = 'READY';
    public const DUE_LATER = 'DUE_LATER';
    public const NO_EMAIL = 'NO_EMAIL';
    /** Queued, not sent yet. */
    public const WAITING = 'WAITING';
    public const SENT_TODAY = 'SENT_TODAY';
    /** No clear answer came back today, so it may have arrived; it can be sent again tomorrow. */
    public const UNCLEAR = 'UNCLEAR';
    /** Refused today; it can be sent again. */
    public const FAILED = 'FAILED';
    public const CAN_SEND = [self::READY, self::FAILED];
    /** Ways to send, each with its kind in email_outbox. */
    public const CHANNELS = ['EMAIL' => 'FEE_REMINDER', 'SMS' => 'FEE_REMINDER_SMS', 'WHATSAPP' => 'FEE_REMINDER_WHATSAPP'];

    /**
     * Accounts with a fee to pay now, each with its reminder state per channel in `states`.
     *
     * @return list<array<string, mixed>>
     */
    public static function owing(PDO $db, int $instituteId, ?int $accountId = null): array
    {
        $only = $accountId === null ? '' : ' AND student_fee_account_id = ?';
        $india = new DateTimeZone('Asia/Kolkata');
        $dayStart = (new DateTimeImmutable('today', $india))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        // The newest reminder of today by each way, or one still waiting since yesterday.
        $lastStatus = implode(', ', array_map(static fn(string $channel, string $kind): string =>
            "(SELECT o.status FROM email_outbox o
              WHERE o.institute_id = a.institute_id AND o.student_fee_account_id = a.id AND o.kind = '{$kind}'
                AND (COALESCE(o.sent_at, o.created_at) >= '{$dayStart}' OR (o.status IN ('PENDING', 'SENDING') AND o.expires_at > UTC_TIMESTAMP(6)))
              ORDER BY o.id DESC LIMIT 1) AS last_{$channel}", array_keys(self::CHANNELS), self::CHANNELS));
        // agreed_due_date is the date that stood right after the last posted payment: the date the payment set, or
        // the one it left unchanged. A later change by the Principal is undone here by taking that change's old date.
        $query = $db->prepare(
            "SELECT owed.*,
                    CASE WHEN owed.last_payment_id IS NULL THEN NULL
                         WHEN owed.later_change_id IS NULL THEN owed.next_due_date
                         ELSE (SELECT u.previous_due_date FROM fee_due_updates u WHERE u.id = owed.later_change_id) END AS agreed_due_date,
                    (SELECT DATE(CONVERT_TZ(p.payment_date, '+00:00', '+05:30')) FROM fee_payments p WHERE p.id = owed.last_payment_id) AS last_payment_on
             FROM (
                 SELECT accounts.*,
                        (SELECT u.id FROM fee_due_updates u JOIN fee_payments p ON p.id = accounts.last_payment_id
                         WHERE u.institute_id = accounts.institute_id AND u.student_fee_account_id = accounts.id
                           AND u.created_at >= p.created_at AND (u.payment_id IS NULL OR u.payment_id <> p.id)
                         ORDER BY u.created_at, u.id LIMIT 1) AS later_change_id
                 FROM (
                     SELECT a.id, a.institute_id, a.next_due_date, lb.balance,
                            e.status AS enrollment_status, st.full_name, st.mobile_number, NULLIF(TRIM(st.email), '') AS email,
                            ad.application_number, b.batch_code,
                            ses.id AS academic_session_id, ses.session_year, t.id AS cts_trade_id, t.trade_name,
                            (SELECT p.id FROM fee_payments p
                             WHERE p.institute_id = a.institute_id AND p.student_fee_account_id = a.id AND p.status = 'POSTED'
                             ORDER BY p.payment_date DESC, p.id DESC LIMIT 1) AS last_payment_id,
                            {$lastStatus}
                     FROM student_fee_accounts a
                     JOIN (SELECT student_fee_account_id, SUM(debit_amount - credit_amount) AS balance
                           FROM student_fee_ledger_entries WHERE institute_id = ?{$only}
                           GROUP BY student_fee_account_id) lb ON lb.student_fee_account_id = a.id
                     JOIN enrollments e ON e.id = a.enrollment_id AND e.institute_id = a.institute_id
                     JOIN students st ON st.id = e.student_id AND st.institute_id = e.institute_id
                     JOIN admissions ad ON ad.id = e.admission_id AND ad.institute_id = e.institute_id
                     JOIN batches b ON b.id = ad.batch_id AND b.institute_id = ad.institute_id
                     JOIN academic_intakes ai ON ai.id = b.academic_intake_id
                     JOIN academic_sessions ses ON ses.id = ai.academic_session_id
                     JOIN itsu_register ir ON ir.id = b.itsu_register_id AND ir.institute_id = b.institute_id
                     JOIN trade_units tu ON tu.id = ir.trade_unit_id AND tu.institute_id = ir.institute_id
                     JOIN cts_trades t ON t.id = tu.cts_trade_id
                     WHERE a.institute_id = ? AND lb.balance > 0
                 ) accounts
             ) owed
             ORDER BY owed.full_name, owed.id"
        );
        $today = (new DateTimeImmutable('now', $india))->format('Y-m-d');
        $scope = $accountId === null ? [$instituteId] : [$instituteId, $accountId];
        $query->execute([...$scope, $instituteId]);

        $rows = [];
        foreach ($query->fetchAll() as $row) {
            // The current date is checked too: a Principal who brought the agreed date forward wants the fee now.
            $dueLater = $row['agreed_due_date'] !== null && $row['agreed_due_date'] > $today
                && $row['next_due_date'] !== null && $row['next_due_date'] > $today;
            foreach (array_keys(self::CHANNELS) as $channel) {
                $last = $row["last_{$channel}"];
                unset($row["last_{$channel}"]);
                $row['states'][$channel] = match (true) {
                    $dueLater => self::DUE_LATER,
                    $channel === 'EMAIL' && $row['email'] === null => self::NO_EMAIL,
                    $last === 'PENDING' || $last === 'SENDING' => self::WAITING,
                    $last === 'SENT' => self::SENT_TODAY,
                    $last === 'UNCLEAR' => self::UNCLEAR,
                    $last === 'FAILED' => self::FAILED,
                    default => self::READY,
                };
            }
            unset($row['institute_id'], $row['last_payment_id'], $row['later_change_id']);
            $rows[] = $row;
        }
        return $rows;
    }

    /** The account as it stands now, or null when it no longer needs a reminder (paid, or a later date agreed). */
    public static function stillOwing(PDO $db, int $instituteId, int $accountId): ?array
    {
        $row = self::owing($db, $instituteId, $accountId)[0] ?? null;
        return $row === null || $row['states']['EMAIL'] === self::DUE_LATER ? null : $row;
    }
}
