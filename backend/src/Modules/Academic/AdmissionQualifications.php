<?php
declare(strict_types=1);

/** Qualification records of a trainee: validation, comparison, storage and their change history. */
final class AdmissionQualifications
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * Qualification records (one per level) and the level used for the trade's entry qualification. Board, school or
     * college and passing year are recorded for each, with the roll number or the certificate number (or both). The
     * result is optional: total and obtained marks as a pair, or the CGPA out of 10. No record may be above the
     * declared highest qualification.
     *
     * @return array{0: list<array<string, mixed>>, 1: string}
     */
    public static function validateQualifications(array $body, ?string $highest, string $dob): array
    {
        $records = $body['qualifications'] ?? null;
        if (!is_array($records) || count($records) < 1 || count($records) > 5 || !array_is_list($records)) {
            ApiResponse::error('VALIDATION_FAILED', 'Add the qualification used for trade eligibility (up to five records).', 422,
                ['fields' => ['qualifications' => 'Add at least one qualification record.']]);
        }
        $year = (int) (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y');
        $levels = [];
        $out = [];
        $subjectMarksMissing = [];
        foreach ($records as $record) {
            // These two values become array keys below; arrays/objects in JSON must not become a PHP type error.
            $level = is_array($record) && is_string($record['qualification_level'] ?? null) ? $record['qualification_level'] : null;
            $basis = is_array($record) && is_string($record['subject_basis'] ?? null) ? $record['subject_basis'] : null;
            $board = is_array($record) && is_string($record['board_university'] ?? null) ? trim($record['board_university']) : '';
            $institution = is_array($record) && is_string($record['institution_name'] ?? null) ? trim($record['institution_name']) : '';
            $roll = is_array($record) && is_string($record['roll_number'] ?? null) ? trim($record['roll_number']) : '';
            $certificate = is_array($record) && is_string($record['certificate_number'] ?? null) ? trim($record['certificate_number']) : '';
            $cgpa = is_array($record) ? ($record['cgpa'] ?? null) : null;
            $passing = is_array($record) ? filter_var($record['passing_year'] ?? null, FILTER_VALIDATE_INT) : false;
            $total = is_array($record) ? ($record['total_marks'] ?? null) : null;
            $obtained = is_array($record) ? ($record['obtained_marks'] ?? null) : null;
            $marksValid = ($total === null && $obtained === null)
                || (is_numeric($total) && is_numeric($obtained) && (float) $total >= 0.01 && (float) $total <= 99999.99
                    && (float) $obtained >= 0 && (float) $obtained <= (float) $total);
            // A request without a result type (older clients and files) gets it from its marks or CGPA.
            $resultType = is_array($record) ? ($record['result_type'] ?? null) : null;
            $resultType ??= $cgpa !== null ? 'CGPA' : ($total !== null ? 'MARKS' : null);
            $resultValid = $marksValid && ($cgpa === null
                || (is_numeric($cgpa) && (float) $cgpa >= 0.01 && (float) $cgpa <= 10 && $total === null && $obtained === null))
                && in_array($resultType, [null, 'MARKS', 'CGPA', 'GRADE', 'APPEARING'], true)
                && ($resultType === 'MARKS' || $total === null) && ($resultType === 'CGPA' || $cgpa === null);
            $appearing = $resultType === 'APPEARING';
            $text = static function (string $name, int $max) use ($record): ?string {
                $value = is_array($record) && is_string($record[$name] ?? null) ? trim($record[$name]) : '';
                return $value === '' || Text::length($value) > $max ? null : $value;
            };
            // A same-sector vocational subject is recorded with its name and sector, and an equivalent qualification
            // with the basis of its equivalence, so the Principal can check them against the certificate on approval.
            $vocationalSubject = $basis === 'VOCATIONAL_SAME_SECTOR' ? $text('vocational_subject', 150) : null;
            $vocationalSector = $basis === 'VOCATIONAL_SAME_SECTOR' ? $text('vocational_sector', 100) : null;
            $equivalence = $basis === 'EQUIVALENT' ? $text('equivalence_basis', 200) : null;
            $optional = static function (string $name, int $max, string $label) use ($record): ?string {
                $value = is_array($record) && is_string($record[$name] ?? null) ? trim($record[$name]) : '';
                if (Text::length($value) > $max) {
                    ApiResponse::error('VALIDATION_FAILED', "{$label}: use {$max} characters or fewer.", 422, ['fields' => ['qualifications' => "{$label}: use {$max} characters or fewer."]]);
                }
                return $value === '' ? null : $value;
            };
            $rollCode = $optional('roll_code', 20, 'Roll code');
            $grade = $resultType === 'GRADE' ? $optional('grade', 20, 'Grade') : null;
            $levelName = $level === 'OTHER' ? $optional('qualification_name', 100, 'Name of the qualification') : null;
            if ($level === 'OTHER' && $levelName === null) {
                ApiResponse::error('VALIDATION_FAILED', 'Enter the name of the Other qualification.', 422, ['fields' => ['qualifications' => 'Enter the name of the Other qualification.']]);
            }
            $subjects = self::subjectMarks(is_array($record) ? ($record['subject_marks'] ?? null) : null);
            if (($basis === 'VOCATIONAL_SAME_SECTOR' && ($vocationalSubject === null || $vocationalSector === null))
                || ($basis === 'EQUIVALENT' && $equivalence === null)) {
                ApiResponse::error('VALIDATION_FAILED', 'Give the vocational subject and its sector, or the basis of the equivalent qualification.', 422,
                    ['fields' => ['qualifications' => 'Vocational subject and sector, or the equivalence basis, are required.']]);
            }
            if (is_string($level) && isset(self::QUALIFICATION_MIN_AGE[$level]) && $passing !== false
                && $passing < (int) substr($dob, 0, 4) + self::QUALIFICATION_MIN_AGE[$level]) {
                $firstYear = (int) substr($dob, 0, 4) + self::QUALIFICATION_MIN_AGE[$level];
                $lastYear = $year + (int) ($resultType === 'APPEARING');
                $text = self::QUALIFICATION_LABEL[$level] . ': ' . ($firstYear > $lastYear
                    ? 'Check the date of birth. The applicant is too young for this examination.'
                    : "Passing year must be between {$firstYear} and {$lastYear}.");
                ApiResponse::error('VALIDATION_FAILED', $text, 422, ['fields' => ['qualifications' => $text]]);
            }
            if ($resultType === 'MARKS' && $total === null) {
                $text = 'Enter the total and obtained marks, or choose another result type.';
                ApiResponse::error('VALIDATION_FAILED', $text, 422, ['fields' => ['qualifications' => $text]]);
            }
            if ((!isset(self::QUALIFICATION_RANK[$level]) && $level !== 'OTHER') || !in_array($basis, ['SCIENCE_MATHEMATICS', 'VOCATIONAL_SAME_SECTOR', 'EQUIVALENT', 'OTHER'], true)
                || $board === '' || Text::length($board) > 150 || Text::length($institution) > 150 || Text::length($roll) > 50 || Text::length($certificate) > 50
                || $passing === false || $passing < (int) substr($dob, 0, 4) + 8 || $passing > $year + (int) $appearing || !$resultValid) {
                ApiResponse::error('VALIDATION_FAILED', 'Each qualification needs its examination, Science & Maths answer, board and passing year; give marks (obtained not above total) or a CGPA up to 10, as the result type says.', 422,
                    ['fields' => ['qualifications' => 'Complete every qualification record.']]);
            }
            if ($roll === '' && $certificate === '') {
                ApiResponse::error('VALIDATION_FAILED', 'Each qualification needs its roll number or its certificate number.', 422,
                    ['fields' => ['qualifications' => 'Enter the roll number or the certificate number of every qualification.']]);
            }
            if (isset($levels[$level])) {
                ApiResponse::error('DUPLICATE_QUALIFICATION', 'Record each qualification level once.', 422, ['fields' => ['qualifications' => 'Each level can appear only once.']]);
            }
            if ($highest !== null && $level !== 'OTHER' && self::QUALIFICATION_RANK[$level] > self::QUALIFICATION_RANK[$highest]) {
                ApiResponse::error('QUALIFICATION_ABOVE_HIGHEST', 'A qualification record is above the declared highest qualification.', 422,
                    ['fields' => ['highest_qualification' => 'The highest qualification must be at least every recorded qualification.']]);
            }
            // Mathematics / Science passed, as on the marksheet, for a Science-and-Mathematics record only.
            $passed = [];
            foreach (['mathematics_passed', 'science_passed'] as $name) {
                $answer = $basis === 'SCIENCE_MATHEMATICS' && !$appearing ? ($record[$name] ?? null) : null;
                if ($answer !== null && !is_bool($answer)) {
                    ApiResponse::error('VALIDATION_FAILED', 'Say whether Mathematics and Science were passed.', 422,
                        ['fields' => ['qualifications' => 'Say whether Mathematics and Science were passed.']]);
                }
                $passed[$name] = $answer === null ? null : (int) $answer;
            }
            // Same rule as the form: a subject below 30% of its marks cannot be recorded as passed.
            foreach ($subjects === null ? [] : json_decode($subjects, true) as $subject) {
                $key = ['science' => 'science_passed', 'mathematics' => 'mathematics_passed'][mb_strtolower($subject['subject'])] ?? null;
                if ($key !== null && $passed[$key] === 1 && (float) $subject['obtained_marks'] * 100 < 30 * (float) $subject['max_marks']) {
                    $text = ucfirst(mb_strtolower($subject['subject'])) . ': marks below 30% cannot be marked Passed.';
                    ApiResponse::error('VALIDATION_FAILED', $text, 422, ['fields' => ['qualifications' => $text]]);
                }
            }
            // A 10th marksheet shows the Science and Mathematics marks; a trade that needs both subjects asks for them.
            if ($resultType === 'MARKS' && $level === '10TH' && $basis === 'SCIENCE_MATHEMATICS'
                && array_diff(['science', 'mathematics'], array_map(static fn(array $subject): string => mb_strtolower($subject['subject']), $subjects === null ? [] : json_decode($subjects, true))) !== []) {
                $subjectMarksMissing[] = $level;
            }
            $levels[$level] = true;
            $out[] = ['qualification_level' => $level, 'qualification_name' => $levelName, 'subject_basis' => $basis, 'vocational_subject' => $vocationalSubject,
                'vocational_sector' => $vocationalSector, 'equivalence_basis' => $equivalence, 'board_university' => $board, 'institution_name' => $institution === '' ? null : $institution, 'roll_code' => $rollCode, 'roll_number' => $roll === '' ? null : $roll,
                'certificate_number' => $certificate === '' ? null : $certificate,
                'passing_year' => $passing, 'result_type' => $resultType, 'grade' => $grade, 'total_marks' => $total === null ? null : number_format((float) $total, 2, '.', ''),
                'obtained_marks' => $obtained === null ? null : number_format((float) $obtained, 2, '.', ''),
                'cgpa' => $cgpa === null ? null : number_format((float) $cgpa, 2, '.', ''), 'subject_marks' => $subjects, ...$passed];
        }
        $eligibility = $body['eligibility_qualification'] ?? null;
        if (!is_string($eligibility) || !isset($levels[$eligibility])) {
            ApiResponse::error('VALIDATION_FAILED', 'Choose which recorded qualification is used for trade eligibility.', 422,
                ['fields' => ['eligibility_qualification' => 'Choose the qualification used for trade eligibility.']]);
        }
        return [$out, $eligibility, $subjectMarksMissing];
    }

    /**
     * The highest recorded qualification, worked out from the cards: highest level rank first, then (for
     * the equal 12th / Diploma rank) the later passing year, keeping the first card on a tie. This mirrors
     * the admission form's highestValues(); an Other qualification has no known level and does not count.
     */
    public static function highestRecordedQualification(array $qualifications): ?string
    {
        $topLevel = null;
        $topYear = 0;
        foreach ($qualifications as $record) {
            $level = $record['qualification_level'] ?? null;
            if (!is_string($level) || !isset(self::QUALIFICATION_RANK[$level])) continue;
            $year = (int) ($record['passing_year'] ?? 0);
            if ($topLevel === null || self::QUALIFICATION_RANK[$level] > self::QUALIFICATION_RANK[$topLevel]
                || (self::QUALIFICATION_RANK[$level] === self::QUALIFICATION_RANK[$topLevel] && $year > $topYear)) {
                $topLevel = $level;
                $topYear = $year;
            }
        }
        return $topLevel;
    }

    private const SUBJECT_LIMIT = 12;

    /**
     * Optional subject-wise marks of one examination, as on the marksheet: up to 12 subjects, each with its name
     * (unique within the examination), maximum marks and marks obtained. Stored as canonical JSON text, so the stored
     * and submitted records compare as strings (re-admission match, correction history). None given: null.
     */
    private static function subjectMarks(mixed $subjects): ?string
    {
        if ($subjects === null || $subjects === []) return null;
        $fail = static fn(string $text): never => ApiResponse::error('VALIDATION_FAILED', $text, 422, ['fields' => ['qualifications' => $text]]);
        if (!is_array($subjects) || !array_is_list($subjects) || count($subjects) > self::SUBJECT_LIMIT) {
            $fail('Record up to ' . self::SUBJECT_LIMIT . ' subjects for an examination.');
        }
        $out = [];
        $names = [];
        foreach ($subjects as $subject) {
            $name = is_array($subject) && is_string($subject['subject'] ?? null) ? trim($subject['subject']) : '';
            $max = is_array($subject) ? ($subject['max_marks'] ?? null) : null;
            $got = is_array($subject) ? ($subject['obtained_marks'] ?? null) : null;
            if ($name === '' || Text::length($name) > 60 || !is_numeric($max) || !is_numeric($got)) {
                $fail('Each subject needs its name (up to 60 characters), maximum marks and marks obtained.');
            }
            if ((float) $max <= 0 || (float) $max > 999.99 || (float) $got < 0 || (float) $got > (float) $max) {
                $fail("Marks of {$name}: maximum marks more than 0 and at most 999.99, marks obtained not above them.");
            }
            $key = mb_strtolower($name);
            if (isset($names[$key])) $fail("{$name} is listed twice.");
            $names[$key] = true;
            $out[] = ['subject' => $name, 'max_marks' => number_format((float) $max, 2, '.', ''), 'obtained_marks' => number_format((float) $got, 2, '.', '')];
        }
        return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public const QUALIFICATION_RANK = ['8TH' => 1, '10TH' => 2, '12TH' => 3, 'DIPLOMA' => 3, 'GRADUATE_AND_ABOVE' => 4];

    /** Youngest plausible age at passing, by level (the form uses the same table). Other: only birth year + 8. */
    private const QUALIFICATION_MIN_AGE = ['8TH' => 12, '10TH' => 14, '12TH' => 16, 'DIPLOMA' => 17, 'GRADUATE_AND_ABOVE' => 19];
    private const QUALIFICATION_LABEL = ['8TH' => '8th', '10TH' => '10th', '12TH' => '12th', 'DIPLOMA' => 'Diploma', 'GRADUATE_AND_ABOVE' => 'Graduate and Above'];

    private const QUALIFICATION_FIELDS = ['qualification_name', 'subject_basis', 'vocational_subject', 'vocational_sector', 'equivalence_basis',
        'board_university', 'institution_name', 'roll_code', 'roll_number', 'certificate_number', 'passing_year', 'result_type', 'grade', 'total_marks', 'obtained_marks', 'cgpa', 'subject_marks', 'mathematics_passed', 'science_passed'];

    /** @return array<string, array<string, mixed>> keyed by level; removed records only when asked for */
    public function storedQualifications(int $instituteId, int $studentId, bool $withRemoved = false): array
    {
        $rows = $this->db->prepare(
            'SELECT id, qualification_level, ' . implode(', ', self::QUALIFICATION_FIELDS) . ', removed_at
             FROM student_qualifications WHERE institute_id = ? AND student_id = ?' . ($withRemoved ? '' : ' AND removed_at IS NULL') . '
             ORDER BY passing_year, id FOR UPDATE'
        );
        $rows->execute([$instituteId, $studentId]);
        $out = [];
        foreach ($rows->fetchAll() as $row) $out[$row['qualification_level']] = $row;
        return $out;
    }

    public static function qualificationsMatch(array $submitted, array $stored): bool
    {
        if (count($submitted) !== count($stored)) return false;
        foreach ($submitted as $record) {
            $row = $stored[$record['qualification_level']] ?? null;
            // Records saved before the school / college was asked for get it filled in on re-admission.
            if ($row !== null && $row['institution_name'] === null) unset($record['institution_name']);
            // So do the details asked for later: subject results and marks, roll code and result type.
            foreach (['mathematics_passed', 'science_passed', 'subject_marks', 'roll_code', 'result_type', 'grade'] as $name) {
                if ($row !== null && $row[$name] === null) unset($record[$name]);
            }
            if ($row === null || !AdmissionChecks::traineeDetailsMatch($record, $row)) return false;
        }
        return true;
    }

    /**
     * Writes the trainee's qualification records, one per level. Nothing is deleted: a changed record keeps its row,
     * a level no longer listed is marked removed (and restored if listed again), and every change is written to
     * student_qualification_history with its before and after values.
     *
     * @return array<string, int> record id by level
     */
    public function saveQualifications(int $instituteId, int $studentId, array $records, int $actorId, ?int $admissionId): array
    {
        $stored = $this->storedQualifications($instituteId, $studentId, true);
        $snapshot = static fn(array $row): array => array_intersect_key($row, array_flip(self::QUALIFICATION_FIELDS));
        $history = $this->db->prepare(
            'INSERT INTO student_qualification_history (institute_id, student_id, qualification_id, admission_id, qualification_level,
             action, before_values, after_values, actor_user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $log = function (int $id, string $level, string $action, ?array $before, ?array $after) use ($history, $instituteId, $studentId, $admissionId, $actorId): void {
            $history->execute([$instituteId, $studentId, $id, $admissionId, $level, $action,
                $before === null ? null : json_encode($before), $after === null ? null : json_encode($after), $actorId]);
        };
        $columns = self::QUALIFICATION_FIELDS;
        $insert = $this->db->prepare(
            'INSERT INTO student_qualifications (institute_id, student_id, qualification_level, ' . implode(', ', $columns) . ')
             VALUES (?, ?, ?' . str_repeat(', ?', count($columns)) . ')'
        );
        $update = $this->db->prepare(
            'UPDATE student_qualifications SET ' . implode(', ', array_map(static fn($c) => "{$c} = ?", $columns)) . ',
             removed_at = NULL, removed_by = NULL WHERE id = ? AND institute_id = ?'
        );
        $ids = [];
        foreach ($records as $record) {
            $level = $record['qualification_level'];
            $after = $snapshot($record);
            $row = $stored[$level] ?? null;
            if ($row === null) {
                $insert->execute([$instituteId, $studentId, $level, ...array_values($after)]);
                $ids[$level] = (int) $this->db->lastInsertId();
                $log($ids[$level], $level, 'ADDED', null, $after);
                continue;
            }
            $ids[$level] = (int) $row['id'];
            $removed = $row['removed_at'] !== null;
            if ($removed || !AdmissionChecks::traineeDetailsMatch($after, $row)) {
                $update->execute([...array_values($after), $row['id'], $instituteId]);
                $log((int) $row['id'], $level, $removed ? 'RESTORED' : 'CHANGED', $snapshot($row), $after);
            }
        }
        $remove = $this->db->prepare('UPDATE student_qualifications SET removed_at = UTC_TIMESTAMP(), removed_by = ? WHERE id = ? AND institute_id = ?');
        foreach (array_diff_key($stored, $ids) as $level => $row) {
            if ($row['removed_at'] !== null) continue;
            $remove->execute([$actorId, $row['id'], $instituteId]);
            $log((int) $row['id'], (string) $level, 'REMOVED', $snapshot($row), null);
        }
        return $ids;
    }
}
