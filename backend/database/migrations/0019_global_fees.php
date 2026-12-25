<?php
declare(strict_types=1);

// The fee DGT sets for every private ITI: heads and one year's amounts for each trade category and session.
// Training: letter DGE&T-19/19/2012-CD (Pt), 6 April 2022, Rs 26,000 and Rs 21,200, 5% more every year from 2024.
// Examination: practical Rs 200 and CBT Rs 213 (Bihar DET letter 2970, 24 October 2024; DGT AITT guidelines 2026).
// Later sessions are added with: global-master.php fee next-session
return static function (PDO $db): void {
    $db->exec("CREATE TABLE global_fee_heads (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        head_code VARCHAR(40) NOT NULL,
        head_name VARCHAR(150) NOT NULL,
        charge_basis ENUM('TRAINING','EVERY_YEAR','FIRST_YEAR') NOT NULL,
        UNIQUE KEY uq_global_fee_head_code (head_code)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE global_fees (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        trade_category ENUM('ENGINEERING','NON_ENGINEERING') NOT NULL,
        session_year SMALLINT UNSIGNED NOT NULL,
        global_fee_head_id BIGINT UNSIGNED NOT NULL,
        amount DECIMAL(12,2) NOT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_global_fee (trade_category, session_year, global_fee_head_id),
        CONSTRAINT fk_global_fee_head FOREIGN KEY (global_fee_head_id) REFERENCES global_fee_heads(id) ON DELETE RESTRICT,
        CONSTRAINT chk_global_fee_amount CHECK (amount > 0)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("INSERT INTO global_fee_heads (id, head_code, head_name, charge_basis) VALUES
        (1, 'DGT-TRAINING', 'Training fee', 'TRAINING'),
        (2, 'DGT-PRACTICAL', 'Practical exam fee', 'EVERY_YEAR'),
        (3, 'DGT-CBT', 'CBT exam fee (theory)', 'EVERY_YEAR')");
    $db->exec("INSERT INTO global_fees (trade_category, session_year, global_fee_head_id, amount) VALUES
        ('ENGINEERING', 2024, 1, 27300), ('ENGINEERING', 2024, 2, 200), ('ENGINEERING', 2024, 3, 213),
        ('ENGINEERING', 2025, 1, 28665), ('ENGINEERING', 2025, 2, 200), ('ENGINEERING', 2025, 3, 213),
        ('ENGINEERING', 2026, 1, 30098), ('ENGINEERING', 2026, 2, 200), ('ENGINEERING', 2026, 3, 213),
        ('NON_ENGINEERING', 2024, 1, 22260), ('NON_ENGINEERING', 2024, 2, 200), ('NON_ENGINEERING', 2024, 3, 213),
        ('NON_ENGINEERING', 2025, 1, 23373), ('NON_ENGINEERING', 2025, 2, 200), ('NON_ENGINEERING', 2025, 3, 213),
        ('NON_ENGINEERING', 2026, 1, 24542), ('NON_ENGINEERING', 2026, 2, 200), ('NON_ENGINEERING', 2026, 3, 213)");
};
