<?php
declare(strict_types=1);

// A trade unit is now only the unit number of a trade; affiliation and active/inactive belong to its ITSU.
return static function (PDO $db): void {
    $db->exec('ALTER TABLE trade_units DROP COLUMN affiliation_order_number, DROP COLUMN affiliation_status, DROP COLUMN status');
};
