<?php
declare(strict_types=1);

// Secondary indexes for the pending decisions list/dashboard count and the account-close pending check.
return static function (PDO $db): void {
    $db->exec("ALTER TABLE fee_extra_charges
        ADD KEY idx_fee_extra_charge_account_status (institute_id, student_fee_account_id, status),
        ADD KEY idx_fee_extra_charge_status_created (institute_id, status, created_at)");
};
