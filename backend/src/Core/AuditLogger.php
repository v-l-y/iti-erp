<?php
declare(strict_types=1);

final class AuditLogger
{
    public function __construct(
        private readonly PDO $db,
        private readonly ?ApiSecurity $security = null,
    ) {
    }

    public function record(?int $actorId, ?int $targetId, ?int $instituteId, string $event, string $outcome): void
    {
        // Denials can name a nonexistent institute. Keep the audit event without
        // violating its foreign key and replacing the intended 403 with a 409.
        $stmt = $this->db->prepare(
            'INSERT INTO auth_audit_logs (actor_user_id, target_user_id, institute_id, event_code, outcome, ip_address)
             VALUES (?, ?, (SELECT id FROM institutes WHERE id = ?), ?, ?, ?)'
        );
        $stmt->execute([$actorId, $targetId, $instituteId, $event, $outcome, $this->security?->ipBinary()]);
    }
}
