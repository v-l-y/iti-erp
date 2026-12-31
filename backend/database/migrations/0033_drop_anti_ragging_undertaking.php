<?php
declare(strict_types=1);

// No DGT or Bihar order asks an ITI for an anti-ragging undertaking (owner decision, 31 December 2026).
return static function (PDO $db): void {
    $db->exec('ALTER TABLE admissions DROP COLUMN anti_ragging_undertaking');
};
