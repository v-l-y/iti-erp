<?php
declare(strict_types=1);

// The log of a DET / SIDH sync that called addresses no official document names. It could never run.
return static function (PDO $db): void {
    if ((int) $db->query('SELECT COUNT(*) FROM sidh_sync_log')->fetchColumn() > 0) {
        throw new RuntimeException('sidh_sync_log holds data; nothing was removed.');
    }
    $db->exec('DROP TABLE sidh_sync_log');
};
