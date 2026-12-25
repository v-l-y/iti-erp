<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Core/bootstrap.php';

final class GlobalMasterCommand
{
    private const TABLES = ['trade' => 'cts_trades', 'shift' => 'shifts'];
    private const USAGE = <<<HELP
    php backend/bin/global-master.php <trade|shift> list
    php backend/bin/global-master.php <kind> create <fields>
    php backend/bin/global-master.php <kind> update <id> <fields>
    php backend/bin/global-master.php <kind> status <id> <status>
    php backend/bin/global-master.php trade entry <id> <8TH|10TH|12TH> <ANY|SCIENCE_MATHEMATICS> <minimum-age> <maximum-age|-> "<entry qualification text>" ["<subject condition text>"]
    php backend/bin/global-master.php trade category <id> <ENGINEERING|NON_ENGINEERING>   (Trade Type in the DGT CTS trade list; the global fee follows it)
    php backend/bin/global-master.php fee list
    php backend/bin/global-master.php fee next-session
    php backend/bin/global-master.php fee set <session-year> <ENGINEERING|NON_ENGINEERING> <head-code> <amount-for-one-year>

    trade fields: "Trade name" DGT-code duration-months unit-strength [trade-code]
    Entry rules come from the trade's DGT curriculum ("Entry Qualification", "Minimum Age"):
      the qualification text (required) and subject condition text (required for SCIENCE_MATHEMATICS, otherwise
      optional) are the syllabus wording; 8TH|10TH|12TH and ANY|SCIENCE_MATHEMATICS are the codes the admission check
      uses; maximum-age "-" means no upper age limit.
    Admissions to a trade are refused until its entry rules are recorded; "entry" works on linked trades too.
    Global fee: what DGT sets for every private ITI, one year's amounts. "next-session" copies the latest session to the
      next one with DGT's 5% on the training fee (letter DGE&T-19/19/2012-CD (Pt), 6 April 2022). "set" changes or adds one
      amount after a new order (2026 = session 2026-2027). Fee structures already saved by institutes keep their amounts.
    shift fields: shift-number "Shift name"
    Academic Intakes: use php backend/bin/academic-intake.php instead.
    Trade and shift default to ACTIVE. Status values: ACTIVE, INACTIVE.
    Update replaces the fields of an unused record. Use status for linked records.
    Masters are never deleted: set INACTIVE instead (no new use; history and links stay).
    HELP;

