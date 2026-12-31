<?php
declare(strict_types=1);

require_once __DIR__ . '/FeePosting.php';

/** The collection register of a period, and the closing of finished months. */
final class FeeBooksApi extends ApiModule
{
    public function feeBooksRoutes(string $method, string $path, ?array $session): bool
    {
        if (!preg_match('#^/api/institutes/([1-9][0-9]*)/(fee-collections|fee-month-closings|fee-month-closings/reopen)$#', $path, $m)) return false;
        if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
        match ("{$method} {$m[2]}") {
            'GET fee-collections' => $this->collections($session, (int) $m[1]),
            'GET fee-month-closings' => $this->closings($session, (int) $m[1]),
            'POST fee-month-closings' => $this->close($session, (int) $m[1]),
            'POST fee-month-closings/reopen' => $this->reopen($session, (int) $m[1]),
            default => null,
        };
        return false;
    }

    /**
     * Money received and paid back between two India dates. A payment stays on the day it was received even if it was
     * reversed later; the reversal is its own line on its own day, so the total of a past period does not change.
     */
    private function collections(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'fees.view');
        $from = $this->request->query('date_from');
        $to = $this->request->query('date_to');
        if (!is_string($from) || !is_string($to) || !DateValue::isValid($from) || !DateValue::isValid($to) || $from > $to) {
            ApiResponse::error('VALIDATION_FAILED', 'Choose the first and the last date of the register.', 422);
        }
        $india = new DateTimeZone('Asia/Kolkata');
        $first = new DateTimeImmutable($from, $india);
        $end = (new DateTimeImmutable($to, $india))->modify('+1 day');
        if ($first->modify('+1 year') < $end) ApiResponse::error('VALIDATION_FAILED', 'The register covers up to one year at a time.', 422);
        $utc = static fn(DateTimeImmutable $time): string => $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $range = [$instituteId, $utc($first), $utc($end)];
        $trainee = 'JOIN student_fee_accounts a ON a.id = %s.student_fee_account_id AND a.institute_id = %1$s.institute_id
             JOIN enrollments e ON e.id = a.enrollment_id AND e.institute_id = a.institute_id
             JOIN students s ON s.id = e.student_id AND s.institute_id = e.institute_id
             JOIN admissions d ON d.id = e.admission_id AND d.institute_id = e.institute_id
             JOIN batches b ON b.id = d.batch_id AND b.institute_id = d.institute_id';
        $payment = sprintf($trainee, 'p') . ' LEFT JOIN fee_receipts r ON r.payment_id = p.id AND r.institute_id = p.institute_id';
        $query = $this->db->prepare(
            "SELECT 'PAYMENT' AS entry_type, p.id AS payment_id, p.payment_date AS entry_at, r.receipt_number AS entry_number, r.receipt_book_number, p.payment_method AS method,
                    p.reference_number, p.amount, p.status, s.full_name, d.application_number, b.batch_code, (SELECT username FROM users WHERE id = p.collected_by) AS recorded_by
             FROM fee_payments p {$payment} WHERE p.institute_id = ? AND p.payment_date >= ? AND p.payment_date < ?
             UNION ALL
             SELECT 'REVERSAL', p.id, v.reversed_at, v.reversal_number, r.receipt_number, p.payment_method, p.reference_number, p.amount, v.status, s.full_name, d.application_number, b.batch_code,
                    (SELECT username FROM users WHERE id = v.approved_by)
             FROM fee_payment_reversals v JOIN fee_payments p ON p.id = v.original_payment_id AND p.institute_id = v.institute_id {$payment}
             WHERE v.status = 'EXECUTED' AND v.institute_id = ? AND v.reversed_at >= ? AND v.reversed_at < ?
             UNION ALL
             SELECT 'REFUND', NULL, f.refunded_at, f.refund_number, NULL, f.refund_method, f.reference_number, f.amount, f.status, s.full_name, d.application_number, b.batch_code,
                    (SELECT username FROM users WHERE id = f.paid_by)
             FROM fee_refunds f " . sprintf($trainee, 'f') . "
             WHERE f.status = 'PAID' AND f.institute_id = ? AND f.refunded_at >= ? AND f.refunded_at < ?
             ORDER BY entry_at, entry_number"
        );
        $query->execute([...$range, ...$range, ...$range]);
        $rows = $query->fetchAll();

