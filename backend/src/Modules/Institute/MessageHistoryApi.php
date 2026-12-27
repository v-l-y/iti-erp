<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';

/** What became of the messages, so staff see the ones that did not go out. Every message stays recorded. */
final class MessageHistoryApi extends ApiModule
{
    private const LIMIT = 1000;

    public function messageHistoryRoutes(string $method, string $path, ?array $session): bool
    {
        if ($method !== 'GET' || !preg_match('#^/api/institutes/([1-9][0-9]*)/message-history$#', $path, $m)) return false;
        $this->history($session, (int) $m[1]);
    }

    /** Each caller sees the messages of their own work: fee reminders, other messages to trainees, or account emails. */
    private function history(array $session, int $instituteId): never
    {
        $this->authorizeInstituteAny($session, $instituteId, ['fees.manage', 'admission.manage', 'users.manage']);
        $allowed = fn(string $permission): bool => $this->instituteAuthorizer->allows((int) $session['user_id'], $instituteId, $permission);
        $group = $this->request->query('group');
        // The IST calendar dates chosen on the screen; the last 30 days when none is given.
        $ist = new DateTimeZone('Asia/Kolkata');
        $day = function (string $name, string $default) use ($ist): DateTimeImmutable {
            $value = $this->request->query($name);
            return new DateTimeImmutable(is_string($value) && DateValue::isValid($value) ? $value : $default, $ist);
        };
        $utc = static fn(DateTimeImmutable $time): string => $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $from = $utc($day('date_from', 'today -30 days'));
        $to = $utc($day('date_to', 'today')->modify('+1 day'));
        $shown = [];
        if ($allowed('fees.manage')) $shown[] = "(o.institute_id = :fees AND o.kind LIKE 'FEE_REMINDER%')";
        if ($allowed('admission.manage')) $shown[] = "(o.institute_id = :custom AND o.kind LIKE 'CUSTOM%')";
        // An account email carries no institute; it belongs to the institutes its user is a member of.
        if ($allowed('users.manage')) $shown[] = "(o.institute_id IS NULL AND o.user_id IN (SELECT m.user_id FROM user_institute_roles m WHERE m.institute_id = :accounts AND m.status = 'ACTIVE'))";
        $only = ['REMINDER' => "o.kind LIKE 'FEE_REMINDER%'", 'CUSTOM' => "o.kind LIKE 'CUSTOM%'", 'ACCOUNT' => 'o.institute_id IS NULL'][$group] ?? '1 = 1';
        $query = $this->db->prepare(
            'SELECT o.id, o.kind, o.message_title, o.message_text, o.recipient_name, COALESCE(o.recipient_mobile, o.recipient_email) AS recipient,
                    o.status, o.last_error, o.created_at, o.sent_at, u.username AS sent_by,
                    (o.status = \'PENDING\' AND o.attempts = 0 AND o.created_at < UTC_TIMESTAMP(6) - INTERVAL 10 MINUTE) AS waiting_long
             FROM email_outbox o LEFT JOIN users u ON u.id = o.queued_by
             WHERE o.created_at >= :from_time AND o.created_at < :to_time AND ' . $only . ' AND (' . implode(' OR ', $shown) . ')
             ORDER BY o.id DESC LIMIT ' . (self::LIMIT + 1)
        );
        $names = array_filter(['fees', 'custom', 'accounts'], static fn(string $name): bool => str_contains(implode($shown), ":{$name}"));
        $query->execute(['from_time' => $from, 'to_time' => $to] + array_fill_keys($names, $instituteId));
        $rows = $query->fetchAll();
        $more = count($rows) > self::LIMIT;
        $rows = array_slice($rows, 0, self::LIMIT);
        // A long queue also waits. The sending program has stopped only when it sent or tried nothing lately either.
        $idle = in_array(1, array_map('intval', array_column($rows, 'waiting_long')), true) && !$this->db->query(
            'SELECT EXISTS (SELECT 1 FROM email_outbox WHERE sent_at >= UTC_TIMESTAMP(6) - INTERVAL 10 MINUTE
                OR (status = \'PENDING\' AND attempts > 0 AND available_at >= UTC_TIMESTAMP(6) - INTERVAL 10 MINUTE))'
        )->fetchColumn();
        foreach ($rows as &$row) unset($row['waiting_long']);
        ApiResponse::json(['data' => $rows, 'more' => $more, 'stopped' => $idle]);
    }
}
