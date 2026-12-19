<?php
declare(strict_types=1);

// A queued bulk operation can be cancelled before it is processed.
return static function (PDO $db): void {
    $db->exec("ALTER TABLE bulk_operations MODIFY COLUMN status
               ENUM('PENDING','PROCESSING','COMPLETED','FAILED','PARTIAL','CANCELLED') NOT NULL DEFAULT 'PENDING'");
};
