<?php
declare(strict_types=1);

// Marks the staff's request to remove the next year fee of a trainee who left. Until the Principal approves it, the row
// holds the whole amount; approval splits it into one adjustment per charge.
return static function (PDO $db): void {
    $db->exec('ALTER TABLE student_fee_charge_adjustments ADD COLUMN not_started_fee TINYINT(1) NOT NULL DEFAULT 0 AFTER amount');
};