        $items = $this->db->prepare(
            'SELECT pa.fee_payment_id, h.head_name AS head, COALESCE(c.description, h.head_name) AS line, pa.allocated_amount AS amount
             FROM fee_payments p JOIN fee_payment_allocations pa ON pa.fee_payment_id = p.id AND pa.institute_id = p.institute_id
             JOIN student_fee_charges c ON c.id = pa.student_fee_charge_id AND c.institute_id = pa.institute_id
             JOIN fee_heads h ON h.id = c.fee_head_id AND h.institute_id = c.institute_id
             WHERE p.institute_id = ? AND p.payment_date >= ? AND p.payment_date < ? ORDER BY pa.id'
        );
        $items->execute($range);
        $lines = $heads = [];
        foreach ($items->fetchAll() as $item) {
            $lines[$item['fee_payment_id']][] = $item['line'];
            $heads[$item['head']] = ($heads[$item['head']] ?? 0) + Money::parseCents($item['amount']);
        }
        ksort($heads);
        $totals = ['PAYMENT' => 0, 'REVERSAL' => 0, 'REFUND' => 0];
        $methods = [];
        foreach ($rows as &$row) {
            $cents = Money::parseCents($row['amount']);
            $totals[$row['entry_type']] += $cents;
            $methods[$row['method']] ??= ['PAYMENT' => 0, 'REVERSAL' => 0, 'REFUND' => 0];
            $methods[$row['method']][$row['entry_type']] += $cents;
            $row['heads'] = $row['entry_type'] === 'PAYMENT' ? implode(', ', $lines[$row['payment_id']] ?? []) : '';
            unset($row['payment_id']);
        }
        unset($row);
        $summary = static fn(array $sum): array => [
            'received' => Money::formatCents($sum['PAYMENT']), 'reversed' => Money::formatCents($sum['REVERSAL']),
            'refunded' => Money::formatCents($sum['REFUND']), 'net' => Money::formatCents($sum['PAYMENT'] - $sum['REVERSAL'] - $sum['REFUND']),
        ];
        ApiResponse::json([
            'date_from' => $from, 'date_to' => $to, 'entries' => $rows, 'totals' => $summary($totals),
            'methods' => array_map(static fn(string $method, array $sum): array => ['method' => $method, ...$summary($sum)], array_keys($methods), $methods),
            'heads' => array_map(static fn(string $head, int $cents): array => ['head_name' => $head, 'received' => Money::formatCents($cents)], array_keys($heads), $heads),
            'closed_to' => FeeBooks::closedTo($this->db, $instituteId),
        ]);
    }

    private function closings(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'fees.view');
        $query = $this->db->prepare(
            'SELECT c.id, c.action, c.closed_to, c.reason, u.username AS changed_by_name, c.created_at,
                    c.id = (SELECT MAX(x.id) FROM fee_month_closings x WHERE x.institute_id = c.institute_id) AS is_latest
             FROM fee_month_closings c JOIN users u ON u.id = c.changed_by WHERE c.institute_id = ? ORDER BY c.id DESC'
        );
        $query->execute([$instituteId]);
        ApiResponse::json(['data' => $query->fetchAll()]);
    }

    /** Closes every month up to and including the given one (`month`, YYYY-MM), which must be over. */
    private function close(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.sensitive');
        $month = $this->validatedBody()['month'] ?? null;
        if (!is_string($month) || preg_match('/\A20[0-9]{2}-(0[1-9]|1[0-2])\z/', $month) !== 1 || $month >= substr(DateValue::todayIst(), 0, 7)) {
            ApiResponse::error('VALIDATION_FAILED', 'Choose a month that is over.', 422);
        }
        $closedTo = (new DateTimeImmutable("{$month}-01"))->format('Y-m-t');
        $this->change($session, $instituteId, 'CLOSE', null, function (?string $current) use ($instituteId, $closedTo): string {
            if ($current !== null && $closedTo <= $current) $this->refuse('FEE_MONTH_ALREADY_CLOSED', 'The fee months up to ' . DateValue::display($current) . ' are closed already.');
            // Cash still in an open drawer of the month has not been counted yet.
            $drawer = $this->db->prepare(
                "SELECT u.username FROM cash_drawer_sessions c JOIN users u ON u.id = c.opened_by
                 WHERE c.institute_id = ? AND c.status = 'OPEN' AND DATE(c.opened_at + INTERVAL 330 MINUTE) <= ? ORDER BY c.id LIMIT 1"
            );
            $drawer->execute([$instituteId, $closedTo]);
            $holder = $drawer->fetchColumn();
            if ($holder !== false) $this->refuse('CASH_DRAWER_OPEN', "Count and close the cash drawer of {$holder} first; it was opened in this period.");
            return $closedTo;
        });
    }

    /** Takes the last closing back, with a reason: the closing before it, if any, applies again. */
    private function reopen(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.sensitive');
        $reason = trim((string) ($this->validatedBody()['reason'] ?? ''));
        if ($reason === '' || Text::length($reason) > 500) ApiResponse::error('VALIDATION_FAILED', 'Give the reason for opening it again, up to 500 characters.', 422);
        $this->change($session, $instituteId, 'REOPEN', $reason, function (?string $current) use ($instituteId): ?string {
            if ($current === null) $this->refuse('FEE_MONTH_NOT_CLOSED', 'No fee month is closed.');
            $earlier = $this->db->prepare("SELECT MAX(closed_to) FROM fee_month_closings WHERE institute_id = ? AND action = 'CLOSE' AND closed_to < ?");
            $earlier->execute([$instituteId, $current]);
            return $earlier->fetchColumn() ?: null;
        });
    }

    private function refuse(string $code, string $message): never
    {
        $this->db->rollBack();
        ApiResponse::error($code, $message, 409);
    }

    /** @param callable(?string): ?string $next the new last closed day, from the current one */
    private function change(array $session, int $instituteId, string $action, ?string $reason, callable $next): never
    {
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            // Payments take this lock too, when they take their number.
            $pdo->prepare('SELECT id FROM institutes WHERE id = ? FOR UPDATE')->execute([$instituteId]);
            $closedTo = $next(FeeBooks::closedTo($pdo, $instituteId, true));
            $pdo->prepare('INSERT INTO fee_month_closings (institute_id, action, closed_to, reason, changed_by) VALUES (?, ?, ?, ?, ?)')
                ->execute([$instituteId, $action, $closedTo, $reason, $session['user_id']]);
            $id = (int) $pdo->lastInsertId();
            $this->audit((int) $session['user_id'], null, $instituteId, $action === 'CLOSE' ? 'FEE_MONTH_CLOSED' : 'FEE_MONTH_REOPENED', 'SUCCESS', 'fee_month_closing', $id);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id' => $id, 'closed_to' => $closedTo, 'message' => $closedTo === null ? 'No fee month is closed now.' : 'The fee months up to ' . DateValue::display($closedTo) . ' are closed.'], 201);
    }
}
