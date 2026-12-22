<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Core/bootstrap.php';

/**
 * Trusted-operator CLI for shared CTS calendar references.
 *
 * Examples:
 * php backend/bin/academic-intake.php list
 * php backend/bin/academic-intake.php create 2026 BATCH_II - 2027-01-18 2027-01-25 2027-05-29 "DGT CTS Calendar 2026" "June/July 2027"
 * php backend/bin/academic-intake.php update 1 - 2027-01-18 2027-01-25 2027-05-29 "Order reference" "Reason for revision"
 * php backend/bin/academic-intake.php status 1 ACTIVE "Admissions open as per the DGT calendar"
 *
 * '-' represents an unverified/unknown admission opening date; never invent it.
 */
final class AcademicIntakeCommand
{
    private const PATTERNS = ['REGULAR', 'BATCH_I', 'BATCH_II'];
    private const STATUSES = ['PLANNED', 'ACTIVE', 'COMPLETED'];
    private const HELP = <<<'HELP'
Academic Intake master (trusted developer CLI)

  php backend/bin/academic-intake.php list
  php backend/bin/academic-intake.php create <DGT-session> <REGULAR|BATCH_I|BATCH_II> <admission-start|-> <admission-end> <training-start> <training-end> <official-order-reference> [expected-AITT-period]
  php backend/bin/academic-intake.php update <id> <admission-start|-> <admission-end> <training-start> <training-end> <new-official-order-reference> <change-reason>
  php backend/bin/academic-intake.php status <id> <PLANNED|ACTIVE|COMPLETED> <reason>

Dates use YYYY-MM-DD.
Use '-' only when the admission opening date is not yet officially known.
Create the original calendar values first; use update for each applicable later order.
HELP;

