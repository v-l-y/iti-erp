<?php
declare(strict_types=1);

// The Hindi name has not been on the admission form since December 2026 and no screen shows it. An admission file is
// saved in one step now, so one still queued from the old CSV import is cancelled and its Aadhaar numbers are removed.
return static function (PDO $db): void {
    $db->exec("UPDATE bulk_operation_items i
        JOIN bulk_operations o ON o.id = i.bulk_operation_id AND o.operation_type = 'ADMISSION_IMPORT'
        SET i.status = IF(i.status IN ('PENDING', 'PROCESSING'), 'SKIPPED', i.status),
            i.input_data = JSON_REMOVE(i.input_data, '$.uid_cipher')");
    $db->exec("UPDATE bulk_operations SET status = 'CANCELLED', completed_at = UTC_TIMESTAMP()
        WHERE operation_type = 'ADMISSION_IMPORT' AND status IN ('PENDING', 'PROCESSING')");
    $db->exec('ALTER TABLE students DROP COLUMN full_name_hindi');
};
