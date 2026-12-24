<?php
declare(strict_types=1);

// SMS other than fee reminders (notice, invitation): each college's DLT-approved messages, and their content in the queue.
return static function (PDO $db): void {
    $db->exec("CREATE TABLE institute_sms_types (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        institute_id BIGINT UNSIGNED NOT NULL,
        title VARCHAR(60) NOT NULL,
        template_id VARCHAR(30) NOT NULL,
        message VARCHAR(1000) NOT NULL,
        updated_by BIGINT UNSIGNED NOT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_sms_type_title (institute_id, title),
        CONSTRAINT fk_sms_type_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
        CONSTRAINT fk_sms_type_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec('ALTER TABLE email_outbox
        ADD COLUMN sms_template_id VARCHAR(30) NULL AFTER institute_name,
        ADD COLUMN sms_values VARCHAR(1000) NULL AFTER sms_template_id');
};