    public function run(array $args): void
    {
        if (!$args || $args === ['--help']) {
            echo self::USAGE, PHP_EOL;
            return;
        }
        $kind = array_shift($args);
        $action = array_shift($args);
        if ($kind === 'fee') {
            $this->fee((string) $action, $args);
            return;
        }
        $table = self::TABLES[$kind] ?? null;
        if ($kind === 'year') {
            throw new InvalidArgumentException('Academic Year Master is retired. Use php backend/bin/academic-intake.php.');
        }
        if (!$table || !in_array($action, ['list', 'create', 'update', 'status', 'entry', 'category'], true)
            || (in_array($action, ['entry', 'category'], true) && $kind !== 'trade')) {
            throw new InvalidArgumentException(self::USAGE);
        }
        $db = Database::connection();
        if ($action === 'list' && !$args) {
            $rows = $db->query("SELECT * FROM $table ORDER BY id")->fetchAll();
            echo json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
            return;
        }
        if ($action === 'create') {
            $fields = $this->fields($kind, $args);
            $columns = implode(', ', array_keys($fields));
            $parameters = implode(', ', array_fill(0, count($fields), '?'));
            $db->prepare("INSERT INTO $table ($columns) VALUES ($parameters)")->execute(array_values($fields));
            echo 'Created ', $kind, ' ID ', $db->lastInsertId(), PHP_EOL;
            return;
        }
        $id = array_shift($args);
        if (!$id || !ctype_digit($id) || (int) $id < 1) {
            throw new InvalidArgumentException(self::USAGE);
        }
        $db->beginTransaction();
        try {
            $find = $db->prepare("SELECT id FROM $table WHERE id = ? FOR UPDATE");
            $find->execute([$id]);
            if (!$find->fetchColumn()) {
                throw new RuntimeException("Unknown $kind ID $id.");
            }
            if ($action === 'entry') {
                if (!in_array(count($args), [5, 6], true)) throw new InvalidArgumentException(self::USAGE);
                $rules = $this->entryRules($args);
                $set = implode(' = ?, ', array_keys($rules)) . ' = ?';
                $db->prepare("UPDATE cts_trades SET $set WHERE id = ?")->execute([...array_values($rules), $id]);
            } elseif ($action === 'category') {
                if (count($args) !== 1 || !in_array($args[0], ['ENGINEERING', 'NON_ENGINEERING'], true)) {
                    throw new InvalidArgumentException('Choose ENGINEERING or NON_ENGINEERING.');
                }
                $db->prepare('UPDATE cts_trades SET trade_category = ? WHERE id = ?')->execute([$args[0], $id]);
            } elseif ($action === 'status') {
                $allowed = ['ACTIVE', 'INACTIVE'];
                if (count($args) !== 1 || !in_array($args[0], $allowed, true)) {
                    throw new InvalidArgumentException('Choose a status from ' . implode(', ', $allowed));
                }
                $db->prepare("UPDATE $table SET status = ? WHERE id = ?")->execute([$args[0], $id]);
            } elseif ($action === 'update') {
                $fields = $this->fields($kind, $args);
                $references = [
                    'trade' => ['trade_units' => 'cts_trade_id', 'fee_structures' => 'cts_trade_id'],
                    'shift' => ['itsu_register' => 'shift_id'],
                    ];
                foreach ($references[$kind] as $child => $column) {
                    $used = $db->prepare("SELECT 1 FROM $child WHERE $column = ? LIMIT 1");
                    $used->execute([$id]);
                    if ($used->fetchColumn()) {
                        throw new RuntimeException("Record is in use by $child. Only its status can change.");
                    }
                }
                $set = implode(' = ?, ', array_keys($fields)) . ' = ?';
                $db->prepare("UPDATE $table SET $set WHERE id = ?")->execute([...array_values($fields), $id]);
            } else {
                throw new InvalidArgumentException(self::USAGE);
            }
            $db->commit();
        } catch (Throwable $error) {
            $db->rollBack();
            throw $error;
        }
        echo "$kind $id: $action successful.", PHP_EOL;
    }

