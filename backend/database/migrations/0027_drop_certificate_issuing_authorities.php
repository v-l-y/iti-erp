<?php
declare(strict_types=1);

// Its API had no screen and nothing read it.
return static function (PDO $db): void {
    if ((int) $db->query('SELECT COUNT(*) FROM certificate_issuing_authorities')->fetchColumn() > 0) {
        throw new RuntimeException('certificate_issuing_authorities holds data; nothing was removed.');
    }
    $db->exec('DROP TABLE certificate_issuing_authorities');
};
