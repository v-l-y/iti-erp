<?php
declare(strict_types=1);

// Each ITSU takes the affiliation and history of its trade unit. The order date and session were never recorded,
// so they stay blank. An ITSU of an inactive trade unit becomes inactive, because the unit's own status goes.
return static function (PDO $db): void {
    $db->beginTransaction();
    try {
        $db->exec("UPDATE itsu_register g JOIN trade_units u ON u.id = g.trade_unit_id
            SET g.affiliation_status = u.affiliation_status, g.affiliation_order_number = u.affiliation_order_number,
                g.status = IF(u.status = 'INACTIVE', 'INACTIVE', g.status), g.updated_at = g.updated_at");
        $db->exec("INSERT INTO itsu_affiliation_history
                (institute_id, itsu_register_id, previous_status, new_status, previous_order_number, new_order_number, reason, changed_by, changed_at)
            SELECT h.institute_id, g.id, h.previous_status, h.new_status, h.previous_order_number, h.new_order_number, h.reason, h.changed_by, h.changed_at
            FROM trade_unit_affiliation_history h JOIN itsu_register g ON g.trade_unit_id = h.trade_unit_id
            ORDER BY h.id, g.id");
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
};
