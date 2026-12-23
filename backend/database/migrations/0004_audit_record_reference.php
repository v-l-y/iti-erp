<?php
declare(strict_types=1);

// Audit entries name the record they are about (for example fee_payment 12), not only the event.
return static function (PDO $db): void {
    $db->exec('ALTER TABLE auth_audit_logs
        ADD COLUMN record_type VARCHAR(40) NULL AFTER event_code,
        ADD COLUMN record_id BIGINT UNSIGNED NULL AFTER record_type,
        ADD KEY idx_auth_audit_record (institute_id, record_type, record_id)');
};
