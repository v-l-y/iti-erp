<?php
declare(strict_types=1);

// The State order that allows a training fee above DGT's normative fee (DGT letter of 6 April 2022, para 6).
return static function (PDO $db): void {
    $db->exec('ALTER TABLE fee_structures ADD COLUMN state_order_reference VARCHAR(150) NULL AFTER session_year');
};
