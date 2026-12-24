<?php
declare(strict_types=1);

// The college's own wording for fee reminders; NULL uses ReminderMessageApi::DEFAULT_MESSAGE.
return static function (PDO $db): void {
    $db->exec('ALTER TABLE institutes ADD COLUMN fee_reminder_message VARCHAR(1000) NULL AFTER email');
};
