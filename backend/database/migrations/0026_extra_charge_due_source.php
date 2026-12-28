<?php
declare(strict_types=1);

// Due-date history records the approval of a one-off extra charge as its own source.
return static function (PDO $db): void {
    $db->exec("ALTER TABLE fee_due_updates MODIFY COLUMN change_source ENUM('PAYMENT','MANUAL','POLICY','SETTLEMENT','REVERSAL','WAIVER','ADJUSTMENT','EXTRA_CHARGE') NOT NULL");
};
