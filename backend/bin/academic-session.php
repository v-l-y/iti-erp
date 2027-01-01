<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/../src/Core/bootstrap.php';

try {
    $args = array_slice($argv, 1);
    if ($args === ['list']) {
        echo json_encode(Database::connection()->query('SELECT id, session_year, session_code, latest_birth_date, verification_end_date FROM academic_sessions ORDER BY session_year DESC')->fetchAll(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
    } elseif (count($args) === 3 && $args[0] === 'create') {
        [$action, $year, $code] = $args;
        if (!preg_match('/^[1-9][0-9]{3}$/D', $year) || !preg_match('/^[A-Za-z0-9_-]{1,20}$/D', $code)) {
            throw new InvalidArgumentException('Use a four-digit year and the official session code (1-20 letters, digits, underscores or hyphens).');
        }
        // Published codes: SIDH checklists of the CTS 2025 and CTS 2026 calendars, row 16. Sessions cannot be edited later.
        $published = ['2025' => '82025', '2026' => '82026'][$year] ?? $code;
        if ($code !== $published) {
            throw new InvalidArgumentException("DGT published session code {$published} for {$year}, not {$code}.");
        }
        $db = Database::connection();
        $db->beginTransaction();
        try {
            $db->prepare('INSERT INTO academic_sessions (session_year, session_code) VALUES (?, ?)')->execute([(int) $year, $code]);
            $id = $db->lastInsertId();
            (new AuditLogger($db))->record(null, null, null, 'ACADEMIC_SESSION_CREATED', 'SUCCESS');
            $db->commit();
            echo "Created Academic Session ID {$id}: {$year} / {$code}", PHP_EOL;
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
    } elseif (count($args) === 3 && $args[0] === 'birth-date') {
        [$action, $year, $date] = $args;
        // The cut-off is a day of the session's own year, on which the trainee has completed 14 years.
        if (!DateValue::isValid($date) || (int) substr($date, 0, 4) !== (int) $year - 14) {
            throw new InvalidArgumentException('Use the latest birth date as YYYY-MM-DD: the cut-off date of the DGT checklist less 14 years (2012-08-17 for 17 August 2026).');
        }
        $db = Database::connection();
        $db->beginTransaction();
        try {
            $find = $db->prepare('SELECT id, latest_birth_date FROM academic_sessions WHERE session_year = ? FOR UPDATE');
            $find->execute([(int) $year]);
            $session = $find->fetch();
            if (!$session) throw new InvalidArgumentException("Academic Session {$year} does not exist.");
            $db->prepare('UPDATE academic_sessions SET latest_birth_date = ? WHERE id = ?')->execute([$date, $session['id']]);
            (new AuditLogger($db))->record(null, null, null, 'ACADEMIC_SESSION_AGE_LIMIT_SET', 'SUCCESS');
            $db->commit();
            echo "Academic Session {$year}: latest birth date {$date} (before: " . ($session['latest_birth_date'] ?? 'none') . ')', PHP_EOL;
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
    } elseif (count($args) === 3 && $args[0] === 'verification-end-date') {
        [$action, $year, $date] = $args;
        // The date comes from the DGT order that fixes trainee verification on SIDH for this session; it is
        // independent of the birth-date cut-off and is never carried forward from an older session.
        if (!DateValue::isValid($date)) {
            throw new InvalidArgumentException('Use the last SIDH trainee-verification date as YYYY-MM-DD (2027-01-08 for CTS 2026-27).');
        }
        $db = Database::connection();
        $db->beginTransaction();
        try {
            $find = $db->prepare('SELECT id, verification_end_date FROM academic_sessions WHERE session_year = ? FOR UPDATE');
            $find->execute([(int) $year]);
            $session = $find->fetch();
            if (!$session) throw new InvalidArgumentException("Academic Session {$year} does not exist.");
            $db->prepare('UPDATE academic_sessions SET verification_end_date = ? WHERE id = ?')->execute([$date, $session['id']]);
            (new AuditLogger($db))->record(null, null, null, 'ACADEMIC_SESSION_VERIFICATION_END_SET', 'SUCCESS');
            $db->commit();
            echo "Academic Session {$year}: SIDH verification ends {$date} (before: " . ($session['verification_end_date'] ?? 'none') . ')', PHP_EOL;
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
    } else {
        echo "Academic Session master (trusted operator; the year and code of a session never change)\n",
            "  php backend/bin/academic-session.php list\n",
            "  php backend/bin/academic-session.php create <year> <official-session-code>\n",
            "  php backend/bin/academic-session.php birth-date <year> <latest-birth-date YYYY-MM-DD>\n",
            "  php backend/bin/academic-session.php verification-end-date <year> <last-SIDH-verification-date YYYY-MM-DD>\n",
            "Record the code from the applicable official document; it is never generated from the year.\n";
        if ($args !== [] && $args !== ['--help']) exit(2);
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Academic Session: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
