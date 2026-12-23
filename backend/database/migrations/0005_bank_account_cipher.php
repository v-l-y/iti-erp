<?php
declare(strict_types=1);

// Bank account numbers are stored encrypted, with the last four digits for display (BankAccountVault).
return static function (PDO $db): void {
    $db->exec("ALTER TABLE students
        ADD COLUMN bank_account_cipher VARCHAR(255) NULL AFTER bank_ifsc,
        ADD COLUMN bank_account_last4 CHAR(4) NULL AFTER bank_account_cipher,
        ADD CONSTRAINT chk_student_bank_account CHECK
            ((bank_account_cipher IS NULL AND bank_account_last4 IS NULL)
             OR (bank_account_cipher IS NOT NULL AND bank_account_last4 IS NOT NULL AND bank_account_last4 REGEXP '^[0-9]{4}$'))");
};
