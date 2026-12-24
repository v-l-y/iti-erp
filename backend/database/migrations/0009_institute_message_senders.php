<?php
declare(strict_types=1);

// Bulk fee reminders by SMS and WhatsApp: each institute's own accounts, and a mobile number in the queue.
return static function (PDO $db): void {
    $db->exec("CREATE TABLE institute_message_senders (
        institute_id BIGINT UNSIGNED NOT NULL,
        channel ENUM('SMS','WHATSAPP') NOT NULL,
        sender_id VARCHAR(30) NOT NULL,
        template_id VARCHAR(512) NOT NULL,
        template_language VARCHAR(10) NULL,
        secret_cipher VARCHAR(2000) NOT NULL,
        updated_by BIGINT UNSIGNED NOT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (institute_id, channel),
        CONSTRAINT fk_message_sender_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
        CONSTRAINT fk_message_sender_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec('ALTER TABLE email_outbox
        MODIFY recipient_email VARCHAR(254) NULL,
        ADD COLUMN recipient_mobile CHAR(10) NULL AFTER recipient_email');
};
