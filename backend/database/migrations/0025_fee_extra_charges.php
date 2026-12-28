<?php
declare(strict_types=1);

// A one-off charge for one fee account outside the fee structure, approved by the Principal before it is posted.
return static function (PDO $db): void {
    $db->exec("CREATE TABLE fee_extra_charges (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        institute_id BIGINT UNSIGNED NOT NULL,
        student_fee_account_id BIGINT UNSIGNED NOT NULL,
        fee_head_id BIGINT UNSIGNED NOT NULL,
        student_fee_charge_id BIGINT UNSIGNED NULL,
        extra_charge_number VARCHAR(60) NOT NULL,
        description VARCHAR(255) NOT NULL,
        amount DECIMAL(12,2) NOT NULL,
        reason TEXT NOT NULL,
        decision_reason TEXT NULL,
        status ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
        requested_by BIGINT UNSIGNED NOT NULL,
        approved_by BIGINT UNSIGNED NULL,
        approved_at DATETIME NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_fee_extra_charge_number (institute_id, extra_charge_number),
        CONSTRAINT fk_fee_extra_charge_account FOREIGN KEY (institute_id, student_fee_account_id) REFERENCES student_fee_accounts(institute_id, id) ON DELETE RESTRICT,
        CONSTRAINT fk_fee_extra_charge_head FOREIGN KEY (institute_id, fee_head_id) REFERENCES fee_heads(institute_id, id) ON DELETE RESTRICT,
        CONSTRAINT fk_fee_extra_charge_charge FOREIGN KEY (institute_id, student_fee_charge_id, student_fee_account_id) REFERENCES student_fee_charges(institute_id, id, student_fee_account_id) ON DELETE RESTRICT,
        CONSTRAINT chk_fee_extra_charge_amount CHECK (amount > 0),
        CONSTRAINT chk_fee_extra_charge_approval CHECK (status <> 'APPROVED' OR (approved_by IS NOT NULL AND approved_at IS NOT NULL)),
        CONSTRAINT fk_fee_extra_charge_requested_by FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE RESTRICT,
        CONSTRAINT fk_fee_extra_charge_approved_by FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
