<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';

/** What became of the messages of the last 30 days, so staff see the ones that did not go out. */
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
        $shown = [];
        if ($allowed('fees.manage')) $shown[] = "(o.institute_id = :fees AND o.kind LIKE 'FEE_REMINDER%')";
        if ($allowed('admission.manage')) $shown[] = "(o.institute_id = :custom AND o.kind LIKE 'CUSTOM%')";
        // An account email carries no institute; it belongs to the institutes its user is a member of.
        if ($allowed('users.manage')) $shown[] = "(o.institute_id IS NULL AND o.user_id IN (SELECT m.user_id FROM user_institute_roles m WHERE m.institute_id = :accounts))";
        $query = $this->db->prepare(
            'SELECT o.id, o.kind, o.message_title, o.message_text, o.recipient_name, COALESCE(o.recipient_mobile, o.recipient_email) AS recipient,
                    o.status, o.last_error, o.created_at, o.sent_at, u.username AS sent_by,
                    (o.status = \'PENDING\' AND o.attempts = 0 AND o.created_at < UTC_TIMESTAMP(6) - INTERVAL 10 MINUTE) AS stuck
             FROM email_outbox o LEFT JOIN users u ON u.id = o.queued_by
             WHERE o.created_at >= UTC_TIMESTAMP(6) - INTERVAL 30 DAY AND (' . implode(' OR ', $shown) . ')
             ORDER BY o.id DESC LIMIT ' . self::LIMIT
        );
        $names = array_filter(['fees', 'custom', 'accounts'], static fn(string $name): bool => str_contains(implode($shown), ":{$name}"));
        $query->execute(array_fill_keys($names, $instituteId));
        $rows = $query->fetchAll();
        foreach ($rows as &$row) $row['stuck'] = (bool) $row['stuck'];
        ApiResponse::json(['data' => $rows]);
    }
}
