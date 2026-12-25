<?php
declare(strict_types=1);

// Trade Type as published on dgt.gov.in (CTS details, read on 26 December 2026) for the trades recorded so far.
// Any other trade gets its category with: global-master.php trade category <id> <ENGINEERING|NON_ENGINEERING>
return static function (PDO $db): void {
    $set = $db->prepare('UPDATE cts_trades SET trade_category = ? WHERE dgt_trade_code = ? AND trade_category IS NULL');
    foreach (['DGT/1001' => 'ENGINEERING', 'DGT/1002' => 'ENGINEERING', 'DGT/1006' => 'ENGINEERING', 'DGT/2015' => 'NON_ENGINEERING'] as $code => $category) {
        $set->execute([$category, $code]);
    }
};
