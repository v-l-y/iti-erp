<?php
declare(strict_types=1);

// The two published limits, which were written in the code before: SIDH checklists of the CTS 2025 and CTS 2026 calendars.
return static function (PDO $db): void {
    $set = $db->prepare('UPDATE academic_sessions SET latest_birth_date = ? WHERE session_year = ? AND latest_birth_date IS NULL');
    $set->execute(['2011-09-01', 2025]);
    $set->execute(['2012-08-17', 2026]);
};
