<?php
declare(strict_types=1);

// A trainee of an old admission upload may be saved before these details are known. The admission form still requires them.
return static function (PDO $db): void {
    $db->exec("ALTER TABLE students
        MODIFY gender ENUM('MALE','FEMALE','OTHERS') NULL,
        MODIFY date_of_birth DATE NULL,
        MODIFY mother_name VARCHAR(99) NULL,
        MODIFY category ENUM('GENERAL','OBC','SC','ST') NULL,
        MODIFY has_disability BOOLEAN NULL,
        MODIFY economically_weaker_section BOOLEAN NULL");
};
