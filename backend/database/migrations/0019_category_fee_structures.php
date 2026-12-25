<?php
declare(strict_types=1);

// Fee structures for a trade category and academic session. Trade-wise structures stay as history.
return static function (PDO $db): void {
    $db->exec("ALTER TABLE fee_structures
        MODIFY cts_trade_id BIGINT UNSIGNED NULL,
        ADD COLUMN trade_category ENUM('ENGINEERING','NON_ENGINEERING') NULL AFTER cts_trade_id,
        ADD COLUMN session_year SMALLINT UNSIGNED NULL AFTER trade_category,
        ADD COLUMN active_category VARCHAR(20) GENERATED ALWAYS AS
            (CASE WHEN status = 'ACTIVE' THEN trade_category ELSE NULL END) STORED AFTER active_trade_id,
        ADD UNIQUE KEY uq_fee_structure_category_version (institute_id, trade_category, session_year, version_no),
        ADD UNIQUE KEY uq_fee_structure_active_category (institute_id, active_category),
        ADD CONSTRAINT chk_fee_structure_scope CHECK
            ((cts_trade_id IS NOT NULL AND trade_category IS NULL AND session_year IS NULL)
             OR (cts_trade_id IS NULL AND trade_category IS NOT NULL AND session_year IS NOT NULL))");
};
