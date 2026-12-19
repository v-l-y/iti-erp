<?php
declare(strict_types=1);

// Application numbers carry the full MIS code (up to 30 characters): APP/{MIS code}/{session year}/{serial}.
return static function (PDO $db): void {
    $db->exec('ALTER TABLE admissions MODIFY COLUMN application_number VARCHAR(60) NULL');
};
