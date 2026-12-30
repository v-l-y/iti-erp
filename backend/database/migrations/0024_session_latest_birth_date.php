<?php
declare(strict_types=1);

// The SIDH age limit of a session is a value of the session, recorded when DGT publishes its calendar.
return static function (PDO $db): void {
    $db->exec('ALTER TABLE academic_sessions ADD COLUMN latest_birth_date DATE NULL AFTER session_code');
};
