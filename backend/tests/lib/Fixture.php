<?php
declare(strict_types=1);

/**
 * Seeds a throwaway test database with what the institute workflow needs before its first admission: roles, users and
 * their institute permissions, a CTS trade, shift, affiliated trade unit, ITSU, an ACTIVE intake, batch and Course Year 1
 * plan. All dates are relative to today, so the suite keeps working as the calendar moves on: the admission window is
 * open now, and Course Year 1 training has already ended so its AITT result can be recorded.
 */
final class Fixture
{
    public const PASSWORD = 'Test-Password-2026!';

    /** Users and the permission codes of their membership in institute A (institute B has its own Principal). */
    public const USERS = [
        'principal_a' => ['PRINCIPAL', 'A', [
            'institute.view', 'institute.manage', 'admission.view', 'admission.manage', 'admission.portal', 'batch.manage',
            'examination.view', 'examination.manage', 'fees.view', 'fees.manage',
            'masters.manage', 'users.manage', 'units.manage', 'batch.status', 'admission.review', 'examination.correct',
            'certificate.issue', 'fees.approve', 'fees.sensitive',
        ]],
        // An Administrator with every permission an Administrator can hold.
        'admin_full' => ['ADMINISTRATOR', 'A', [
            'institute.view', 'institute.manage', 'admission.view', 'admission.manage', 'admission.portal', 'batch.manage',
            'examination.view', 'examination.manage', 'fees.view', 'fees.manage',
        ]],
        // Only "View institute": must not see the trainee register.
        'admin_view' => ['ADMINISTRATOR', 'A', ['institute.view']],
        // Exam staff: sees trainees through the exam screen only.
        'admin_exam' => ['ADMINISTRATOR', 'A', ['institute.view', 'examination.view']],
        // An Administrator holding Principal-only codes in the database (e.g. hand-edited): they must still be ignored.
        'admin_forged' => ['ADMINISTRATOR', 'A', ['institute.view', 'admission.review', 'certificate.issue', 'fees.approve', 'fees.sensitive']],
        'principal_b' => ['PRINCIPAL', 'B', ['institute.view', 'admission.view', 'admission.manage', 'examination.view', 'fees.view', 'fees.manage', 'admission.review']],
    ];

