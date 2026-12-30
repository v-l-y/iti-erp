<?php
declare(strict_types=1);

// Never written: what a trainee opens in the portal is recorded in auth_audit_logs.
return static function (PDO $db): void {
    if ((int) $db->query('SELECT COUNT(*) FROM student_portal_audit_logs')->fetchColumn() > 0) {
        throw new RuntimeException('student_portal_audit_logs holds data; nothing was removed.');
    }
    $db->exec('DROP TABLE student_portal_audit_logs');
};
