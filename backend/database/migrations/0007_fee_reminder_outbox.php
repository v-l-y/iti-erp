<?php
declare(strict_types=1);

// Fee reminders use the email outbox. They belong to a fee account, and a trainee may have no login (user_id NULL).
// The recipient column takes the full length of a trainee's email.
return static function (PDO $db): void {
    $db->exec('ALTER TABLE email_outbox
        MODIFY user_id BIGINT UNSIGNED NULL,
        MODIFY recipient_email VARCHAR(254) NOT NULL,
        ADD COLUMN institute_id BIGINT UNSIGNED NULL AFTER user_id,
        ADD COLUMN student_fee_account_id BIGINT UNSIGNED NULL AFTER institute_id,
        ADD KEY idx_email_outbox_fee_account (institute_id, student_fee_account_id, kind, created_at),
        ADD CONSTRAINT fk_email_outbox_fee_account FOREIGN KEY (institute_id, student_fee_account_id)
            REFERENCES student_fee_accounts(institute_id, id) ON DELETE RESTRICT');
};
