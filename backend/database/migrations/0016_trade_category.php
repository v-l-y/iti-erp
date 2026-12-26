<?php
declare(strict_types=1);

// "Trade Type" of the DGT CTS trade list. Fees are set for a category, not for each trade.
return static function (PDO $db): void {
    $db->exec("ALTER TABLE cts_trades ADD COLUMN trade_category ENUM('ENGINEERING','NON_ENGINEERING') NULL AFTER unit_strength");
};