    public array $ids = [];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function day(int $offset): string
    {
        return (new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')))->modify(sprintf('%+d days', $offset))->format('Y-m-d');
    }

    public function seed(): void
    {
        $pdo = $this->pdo;
        $pdo->exec("INSERT INTO roles (code, name, status) VALUES ('PRINCIPAL', 'Principal', 'ACTIVE'), ('ADMINISTRATOR', 'Administrator', 'ACTIVE')");
        $roles = $pdo->query('SELECT code, id FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR);

        foreach (['A' => '10001', 'B' => '10002'] as $key => $mis) {
            $pdo->prepare("INSERT INTO institutes (official_name, mis_code, address_line, village_city, district, pin_code, status)
                           VALUES (?, ?, 'Main Road', 'Patna', 'Patna', '800001', 'ACTIVE')")
                ->execute(["Test Private ITI {$key}", "PR{$mis}"]);
            $this->ids['institute'][$key] = (int) $pdo->lastInsertId();
        }

        $hash = password_hash(self::PASSWORD, PASSWORD_ARGON2ID);
        foreach (self::USERS as $username => [$role, $institute, $permissions]) {
            $pdo->prepare("INSERT INTO users (username, email, password_hash, status, must_change_password, email_verified_at, password_changed_at)
                           VALUES (?, ?, ?, 'ACTIVE', 0, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))")
                ->execute([$username, "{$username}@example.test", $hash]);
            $userId = (int) $pdo->lastInsertId();
            $this->ids['user'][$username] = $userId;
            $pdo->prepare("INSERT INTO user_institute_roles (user_id, institute_id, role_id, status, granted_at) VALUES (?, ?, ?, 'ACTIVE', UTC_TIMESTAMP(6))")
                ->execute([$userId, $this->ids['institute'][$institute], $roles[$role]]);
            $membershipId = (int) $pdo->lastInsertId();
            $grant = $pdo->prepare('INSERT INTO user_institute_permissions (membership_id, permission_code, granted_at) VALUES (?, ?, UTC_TIMESTAMP(6))');
            foreach ($permissions as $code) $grant->execute([$membershipId, $code]);
        }

        // One-year trade: Course Year 1 only. Entry: 10th pass, any subjects, minimum age 14.
        $pdo->exec("INSERT INTO cts_trades (trade_name, dgt_trade_code, duration_months, unit_strength, entry_qualification,
                        minimum_age_years, entry_qualification_level, entry_subject_rule, status)
                    VALUES ('Test Welder', 'TW01', 12, 24, '10th class passed', 14, '10TH', 'ANY', 'ACTIVE')");
        $this->ids['trade'] = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO shifts (shift_number, shift_name, status) VALUES (1, 'Shift 1', 'ACTIVE')");
        $shifts = $pdo->query('SELECT shift_number, id FROM shifts')->fetchAll(PDO::FETCH_KEY_PAIR);
        $pdo->exec("INSERT INTO academic_sessions (session_year, session_code) VALUES (2024, '82024')");
        $sessionId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO academic_intakes (academic_session_id, training_pattern, admission_start_date, admission_end_date,
                           training_start_date, training_period_end_date, status, source_order_reference)
                       VALUES (?, 'REGULAR', ?, ?, ?, ?, 'ACTIVE', 'Test calendar order')")
            ->execute([$sessionId, self::day(-120), self::day(30), self::day(-100), self::day(-20)]);
        $intakeId = (int) $pdo->lastInsertId();

        foreach (['A', 'B'] as $key) {
            $institute = $this->ids['institute'][$key];
            $pdo->prepare("INSERT INTO trade_units (institute_id, cts_trade_id, unit_number, affiliation_order_number, affiliation_status, status)
                           VALUES (?, ?, 1, 'DGT/AFF/TEST/1', 'AFFILIATED', 'ACTIVE')")->execute([$institute, $this->ids['trade']]);
            $unitId = (int) $pdo->lastInsertId();
            $pdo->prepare("INSERT INTO itsu_register (institute_id, trade_unit_id, shift_id, is_dst_affiliated, status) VALUES (?, ?, ?, 0, 'ACTIVE')")
                ->execute([$institute, $unitId, $shifts[1]]);
            $this->ids['batch'][$key] = $this->batch($institute, (int) $pdo->lastInsertId(), $intakeId, "TW-2024-{$key}");
        }
    }

    private function batch(int $institute, int $itsuId, int $intakeId, string $code): int
    {
        $this->pdo->prepare("INSERT INTO batches (institute_id, itsu_register_id, academic_intake_id, batch_code, status) VALUES (?, ?, ?, ?, 'ACTIVE')")
            ->execute([$institute, $itsuId, $intakeId, $code]);
        $batchId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO batch_course_years (institute_id, batch_id, course_year, academic_intake_id, planning_status, training_start_date, expected_end_date)
                       VALUES (?, ?, 1, ?, 'CONFIRMED', ?, ?)")
            ->execute([$institute, $batchId, $intakeId, self::day(-100), self::day(-20)]);
        return $batchId;
    }

    /** A complete, valid admission application for the seeded batch; $n keeps mobile and email unique. */
    public static function application(int $batchId, int $n): array
    {
        return [
            'batch_id' => $batchId,
            'dgt_session_code' => '82024',
            'admitted_on' => self::day(-60),
            'trainee_type' => 'TRAINEE',
            'is_dual_mode' => false,
            'student' => [
                'full_name' => 'Test Trainee ' . self::letters($n),
                'mobile_number' => (string) (9876500000 + $n),
                'email' => "trainee{$n}@example.test",
                'gender' => 'MALE',
                'date_of_birth' => '2006-01-15',
                'father_guardian_name' => 'Test Father',
                'mother_name' => 'Test Mother',
                'category' => 'GENERAL',
                'highest_qualification' => '10TH',
                'has_disability' => false,
                'economically_weaker_section' => false,
                'perm_address_line' => 'House 1', 'perm_village_city' => 'Patna', 'perm_district' => 'Patna',
                'perm_state' => 'Bihar', 'perm_pin_code' => '800001',
                'corr_same_as_permanent' => true,
            ],
            'qualifications' => [[
                'qualification_level' => '10TH', 'subject_basis' => 'SCIENCE_MATHEMATICS',
                'board_university' => 'BSEB', 'roll_number' => 'R' . $n, 'passing_year' => 2022,
            ]],
            'eligibility_qualification' => '10TH',
            'admission_undertaking' => true,
            'declaration' => ['accepted' => true, 'declared_by' => 'APPLICANT', 'declared_by_name' => 'Test Trainee'],
        ];
    }

    /** Names allow letters only, so a number becomes letters: 0 -> A, 27 -> BB. */
    private static function letters(int $n): string
    {
        $out = '';
        do { $out = chr(65 + $n % 26) . $out; $n = intdiv($n, 26) - 1; } while ($n >= 0);
        return $out;
    }
}
