<?php
declare(strict_types=1);

// A saved message (notice, invitation) can go by email and WhatsApp too, not only by SMS, and the queue keeps the text of each.
return static function (PDO $db): void {
    $db->exec("CREATE TABLE institute_message_types (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        institute_id BIGINT UNSIGNED NOT NULL,
        title VARCHAR(60) NOT NULL,
        message VARCHAR(1000) NOT NULL,
        sms_template_id VARCHAR(30) NULL,
        whatsapp_template VARCHAR(512) NULL,
        whatsapp_language VARCHAR(10) NULL,
        updated_by BIGINT UNSIGNED NOT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_message_type_title (institute_id, title),
        CONSTRAINT fk_message_type_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
        CONSTRAINT fk_message_type_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec('INSERT INTO institute_message_types (id, institute_id, title, message, sms_template_id, updated_by, updated_at)
        SELECT id, institute_id, title, message, template_id, updated_by, updated_at FROM institute_sms_types');
    $db->exec('DROP TABLE institute_sms_types');
    $db->exec('ALTER TABLE email_outbox
        CHANGE sms_title message_title VARCHAR(100) NULL,
        ADD COLUMN message_text TEXT NULL AFTER message_title,
        CHANGE sms_template_id template_id VARCHAR(512) NULL,
        ADD COLUMN template_language VARCHAR(10) NULL AFTER template_id,
        CHANGE sms_values template_values TEXT NULL');
};
