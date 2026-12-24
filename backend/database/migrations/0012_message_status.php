<?php
declare(strict_types=1);

// Message history: who sent a college message and of which type, and two states that stop a message from going out twice.
return static function (PDO $db): void {
    $db->exec("ALTER TABLE email_outbox
        MODIFY status ENUM('PENDING','SENDING','SENT','UNCLEAR','FAILED','CANCELLED') NOT NULL DEFAULT 'PENDING',
        ADD COLUMN sms_title VARCHAR(60) NULL AFTER institute_name,
        ADD COLUMN queued_by BIGINT UNSIGNED NULL AFTER sent_at");
};
