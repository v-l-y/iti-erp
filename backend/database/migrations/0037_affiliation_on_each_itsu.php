<?php
declare(strict_types=1);

// DGT affiliates a trade by shift and unit ("Electrician 4 (2+2)"; an ITSU is ITI-Trade-Shift-Unit), and its
// affiliation order carries a date and the session it starts from. The affiliation moves from the trade unit,
// which all shifts shared, to each ITSU. A unit that has an affiliation but no shift cannot be moved by guessing.
return static function (PDO $db): void {
    $unmapped = $db->query(
        "SELECT COUNT(*) FROM trade_units u
         WHERE NOT EXISTS (SELECT 1 FROM itsu_register g WHERE g.trade_unit_id = u.id)
           AND (u.affiliation_status <> 'PENDING' OR TRIM(COALESCE(u.affiliation_order_number, '')) <> ''
                OR EXISTS (SELECT 1 FROM trade_unit_affiliation_history h WHERE h.trade_unit_id = u.id))"
    )->fetchColumn();
    if ((int) $unmapped > 0) {
        throw new RuntimeException("{$unmapped} trade unit(s) have an affiliation but no ITSU. Add the ITSU for the shifts in the order, then run this again.");
    }
    $db->exec("ALTER TABLE itsu_register
        ADD COLUMN affiliation_status ENUM('PENDING','AFFILIATED','SUSPENDED','DEAFFILIATED') NOT NULL DEFAULT 'PENDING' AFTER is_dst_affiliated,
        ADD COLUMN affiliation_order_number VARCHAR(100) NULL AFTER affiliation_status,
        ADD COLUMN affiliation_order_date DATE NULL AFTER affiliation_order_number,
        ADD COLUMN affiliation_session_year SMALLINT UNSIGNED NULL AFTER affiliation_order_date");
};
