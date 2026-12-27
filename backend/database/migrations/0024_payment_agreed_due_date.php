<?php
declare(strict_types=1);

// The due date that stood immediately after a payment. Fee reminders need this snapshot because payments and due-date
// history have only second-precision timestamps; comparing timestamps can mistake an earlier payment's update for a
// later change when two payments are posted within the same second.
return static function (PDO $db): void {
    $db->exec('ALTER TABLE fee_payments ADD COLUMN agreed_due_date DATE NULL AFTER posting_balance');
};
