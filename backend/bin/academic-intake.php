<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Core/bootstrap.php';

/**
 * Trusted-operator CLI for shared CTS calendar references.
 *
 * Examples:
 * php backend/bin/academic-intake.php list
 * php backend/bin/academic-intake.php create 2026 BATCH_II - 2027-01-18 2027-01-25 2027-05-29 "DGT CTS Calendar 2026"
 * php backend/bin/academic-intake.php status 1 ACTIVE
 * php backend/bin/academic-intake.php revise 1 - 2027-01-18 2027-01-25 2027-05-29 "Order reference" "Reason for revision"
 *
 * '-' represents an unverified/unknown admission opening date; never invent it.
 */
final class AcademicIntakeCommand
{
    private const PATTERNS = ['REGULAR', 'BATCH_I', 'BATCH_II'];
    private const STATUSES = ['PLANNED', 'ACTIVE', 'COMPLETED'];
    private const HELP = 'Usage: list | create <session> <REGULAR|BATCH_I|BATCH_II> <admission-start|-> <admission-end> <training-start> <training-period-end> <order-reference> | status <id> <PLANNED|ACTIVE|COMPLETED> | revise <id> <admission-start|-> <admission-end> <training-start> <training-period-end> <new-order-reference> <reason>';

    public function run(array $args): void
    {
        $action = array_shift($args);
        $pdo = Database::connection();
        if ($action === 'list' && $args === []) {
            echo json_encode($pdo->query('SELECT id, dgt_session, training_pattern, DATE_FORMAT(training_start_date, \'%Y-%m\') AS intake_month, admission_start_date, admission_end_date, training_start_date, training_period_end_date, expected_aitt_period, status, source_order_reference FROM academic_intakes ORDER BY dgt_session DESC, training_pattern')->fetchAll(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
            return;
        }
        if ($action === 'create' && count($args) === 7) {
            [$session, $pattern, $adStart, $adEnd, $trainStart, $trainEnd, $reference] = $args;
            if (!preg_match('/^[0-9]{4}$/D', $session) || !in_array($pattern, self::PATTERNS, true)) {
                throw new InvalidArgumentException(self::HELP);
            }
            $dates = $this->dates($adStart, $adEnd, $trainStart, $trainEnd);
            $reference = $this->required($reference, 'Order reference');
            $stmt = $pdo->prepare('INSERT INTO academic_intakes (dgt_session, training_pattern, admission_start_date, admission_end_date, training_start_date, training_period_end_date, source_order_reference) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([(int) $session, $pattern, ...$dates, $reference]);
            echo 'Created academic intake ID ', $pdo->lastInsertId(), PHP_EOL;
            return;
        }
        if ($action === 'status' && count($args) === 2) {
            [$id, $status] = $args;
            $id = $this->id($id);
            if (!in_array($status, self::STATUSES, true)) throw new InvalidArgumentException(self::HELP);
            $stmt = $pdo->prepare('UPDATE academic_intakes SET status = ? WHERE id = ?');
            $stmt->execute([$status, $id]);
            if ($stmt->rowCount() === 0) {
                $exists = $pdo->prepare('SELECT id FROM academic_intakes WHERE id = ?');
                $exists->execute([$id]);
                if (!$exists->fetchColumn()) throw new RuntimeException('Academic intake not found.');
            }
            echo 'Academic intake status saved.', PHP_EOL;
            return;
        }
        if ($action === 'revise' && count($args) === 7) {
            [$id, $adStart, $adEnd, $trainStart, $trainEnd, $reference, $reason] = $args;
            $id = $this->id($id);
            $dates = $this->dates($adStart, $adEnd, $trainStart, $trainEnd);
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

    private function dates(string $adStart, string $adEnd, string $trainStart, string $trainEnd): array
    {
        $start = $adStart === '-' ? null : $adStart;
        foreach ([$adEnd, $trainStart, $trainEnd] as $date) {
            if (!DateValue::isValid($date)) throw new InvalidArgumentException('Invalid date; use YYYY-MM-DD.');
        }
        if (($start !== null && !DateValue::isValid($start)) || ($start !== null && $start > $adEnd) || $trainStart > $trainEnd) {
            throw new InvalidArgumentException('Admission or training date range is invalid.');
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
