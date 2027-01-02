<?php
declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec('DROP TABLE trade_unit_affiliation_history');
};
