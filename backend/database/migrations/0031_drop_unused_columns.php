<?php
declare(strict_types=1);

// No screen fills or reads these columns. The errors of a bulk operation stay on its rows (bulk_operation_items).
return static function (PDO $db): void {
    foreach (['student_qualifications' => 'roll_number_absent_reason', 'fee_structures' => 'effective_to'] as $table => $column) {
        if ((int) $db->query("SELECT COUNT({$column}) FROM {$table}")->fetchColumn() > 0) {
            throw new RuntimeException("{$table}.{$column} holds data; nothing was removed.");
        }
    }
    $db->exec('ALTER TABLE student_qualifications DROP CONSTRAINT chk_student_qualification_roll, DROP COLUMN roll_number_absent_reason,
        ADD CONSTRAINT chk_student_qualification_roll CHECK (roll_number IS NOT NULL OR certificate_number IS NOT NULL)');
    $db->exec('ALTER TABLE fee_structures DROP CONSTRAINT chk_fee_structure_dates, DROP COLUMN effective_to');
    $db->exec('ALTER TABLE bulk_operations DROP COLUMN error_summary');
};
