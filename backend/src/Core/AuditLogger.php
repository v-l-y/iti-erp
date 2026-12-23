<?php
declare(strict_types=1);

final class AuditLogger
{
    public function __construct(
        private readonly PDO $db,
        private readonly ?ApiSecurity $security = null,
    ) {
    }

    /** @param ?string $recordType what the event is about, one of AuditRecords::TYPES, with that record's id */
    public function record(?int $actorId, ?int $targetId, ?int $instituteId, string $event, string $outcome, ?string $recordType = null, ?int $recordId = null): void
    {
        // Denials can name a nonexistent institute. Keep the audit event without
        // violating its foreign key and replacing the intended 403 with a 409.
        $stmt = $this->db->prepare(
            'INSERT INTO auth_audit_logs (actor_user_id, target_user_id, institute_id, event_code, record_type, record_id, outcome, ip_address)
             VALUES (?, ?, (SELECT id FROM institutes WHERE id = ?), ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$actorId, $targetId, $instituteId, $event, $recordType, $recordId, $outcome, $this->security?->ipBinary()]);
    }
}
