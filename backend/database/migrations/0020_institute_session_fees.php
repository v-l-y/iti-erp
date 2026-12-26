<?php
declare(strict_types=1);

// An institute's fee structure is for one of its trades and a session: a copy of the global fee plus its own charges.
// Structures without a session are the older ones for a whole course; they stay as history.
return static function (PDO $db): void {
    $db->exec('ALTER TABLE fee_heads
        ADD COLUMN global_fee_head_id BIGINT UNSIGNED NULL AFTER charge_basis,
        ADD UNIQUE KEY uq_fee_head_global (institute_id, global_fee_head_id),
        ADD CONSTRAINT fk_fee_head_global FOREIGN KEY (global_fee_head_id) REFERENCES global_fee_heads(id) ON DELETE RESTRICT');
    $db->exec('ALTER TABLE fee_structures ADD COLUMN session_year SMALLINT UNSIGNED NULL AFTER cts_trade_id');
};