    public function run(array $args): void
    {
        $action = array_shift($args);
        if ($action === '--help' || $action === 'help' || $action === null) {
            echo self::HELP, PHP_EOL;
            return;
        }
        $pdo = Database::connection();
        if ($action === 'list' && $args === []) {
            echo json_encode($pdo->query('SELECT ai.id, acs.session_year AS dgt_session, acs.session_code, ai.academic_session_id, training_pattern, admission_start_date, admission_end_date, training_start_date, training_period_end_date, expected_aitt_period, status, source_order_reference, ai.created_at, ai.updated_at FROM academic_intakes ai JOIN academic_sessions acs ON acs.id = ai.academic_session_id ORDER BY acs.session_year DESC, training_pattern')->fetchAll(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
            return;
        }
        if ($action === 'create' && in_array(count($args), [7, 8], true)) {
            [$session, $pattern, $adStart, $adEnd, $trainStart, $trainEnd, $reference] = array_slice($args, 0, 7);
            $expectedAittPeriod = isset($args[7]) ? $this->optionalPeriod($args[7]) : null;
            if (!preg_match('/^[0-9]{4}$/D', $session) || !in_array($pattern, self::PATTERNS, true)) {
                throw new InvalidArgumentException(self::HELP);
            }
            $find = $pdo->prepare('SELECT id FROM academic_sessions WHERE session_year = ?');
            $find->execute([(int) $session]);
            $sessionId = $find->fetchColumn();
            if (!$sessionId) throw new InvalidArgumentException('Create the Academic Session first with academic-session.php create <year> <official-code>.');
            $dates = $this->dates($adStart, $adEnd, $trainStart, $trainEnd, true);
            $reference = $this->required($reference, 'Order reference');
            $stmt = $pdo->prepare('INSERT INTO academic_intakes (academic_session_id, training_pattern, admission_start_date, admission_end_date, training_start_date, training_period_end_date, expected_aitt_period, source_order_reference) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $pdo->beginTransaction();
            try {
                $stmt->execute([$sessionId, $pattern, ...$dates, $expectedAittPeriod, $reference]);
                $intakeId = $pdo->lastInsertId();
                CourseYearIntake::linkMissing($pdo, (int)$intakeId);
                $pdo->commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            }
            echo 'Created academic intake ID ', $intakeId, PHP_EOL;
            return;
        }
        if ($action === 'status' && count($args) === 3) {
            [$id, $status, $reason] = $args;
            $id = $this->id($id);
            if (!in_array($status, self::STATUSES, true)) throw new InvalidArgumentException(self::HELP);
            $reason = $this->required($reason, 'Status change reason');
            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare('SELECT status, admission_start_date, admission_end_date, training_start_date, training_period_end_date, source_order_reference FROM academic_intakes WHERE id = ? FOR UPDATE');
                $stmt->execute([$id]);
                $before = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$before) throw new RuntimeException('Academic intake not found.');
                if ($before['status'] === $status) throw new InvalidArgumentException("Academic intake is already {$status}.");
                $pdo->prepare('UPDATE academic_intakes SET status = ? WHERE id = ?')->execute([$status, $id]);
                if (in_array($status, ['ACTIVE','COMPLETED'], true)) {
                    CourseYearIntake::linkMissing($pdo, $id);
                    CourseYearIntake::initializePending($pdo, $id);
                }
                // The status change and its reason are kept in the intake history (dates unchanged) and the audit log.
                $log = $pdo->prepare('INSERT INTO academic_intake_date_history (academic_intake_id, previous_admission_start_date, previous_admission_end_date, new_admission_start_date, new_admission_end_date, previous_training_start_date, previous_training_period_end_date, new_training_start_date, new_training_period_end_date, previous_source_order_reference, new_source_order_reference, change_reason, changed_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)');
                // change_reason is VARCHAR(255) characters: cut by characters, not bytes, so a Hindi reason is not
                // split into invalid UTF-8 (or silently shortened by the prefix's byte count).
                $logText = mb_substr("Status {$before['status']} -> {$status}: {$reason}", 0, 255);
                $log->execute([$id, $before['admission_start_date'], $before['admission_end_date'], $before['admission_start_date'], $before['admission_end_date'],
                    $before['training_start_date'], $before['training_period_end_date'], $before['training_start_date'], $before['training_period_end_date'],
                    $before['source_order_reference'], $before['source_order_reference'],
                    $logText]);
                (new AuditLogger($pdo))->record(null, null, null, 'ACADEMIC_INTAKE_' . $status, 'SUCCESS');
                $pdo->commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            }
            echo "Academic intake status saved ({$before['status']} -> {$status}). Reason recorded: {$reason}", PHP_EOL;
            return;
        }
        if (in_array($action, ['update', 'revise'], true) && count($args) === 7) {
            [$id, $adStart, $adEnd, $trainStart, $trainEnd, $reference, $reason] = $args;
            $id = $this->id($id);
            $dates = $this->dates($adStart, $adEnd, $trainStart, $trainEnd, false);
            $reference = $this->required($reference, 'New order reference');
            $reason = $this->required($reason, 'Change reason');
            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare('SELECT admission_start_date, admission_end_date, training_start_date, training_period_end_date, source_order_reference FROM academic_intakes WHERE id = ? FOR UPDATE');
                $stmt->execute([$id]);
                $before = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$before) throw new RuntimeException('Academic intake not found.');
                $old = [$before['admission_start_date'], $before['admission_end_date'], $before['training_start_date'], $before['training_period_end_date']];
                if ($old === $dates && $before['source_order_reference'] === $reference) throw new InvalidArgumentException('No calendar values changed.');
                $log = $pdo->prepare('INSERT INTO academic_intake_date_history (academic_intake_id, previous_admission_start_date, previous_admission_end_date, new_admission_start_date, new_admission_end_date, previous_training_start_date, previous_training_period_end_date, new_training_start_date, new_training_period_end_date, previous_source_order_reference, new_source_order_reference, change_reason, changed_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)');
                $log->execute([$id, $old[0], $old[1], $dates[0], $dates[1], $old[2], $old[3], $dates[2], $dates[3], $before['source_order_reference'], $reference, $reason]);
                $update = $pdo->prepare('UPDATE academic_intakes SET admission_start_date = ?, admission_end_date = ?, training_start_date = ?, training_period_end_date = ?, source_order_reference = ? WHERE id = ?');
                $update->execute([...$dates, $reference, $id]);
                $pdo->commit();
            } catch (Throwable $error) {
                $pdo->rollBack();
                throw $error;
            }
            echo 'Calendar revision and history saved.', PHP_EOL;
            return;
        }
        throw new InvalidArgumentException(self::HELP);
    }

    private function id(string $raw): int
    {
        if (!ctype_digit($raw) || (int) $raw < 1) throw new InvalidArgumentException('Expected a positive ID.');
        return (int) $raw;
    }

    private function required(string $raw, string $label): string
    {
        $value = trim($raw);
        if ($value === '' || strlen($value) > 255) throw new InvalidArgumentException($label . ' must be 1-255 bytes.');
        return $value;
    }

    private function optionalPeriod(string $raw): ?string
    {
        $value = trim($raw);
        if ($value === '' || $value === '-') return null;
        if (strlen($value) > 80) throw new InvalidArgumentException('Expected AITT period must be 80 bytes or fewer.');
        return $value;
    }

    private function dates(string $adStart, string $adEnd, string $trainStart, string $trainEnd, bool $creating): array
    {
        $start = $adStart === '-' ? null : $adStart;
        foreach ([$adEnd, $trainStart, $trainEnd] as $date) {
            if (!DateValue::isValid($date)) throw new InvalidArgumentException('Invalid date; use YYYY-MM-DD.');
        }
        if (($start !== null && !DateValue::isValid($start)) || ($start !== null && $start > $adEnd) || $trainStart > $trainEnd) {
            throw new InvalidArgumentException('Admission or training date range is invalid.');
        }
        // A DGT closing date (even an extended one) falls inside the training period; a closing date after
        // training ends is a data-entry error (for example 2027-10-15 typed for 2026-10-15) and would keep
        // admissions open for the wrong session. A new intake is refused. A revision of an existing intake is
        // only warned: the owner may hold a closing date open on purpose for a while (decision 17 December 2026).
        if ($adEnd > $trainEnd) {
            $text = 'Admission closing date is after the training period end date. Check the year against the DGT order.';
            if ($creating) throw new InvalidArgumentException('Admission closing date cannot be after the training period end date. Check the year against the DGT order.');
            fwrite(STDERR, 'Warning: ' . $text . PHP_EOL);
        }
        // One intake is one course-year calendar (DGT: training August to 29 May, AITT June/July). A two-year
        // trade's Second Year uses the next session's REGULAR calendar, so a period longer than a year is
        // the full trade typed in by mistake and would block every new two-year batch on this session.
        if ($trainEnd > date('Y-m-d', strtotime($trainStart . ' +1 year'))) {
            throw new InvalidArgumentException('Training period end must be within one year of its start: enter the end of this course year (for example 29 May), not the end of a two-year trade.');
        }
        return [$start, $adEnd, $trainStart, $trainEnd];
    }
}

if (PHP_SAPI !== 'cli') exit(1);
try {
    (new AcademicIntakeCommand())->run(array_slice($argv, 1));
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
