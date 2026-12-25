<?php
declare(strict_types=1);

// How a session's fee charges a head. TRAINING: every year, with DGT's yearly 5% increase, in part for a course shorter
// than a year. EVERY_YEAR: every year in full (examination fees). FIRST_YEAR: once, in the first year (admission fee).
return static function (PDO $db): void {
    $db->exec("ALTER TABLE fee_heads ADD COLUMN charge_basis ENUM('TRAINING','EVERY_YEAR','FIRST_YEAR') NOT NULL DEFAULT 'EVERY_YEAR' AFTER description");
};
