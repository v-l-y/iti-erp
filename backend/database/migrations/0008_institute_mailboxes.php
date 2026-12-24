<?php
declare(strict_types=1);

// Each institute sends its fee reminders from its own mailbox; the password is encrypted (MailboxVault).
return static function (PDO $db): void {
    $db->exec("CREATE TABLE institute_mailboxes (
        institute_id BIGINT UNSIGNED PRIMARY KEY,
        email_address VARCHAR(191) NOT NULL,
        smtp_host VARCHAR(191) NOT NULL,
        smtp_encryption ENUM('ssl','tls') NOT NULL,
        password_cipher VARCHAR(1200) NOT NULL,
        updated_by BIGINT UNSIGNED NOT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_institute_mailbox_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
        CONSTRAINT fk_institute_mailbox_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