    private function fee(string $action, array $args): void
    {
        $db = Database::connection();
        if ($action === 'next-session' && !$args) {
            $year = (int) $db->query('SELECT MAX(session_year) FROM global_fees')->fetchColumn();
            $db->prepare("INSERT INTO global_fees (trade_category, session_year, global_fee_head_id, amount)
                 SELECT f.trade_category, f.session_year + 1, f.global_fee_head_id, IF(h.charge_basis = 'TRAINING', ROUND(f.amount * 1.05), f.amount)
                 FROM global_fees f JOIN global_fee_heads h ON h.id = f.global_fee_head_id WHERE f.session_year = ?")->execute([$year]);
            echo 'Global fee added for session ', $year + 1, '-', $year + 2, '.', PHP_EOL;
        } elseif ($action === 'set' && count($args) === 4) {
            [$year, $category, $code, $amount] = $args;
            $cents = Money::parseCents($amount);
            $head = $db->prepare('SELECT id FROM global_fee_heads WHERE head_code = ?');
            $head->execute([strtoupper($code)]);
            $headId = $head->fetchColumn();
            if (!ctype_digit($year) || (int) $year < 2014 || (int) $year > 2100 || !in_array($category, ['ENGINEERING', 'NON_ENGINEERING'], true) || !$cents || $headId === false) {
                throw new InvalidArgumentException(self::USAGE);
            }
            $db->prepare('INSERT INTO global_fees (trade_category, session_year, global_fee_head_id, amount) VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE amount = VALUES(amount)')->execute([$category, $year, $headId, Money::formatCents($cents)]);
            echo 'Global fee saved.', PHP_EOL;
        } elseif ($action === 'list' && !$args) {
            foreach ($db->query('SELECT f.session_year, f.trade_category, h.head_code, f.amount FROM global_fees f
                 JOIN global_fee_heads h ON h.id = f.global_fee_head_id ORDER BY f.session_year, f.trade_category, h.id') as $row) {
                echo implode("\t", $row), PHP_EOL;
            }
        } else {
            throw new InvalidArgumentException(self::USAGE);
        }
    }

    private function fields(string $kind, array $args): array
    {
        $args = array_map('trim', $args);
        if ($kind === 'trade' && in_array(count($args), [4, 5], true)) {
            $tradeCode = $args[4] ?? null;
            return [
                'trade_name' => $this->text($args[0], 200),
                'dgt_trade_code' => $this->text($args[1], 50),
                'duration_months' => $this->number($args[2]),
                'unit_strength' => $this->number($args[3]),
                'trade_code' => $tradeCode !== null ? $this->text($tradeCode, 50) : null,
            ];
        }
        if ($kind === 'shift' && count($args) === 2) {
            return ['shift_number' => $this->number($args[0]), 'shift_name' => $this->text($args[1], 100)];
        }
        throw new InvalidArgumentException(self::USAGE);
    }

    private function entryRules(array $args): array
    {
        [$level, $rule, $minimum, $maximum, $qualificationText] = array_map('trim', array_slice($args, 0, 5));
        $subjectText = trim($args[5] ?? '');
        if (!in_array($level, ['8TH', '10TH', '12TH'], true) || !in_array($rule, ['ANY', 'SCIENCE_MATHEMATICS'], true)
            || !ctype_digit($minimum) || (int) $minimum < 14 || (int) $minimum > 25
            || ($maximum !== '-' && (!ctype_digit($maximum) || (int) $maximum < (int) $minimum || (int) $maximum > 99))) {
            throw new InvalidArgumentException('Entry rules: qualification 8TH, 10TH or 12TH, subjects ANY or SCIENCE_MATHEMATICS, minimum age 14 to 25, maximum age "-" or from the minimum to 99.');
        }
        if ($rule === 'SCIENCE_MATHEMATICS' && $subjectText === '') {
            throw new InvalidArgumentException('Record the syllabus subject condition text for a SCIENCE_MATHEMATICS trade.');
        }
        return [
            'entry_qualification' => $this->text($qualificationText, 255),
            'entry_subjects' => $subjectText === '' ? null : $this->text($subjectText, 255),
            'minimum_age_years' => (int) $minimum,
            'maximum_age_years' => $maximum === '-' ? null : (int) $maximum,
            'entry_qualification_level' => $level,
            'entry_subject_rule' => $rule,
        ];
    }

    private function number(string $value): int
    {
        if (!ctype_digit($value) || (int) $value < 1 || (int) $value > 65535) {
            throw new InvalidArgumentException('Expected a number from 1 to 65535.');
        }
        return (int) $value;
    }

    private function text(string $value, int $limit): string
    {
        if ($value === '' || strlen($value) > $limit) {
            throw new InvalidArgumentException("Expected a nonempty value of at most $limit bytes.");
        }
        return $value;
    }
}

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
try {
    (new GlobalMasterCommand())->run(array_slice($argv, 1));
} catch (Throwable $error) {
    $message = $error->getMessage();
    if ($error instanceof PDOException) {
        $message = match ((int) ($error->errorInfo[1] ?? 0)) {
            1062 => 'A master record with this unique value already exists.',
            1451 => 'Record is in use. Change its status instead.',
            default => 'Database operation failed. Check database configuration and schema.',
        };
    }
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}
