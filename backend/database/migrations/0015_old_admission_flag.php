<?php
declare(strict_types=1);

// Marks an earlier session's admission entered from the old admission file with the few details at hand.
return static function (PDO $db): void {
    $db->exec('ALTER TABLE admissions ADD COLUMN old_record BOOLEAN NOT NULL DEFAULT FALSE AFTER non_domicile_quota_flag');
};
