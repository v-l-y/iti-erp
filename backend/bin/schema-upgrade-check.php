<?php
declare(strict_types=1);

// Read-only preflight for consolidated schema table inventory and critical definitions.
// Never applies migrations or changes student/financial records.
// --baseline: when every definition is present, also record the baseline that migrate.php continues from.
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}
require_once __DIR__ . '/../src/Core/bootstrap.php';
require_once __DIR__ . '/../src/Core/Migrations.php';
$recordBaseline = in_array('--baseline', $argv, true);

try {
    $db = Database::connection();
    $schema = file_get_contents(__DIR__ . '/../database/baseline.sql');
    if ($schema === false || preg_match_all('/^CREATE TABLE\s+`?([A-Za-z0-9_]+)`?/mi', $schema, $matches) === false) {
        throw new RuntimeException('Could not read the consolidated schema table list.');
    }
    $expectedTables = array_values(array_unique($matches[1]));
    $actualTables = $db->query(
        'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
    )->fetchAll(PDO::FETCH_COLUMN);
    $missingTables = array_values(array_diff($expectedTables, $actualTables));
    $allGood = $missingTables === [];
    echo ($allGood ? '[OK] ' : '[UPGRADE NEEDED] ')
        . 'schema table inventory (' . count($expectedTables) . ' expected)'
        . ($missingTables ? ': missing ' . implode(', ', $missingTables) : '') . PHP_EOL;

    $indexQuery = $db->prepare(
        'SELECT INDEX_NAME, COLUMN_NAME, NON_UNIQUE, SEQ_IN_INDEX
         FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
         ORDER BY INDEX_NAME, SEQ_IN_INDEX'
    );
    $indexQuery->execute(['students']);
    $indexes = [];
    foreach ($indexQuery->fetchAll() as $row) {
        $name = (string) $row['INDEX_NAME'];
        $indexes[$name]['columns'][] = (string) $row['COLUMN_NAME'];
        $indexes[$name]['non_unique'] = (int) $row['NON_UNIQUE'];
    }
    $indexChecks = [
        'uq_student_mobile' => [0, ['mobile_number']],
        'uq_student_email' => [0, ['email']],
        'uq_student_uid' => [0, ['institute_id', 'uid_hash']],
        'uq_student_apaar' => [0, ['institute_id', 'apaar_id']],
    ];
    foreach ($indexChecks as $name => [$nonUnique, $columns]) {
        $good = isset($indexes[$name])
            && $indexes[$name]['non_unique'] === $nonUnique
            && $indexes[$name]['columns'] === $columns;
        echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . $name . PHP_EOL;
        $allGood = $allGood && $good;
    }

    $columnQuery = $db->prepare(
        'SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $columnQuery->execute(['fee_payments']);
    $paymentCols = [];
    foreach ($columnQuery->fetchAll() as $row) {
        $paymentCols[$row['COLUMN_NAME']] = $row['COLUMN_TYPE'];
    }
    foreach (['idempotency_key', 'request_fingerprint', 'posting_balance'] as $name) {
        $good = isset($paymentCols[$name]);
        echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'fee_payments.' . $name . PHP_EOL;
        $allGood = $allGood && $good;
    }
    $indexQuery->execute(['fee_payments']);
    $paymentIndexes = [];
    foreach ($indexQuery->fetchAll() as $row) {
        $name = (string) $row['INDEX_NAME'];
        $paymentIndexes[$name]['columns'][] = (string) $row['COLUMN_NAME'];
        $paymentIndexes[$name]['non_unique'] = (int) $row['NON_UNIQUE'];
    }
    $good = isset($paymentIndexes['uq_payment_idempotency'])
        && $paymentIndexes['uq_payment_idempotency']['non_unique'] === 0
        && $paymentIndexes['uq_payment_idempotency']['columns'] === ['institute_id', 'idempotency_key'];
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'fee_payments.uq_payment_idempotency' . PHP_EOL;
    $allGood = $allGood && $good;
    $paymentKeyNullability = $db->prepare(
        "SELECT IS_NULLABLE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fee_payments' AND COLUMN_NAME = 'idempotency_key'"
    );
    $paymentKeyNullability->execute();
    $good = $paymentKeyNullability->fetchColumn() === 'NO';
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'fee_payments.idempotency_key NOT NULL' . PHP_EOL;
    $allGood = $allGood && $good;

    $columnQuery->execute(['fee_due_updates']);
    $dueCols = [];
    foreach ($columnQuery->fetchAll() as $row) {
        $dueCols[$row['COLUMN_NAME']] = $row['COLUMN_TYPE'];
    }
    $source = (string) ($dueCols['change_source'] ?? '');
    $good = str_contains($source, "'WAIVER'") && str_contains($source, "'ADJUSTMENT'");
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'fee_due_updates.change_source' . PHP_EOL;
    $allGood = $allGood && $good;

    $columnQuery->execute(['admissions']);
    $admissionColumns = $columnQuery->fetchAll(PDO::FETCH_COLUMN);
    foreach (['portal_status', 'portal_reference', 'portal_updated_at', 'portal_updated_by'] as $name) {
        $good = in_array($name, $admissionColumns, true);
        echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . "admissions.{$name}" . PHP_EOL;
        $allGood = $allGood && $good;
    }
    // The State Registration Number is recorded with the portal upload, not on the application (04.12.2026).
    $srnQuery = $db->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='admissions' AND COLUMN_NAME='state_registration_number'");
    $good = $srnQuery->fetchColumn() === 'YES'
        && (bool) $db->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='admissions' AND CONSTRAINT_NAME='chk_admission_portal_srn'")->fetchColumn();
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'admissions.state_registration_number optional until portal upload' . ($good ? '' : ' (bin/upgrade-admission-srn-optional.php)') . PHP_EOL;
    $allGood = $allGood && $good;
    $good = (bool) $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='student_qualifications'")->fetchColumn()
        && (int) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND ((TABLE_NAME='students' AND COLUMN_NAME IN ('perm_pin_code','corr_same_as_permanent','apaar_consent')) OR (TABLE_NAME='admissions' AND COLUMN_NAME IN ('application_number','eligibility_qualification_id','declared_on')))")->fetchColumn() === 6
        && $db->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='students' AND COLUMN_NAME='email'")->fetchColumn() === 'YES'
        && (bool) $db->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='admissions' AND CONSTRAINT_NAME='fk_admission_eligibility_qualification'")->fetchColumn();
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'final admission form fields (address, qualifications, declaration)' . ($good ? '' : ' (bin/upgrade-admission-form-baseline.php)') . PHP_EOL;
    $allGood = $allGood && $good;
    // Aadhaar encrypted, qualification history and eligibility verification (admission review, 04.12.2026).
    $good = (int) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND ((TABLE_NAME='students' AND COLUMN_NAME IN ('uid_cipher','uid_hash','uid_last4')) OR (TABLE_NAME='student_qualifications' AND COLUMN_NAME IN ('vocational_subject','equivalence_basis','removed_at')) OR (TABLE_NAME='admissions' AND COLUMN_NAME IN ('eligibility_verified_by','eligibility_verified_on')))")->fetchColumn() === 8
        && !(bool) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='students' AND COLUMN_NAME='uid_number'")->fetchColumn()
        && (bool) $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='student_qualification_history'")->fetchColumn()
        && (bool) $db->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='student_certificates' AND CONSTRAINT_NAME='uq_certificate_number'")->fetchColumn();
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'Aadhaar encrypted, qualification history, eligibility verification, certificate number unique' . ($good ? '' : ' (bin/upgrade-admission-review-fixes.php)') . PHP_EOL;
    $allGood = $allGood && $good;
    // Mathematics/Science result and roll-number exception on qualification records (admission Phase 2, 04.12.2026).
    $good = (int) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='student_qualifications' AND COLUMN_NAME IN ('mathematics_passed','science_passed','roll_number_absent_reason')")->fetchColumn() === 3
        && $db->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='student_qualifications' AND COLUMN_NAME='roll_number'")->fetchColumn() === 'YES'
        && (int) $db->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='student_qualifications' AND CONSTRAINT_NAME IN ('chk_student_qualification_roll','chk_student_qualification_subjects')")->fetchColumn() === 2;
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'qualification Mathematics/Science result and roll-number exception' . ($good ? '' : ' (bin/upgrade-admission-qualification-evidence.php)') . PHP_EOL;
    $allGood = $allGood && $good;
    // School / college on qualification records (admission form review, 04.12.2026).
    $good = (bool) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='student_qualifications' AND COLUMN_NAME='institution_name'")->fetchColumn();
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'qualification school / college' . ($good ? '' : ' (bin/upgrade-qualification-institution.php)') . PHP_EOL;
    $allGood = $allGood && $good;
    // Optional subject-wise marks on qualification records (admission form review, 04.12.2026).
    $good = (bool) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='student_qualifications' AND COLUMN_NAME='subject_marks'")->fetchColumn()
        && (bool) $db->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='student_qualifications' AND CONSTRAINT_NAME='chk_student_qualification_subject_marks'")->fetchColumn();
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'qualification subject-wise marks' . ($good ? '' : ' (bin/upgrade-qualification-subject-marks.php)') . PHP_EOL;
    $allGood = $allGood && $good;
    // CGPA and certificate number on qualification records (owner's instruction, 11.12.2026).
    $good = (int) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='student_qualifications' AND COLUMN_NAME IN ('cgpa','certificate_number')")->fetchColumn() === 2
        && (int) $db->query("SELECT COUNT(*) FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND (CONSTRAINT_NAME='chk_student_qualification_cgpa' OR (CONSTRAINT_NAME='chk_student_qualification_roll' AND CHECK_CLAUSE LIKE '%certificate_number%'))")->fetchColumn() === 2;
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'qualification CGPA and certificate number' . ($good ? '' : ' (bin/upgrade-qualification-cgpa-certificate.php)') . PHP_EOL;
    $allGood = $allGood && $good;
    // Qualification card: OTHER, roll code, result type and grade (owner's instruction, 12.12.2026).
    $good = (int) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND ((TABLE_NAME='student_qualifications' AND COLUMN_NAME IN ('qualification_name','roll_code','result_type','grade')) OR (TABLE_NAME IN ('student_qualifications','student_qualification_history') AND COLUMN_NAME='qualification_level' AND COLUMN_TYPE LIKE '%OTHER%') OR (TABLE_NAME='students' AND COLUMN_NAME='highest_qualification' AND IS_NULLABLE='YES'))")->fetchColumn() === 7
        && (int) $db->query("SELECT COUNT(*) FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME IN ('chk_student_qualification_result','chk_student_qualification_name')")->fetchColumn() === 2;
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'qualification card' . ($good ? '' : ' (bin/upgrade-qualification-card.php)') . PHP_EOL;
    $allGood = $allGood && $good;
    // Consent form of a minor's APAAR ID (admission form review, 11.12.2026).
    $good = (int) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='students' AND COLUMN_NAME IN ('apaar_consent_form_reference','apaar_consent_signed_at','apaar_consent_signed_by')")->fetchColumn() === 3;
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'students APAAR consent form (under 18)' . ($good ? '' : ' (bin/upgrade-apaar-consent-form.php)') . PHP_EOL;
    $allGood = $allGood && $good;
    // Retired with the NCVT MIS seat matrix screen (03.12.2026).
    $columnQuery->execute(['itsu_register']);
    $good = !in_array('instructor_name', $columnQuery->fetchAll(PDO::FETCH_COLUMN), true);
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'itsu_register.instructor_name removed' . ($good ? '' : ' (bin/upgrade-remove-itsu-instructor.php)') . PHP_EOL;
    $allGood = $allGood && $good;



    foreach ([
        'academic_sessions' => ['session_year', 'session_code'],
        'academic_intakes' => ['academic_session_id'],
        'batch_course_years' => ['academic_intake_id'],
        'batch_course_year_date_history' => ['previous_academic_intake_id', 'new_academic_intake_id', 'change_source'],
        'cts_trades' => ['entry_qualification', 'entry_subjects', 'minimum_age_years', 'maximum_age_years', 'entry_qualification_level', 'entry_subject_rule'],
        'student_exam_attempts' => ['attendance_percentage', 'attendance_relaxation_reason'],
        'student_fee_accounts' => ['opening_reason'],
    ] as $table => $names) {
        $columnQuery->execute([$table]);
        $tableColumns = $columnQuery->fetchAll(PDO::FETCH_COLUMN);
        foreach ($names as $name) {
            $good = in_array($name, $tableColumns, true);
            $script = ['academic_sessions' => ' (bin/upgrade-academic-sessions.php)', 'academic_intakes' => ' (bin/upgrade-academic-sessions.php)',
                'batch_course_years' => ' (bin/upgrade-course-year-intakes.php)', 'batch_course_year_date_history' => ' (bin/upgrade-course-year-intakes.php)', 'student_fee_accounts' => ' (bin/upgrade-fee-account-recovery.php)'][$table]
                ?? (in_array($name, ['maximum_age_years', 'entry_qualification_level', 'entry_subject_rule'], true) ? ' (bin/upgrade-trade-entry-text.php)' : ' (bin/upgrade-regulatory-schema.php)');
            echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . "{$table}.{$name}" . ($good ? '' : $script) . PHP_EOL;
            $allGood = $allGood && $good;
        }
    }

    foreach (['academic_sessions' => ['uq_academic_session_year' => 'session_year', 'uq_academic_session_code' => 'session_code'], 'academic_intakes' => ['uq_academic_intake_session_pattern' => 'academic_session_id,training_pattern']] as $table => $required) {
        $indexQuery->execute([$table]);
        $actual = [];
        foreach ($indexQuery->fetchAll() as $row) {
            if ((int) $row['NON_UNIQUE'] === 0) $actual[$row['INDEX_NAME']][] = $row['COLUMN_NAME'];
        }
        foreach ($required as $name => $columns) {
            $good = implode(',', $actual[$name] ?? []) === $columns;
            echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . "$table.$name" . PHP_EOL;
            $allGood = $allGood && $good;
        }
    }
    $good = (bool) $db->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='academic_intakes' AND COLUMN_NAME='academic_session_id' AND REFERENCED_TABLE_NAME='academic_sessions' AND REFERENCED_COLUMN_NAME='id'")->fetchColumn();
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'academic_intakes session foreign key' . PHP_EOL;
    $allGood = $allGood && $good;

    $textType = $db->query("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='cts_trades' AND COLUMN_NAME='entry_qualification'")->fetchColumn();
    $good = $textType === 'varchar';
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'cts_trades.entry_qualification holds syllabus text' . ($good ? '' : ' (bin/upgrade-trade-entry-text.php)') . PHP_EOL;
    $allGood = $allGood && $good;

    // Admission form = the 22 SIDH upload fields: the extra trainee/admission columns are gone and category has four values.
    $columnQuery->execute(['students']);
    $studentColumns = $columnQuery->fetchAll(PDO::FETCH_COLUMN);
    $columnQuery->execute(['admissions']);
    $admissionColumns = $columnQuery->fetchAll(PDO::FETCH_COLUMN);
    $extra = array_merge(array_intersect(['address_line', 'address_district', 'address_state', 'address_pin_code', 'tenth_board',
        'tenth_roll_number', 'tenth_passing_year', 'tenth_marks_percentage', 'tenth_science_mathematics', 'tenth_subject_basis'], $studentColumns),
        array_intersect(['recorded_admission_reference', 'active_admission_undertaking_received'], $admissionColumns));
    $categoryType = (string) $db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='students' AND COLUMN_NAME='category'")->fetchColumn();
    $good = $extra === [] && $categoryType === "enum('GENERAL','OBC','SC','ST')";
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'admission form holds only the 22 official fields' . ($good ? '' : ' (bin/upgrade-admission-official-fields.php)') . PHP_EOL;
    $allGood = $allGood && $good;

    // Admission form v2 (9 December 2026): all 33 columns added by upgrade-admission-form-v2.php.
    $v2Columns = [
        'students' => ['full_name_hindi', 'guardian_name', 'marital_status', 'blood_group', 'nationality', 'religion',
            'aadhaar_not_available', 'alternate_mobile', 'perm_post_office', 'perm_police_station', 'corr_post_office',
            'corr_police_station', 'pwd_percentage', 'udid_number', 'bank_account_holder', 'bank_name', 'bank_ifsc', 'bank_account_number'],
        'admissions' => ['admission_source', 'iticat_roll_number', 'iticat_rank', 'iticat_registration_number',
            'allotment_letter_number', 'allotment_round', 'caste_certificate_authority', 'ews_certificate_number',
            'residential_certificate_number', 'other_quota', 'other_quota_detail', 'medical_fitness_certified',
            'hostel_required', 'anti_ragging_undertaking', 'declared_place'],
    ];
    $v2Expected = 0;
    $v2Missing = [];
    foreach ($v2Columns as $table => $names) {
        $v2Expected += count($names);
        $columnQuery->execute([$table]);
        $presentColumns = $columnQuery->fetchAll(PDO::FETCH_COLUMN);
        // Migrations 0005 and 0006 replaced the clear number with bank_account_cipher.
        if (in_array('bank_account_cipher', $presentColumns, true)) $presentColumns[] = 'bank_account_number';
        foreach (array_diff($names, $presentColumns) as $missingName) $v2Missing[] = "{$table}.{$missingName}";
    }
    $good = $v2Expected === 33 && $v2Missing === [];
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'admission form v2 columns (' . $v2Expected . ')'
        . ($good ? '' : ': missing ' . implode(', ', $v2Missing) . ' (bin/upgrade-admission-form-v2.php)') . PHP_EOL;
    $allGood = $allGood && $good;

    // Admission document details and previous ITI / CTS training history (17 December 2026).
    $documentColumns = ['ews_certificate_issue_date', 'ews_certificate_authority',
        'residential_certificate_issue_date', 'residential_certificate_authority',
        'medical_certificate_number', 'medical_certificate_issue_date', 'medical_certificate_issuer',
        'tc_certificate_number', 'tc_certificate_issue_date', 'tc_certificate_issuing_school',
        'previous_iti_training', 'previous_iti_name', 'previous_iti_trade', 'previous_iti_session', 'previous_iti_enrolment_number'];
    $columnQuery->execute(['admissions']);
    $documentMissing = array_values(array_diff($documentColumns, $columnQuery->fetchAll(PDO::FETCH_COLUMN)));
    $good = $documentMissing === [];
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'admission document details and previous ITI / CTS training columns (' . count($documentColumns) . ')'
        . ($good ? '' : ': missing ' . implode(', ', $documentMissing) . ' (bin/upgrade-admission-document-details.php)') . PHP_EOL;
    $allGood = $allGood && $good;

    // Seat freed by a withdrawal or cancellation while admissions were open (17 December 2026).
    $columnQuery->execute(['enrollments']);
    $good = in_array('seat_released', $columnQuery->fetchAll(PDO::FETCH_COLUMN), true);
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'enrollments.seat_released'
        . ($good ? '' : ' (bin/upgrade-enrollment-seat-release.php)') . PHP_EOL;
    $allGood = $allGood && $good;

    // Withdrawing/cancelling an enrollment releases its ITICAT roll for a later re-admission (18 December 2026).
    $rollColumns = $db->query(
        "SELECT COLUMN_NAME, GENERATION_EXPRESSION FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admissions'
           AND COLUMN_NAME IN ('iticat_roll_released', 'iticat_active_roll')"
    )->fetchAll(PDO::FETCH_KEY_PAIR);
    $rollIndex = (int) $db->query(
        "SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admissions'
           AND INDEX_NAME = 'uq_admission_active_iticat_roll'"
    )->fetchColumn();
    $good = array_key_exists('iticat_roll_released', $rollColumns) && array_key_exists('iticat_active_roll', $rollColumns)
        && str_contains(strtolower((string) $rollColumns['iticat_active_roll']), 'iticat_roll_released')
        && $rollIndex > 0;
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'ITICAT roll released when enrollment is withdrawn/cancelled'
        . ($good ? '' : ' (bin/upgrade-admission-iticat-roll-release.php)') . PHP_EOL;
    $allGood = $allGood && $good;

    // Admissions quota columns written by every create/resubmit (Bihar reservation upgrade).
    $columnQuery->execute(['admissions']);
    $quotaColumns = array_values(array_intersect(['quota_type_applied', 'non_domicile_quota_flag'], $columnQuery->fetchAll(PDO::FETCH_COLUMN)));
    $good = count($quotaColumns) === 2;
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'admissions quota category and non-domicile flag'
        . ($good ? '' : ' (bin/upgrade-bihar-reservation.php)') . PHP_EOL;
    $allGood = $allGood && $good;

    $columnQuery->execute(['users']);
    $userCols = [];
    foreach ($columnQuery->fetchAll() as $row) {
        $userCols[$row['COLUMN_NAME']] = true;
    }
    foreach (['username', 'must_change_password'] as $name) {
        $good = isset($userCols[$name]);
        echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'users.' . $name . PHP_EOL;
        $allGood = $allGood && $good;
    }

    // Bihar reservation category and domicile beside the SIDH category (5 December 2026).
    $stateCols = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='students' AND COLUMN_NAME IN ('state_reservation_category','bihar_domicile')")->fetchAll(PDO::FETCH_COLUMN);
    $good = count($stateCols) === 2;
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'students Bihar reservation category and domicile' . ($good ? '' : ' (bin/upgrade-bihar-reservation.php)') . PHP_EOL;
    $allGood = $allGood && $good;

    // Cancelled fee requests keep their reason (fee workflow review).
    $cancelColumns = (int) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME IN ('cancelled_reason','cancelled_by','cancelled_at') AND TABLE_NAME IN ('fee_refunds','fee_payment_reversals')")->fetchColumn();
    $reversalStatus = (string) $db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fee_payment_reversals' AND COLUMN_NAME='status'")->fetchColumn();
    $cancelConstraints = (int) $db->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME IN ('fk_fee_refund_cancelled_by','fk_fee_reversal_cancelled_by')")->fetchColumn();
    $good = $cancelColumns === 6 && str_contains($reversalStatus, "'CANCELLED'") && $cancelConstraints === 2;
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'fee refund and reversal cancellation state' . ($good ? '' : ' (bin/upgrade-fee-cancelled-state.php)') . PHP_EOL;
    $allGood = $allGood && $good;

    // Rejecting a fee request records the Principal's reason (17 December 2026).
    $decisionColumns = (int) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME='decision_reason' AND TABLE_NAME IN ('student_fee_charge_adjustments','fee_waivers','fee_refunds','fee_payment_reversals')")->fetchColumn();
    $good = $decisionColumns === 4;
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'fee request decision reason' . ($good ? '' : ' (bin/upgrade-fee-decision-reason.php)') . PHP_EOL;
    $allGood = $allGood && $good;

    // Admission / enrollment state separation (16 December 2026): provisional enrollment and official stages.
    $portalType = (string) $db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='admissions' AND COLUMN_NAME='portal_status'")->fetchColumn();
    $historyPortalType = (string) $db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='admission_portal_history' AND COLUMN_NAME='portal_status'")->fetchColumn();
    $returnCols = (int) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND ((TABLE_NAME='admissions' AND COLUMN_NAME='portal_return_stage') OR (TABLE_NAME='admission_portal_history' AND COLUMN_NAME='return_stage'))")->fetchColumn();
    $good = $returnCols === 2
        && str_contains($portalType, "'DET_UPLOADED'") && !str_contains($portalType, "'MIGRATED'")
        && str_contains($historyPortalType, "'DET_UPLOADED'") && !str_contains($historyPortalType, "'MIGRATED'")
        && (int) $db->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME IN ('chk_admission_portal_return','chk_admission_portal_srn') AND TABLE_NAME='admissions'")->fetchColumn() === 2;
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'admission official stages DET uploaded and return source' . ($good ? '' : ' (bin/upgrade-admission-enrollment-states.php)') . PHP_EOL;
    $allGood = $allGood && $good;
    $enrollmentType = (string) $db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='enrollments' AND COLUMN_NAME='status'")->fetchColumn();
    $enrollmentCols = (int) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='enrollments' AND COLUMN_NAME IN ('confirmed_at','confirmed_by','live_student_id')")->fetchColumn();
    $enrollmentConstraints = (int) $db->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='enrollments' AND CONSTRAINT_NAME IN ('chk_enrollment_confirmation','fk_enrollment_confirmed_by','uq_enrollment_live_student')")->fetchColumn();
    $endClause = (string) $db->query("SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME='chk_enrollment_end'")->fetchColumn();
    $good = str_contains($enrollmentType, "'PROVISIONAL'") && $enrollmentCols === 3 && $enrollmentConstraints === 3 && str_contains($endClause, 'PROVISIONAL');
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'provisional enrollment, confirmation evidence and live-trainee guard' . ($good ? '' : ' (bin/upgrade-admission-enrollment-states.php)') . PHP_EOL;
    $allGood = $allGood && $good;

    // Review hardening: NULL-safe student checks and the portal state invariants AdmissionPortalPolicy assumes.
    // Looked up by name only: MySQL's CHECK_CONSTRAINTS has no TABLE_NAME, and these names occur once in the schema.
    $clause = static function (string $name) use ($db): string {
        $stmt = $db->prepare('SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ?');
        $stmt->execute([$name]);
        $value = $stmt->fetchColumn();
        // MySQL prints a text value inside a check as _utf8mb4\'X\'; MariaDB prints 'X'.
        return $value === false ? '' : str_replace(['_utf8mb4', '\\'], '', (string) $value);
    };
    $uidClause = $clause('chk_student_uid');
    $apaarClause = $clause('chk_student_apaar');
    $marksClause = $clause('chk_student_qualification_marks');
    $strictClauses = preg_match('/uid_hash`?\s+is\s+not\s+null/i', $uidClause) === 1
        && preg_match('/uid_last4`?\s+is\s+not\s+null/i', $uidClause) === 1
        && preg_match('/apaar_consent`?\s+is\s+not\s+null/i', $apaarClause) === 1
        && preg_match('/total_marks`?\s+is\s+not\s+null/i', $marksClause) === 1
        && preg_match('/obtained_marks`?\s+is\s+not\s+null/i', $marksClause) === 1;
    echo ($strictClauses ? '[OK] ' : '[UPGRADE NEEDED] ') . 'student Aadhaar, APAAR and qualification-marks checks reject half-filled rows'
        . ($strictClauses ? '' : ' (bin/upgrade-admission-enrollment-states.php)') . PHP_EOL;
    $allGood = $allGood && $strictClauses;
    $pwdCategoryClause = $clause('chk_student_pwd_category');
    $good = $pwdCategoryClause !== ''
        && preg_match('/pwd_category`?\s+is\s+not\s+null/i', $pwdCategoryClause) !== 1;
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'PwD category may be awaited when disability is Yes'
        . ($good ? '' : ' (bin/upgrade-pwd-category-optional.php)') . PHP_EOL;
    $allGood = $allGood && $good;
    $portalApprovedClause = $clause('chk_admission_portal_approved');
    $portalVerifiedClause = $clause('chk_admission_portal_verified_state');
    $portalHistoryReturnClause = $clause('chk_admission_portal_history_return');
    $good = str_contains($portalApprovedClause, "'APPROVED'") && str_contains($portalApprovedClause, "'NOT_TRACKED'")
        && str_contains($portalVerifiedClause, 'SIDH_VERIFIED') && str_contains(strtoupper($portalVerifiedClause), 'VERIFIED')
        && str_contains($portalHistoryReturnClause, 'SENT_BACK');
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'portal status, verified PRN and history return-stage checks'
        . ($good ? '' : ' (bin/upgrade-admission-enrollment-states.php)') . PHP_EOL;
    $allGood = $allGood && $good;

    // Security hardening (19 December 2026): encrypted outbox tokens with expiry and bulk worker claim tokens.
    $hardeningColumns = (int) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND ((TABLE_NAME='email_outbox' AND COLUMN_NAME='expires_at') OR (TABLE_NAME='email_outbox' AND COLUMN_NAME='token' AND CHARACTER_MAXIMUM_LENGTH >= 256) OR (TABLE_NAME IN ('bulk_operations','bulk_operation_items') AND COLUMN_NAME='claim_token'))")->fetchColumn();
    $good = $hardeningColumns === 4;
    echo ($good ? '[OK] ' : '[UPGRADE NEEDED] ') . 'email outbox expiry and bulk claim tokens' . ($good ? '' : ' (bin/upgrade-security-hardening.php)') . PHP_EOL;
    $allGood = $allGood && $good;

    $definitionsPresent = $allGood;

    // Read-only data check: an intake whose admission closing date is after its training period end
    // is a calendar entry error (for example 2027-10-15 for 2026-10-15) and keeps admissions open.
    $badIntakes = $db->query('SELECT id, admission_end_date, training_period_end_date FROM academic_intakes WHERE admission_end_date > training_period_end_date ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $good = $badIntakes === [];
    echo ($good ? '[OK] ' : '[DATA CHECK] ') . 'academic intake closing dates within training period'
        . ($good ? '' : ': ' . implode('; ', array_map(static fn(array $r): string => "intake {$r['id']} closes {$r['admission_end_date']} after training end {$r['training_period_end_date']}", $badIntakes))
            . ' (correct with academic-intake.php update and the DGT order reference)') . PHP_EOL;
    $allGood = $allGood && $good;

    // Read-only data check: one Academic Intake is one course-year calendar. A training period longer than
    // one year is the whole two-year trade typed into First Year and blocks the next-session Second Year.
    // academic-intake.php refuses it; report existing rows so the operator can correct them with the order reference.
    $longIntakes = $db->query('SELECT id, training_start_date, training_period_end_date FROM academic_intakes WHERE training_period_end_date > DATE_ADD(training_start_date, INTERVAL 1 YEAR) ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $good = $longIntakes === [];
    echo ($good ? '[OK] ' : '[DATA CHECK] ') . 'academic intakes span one course-year calendar'
        . ($good ? '' : ': ' . implode('; ', array_map(static fn(array $r): string => "intake {$r['id']} trains {$r['training_start_date']} to {$r['training_period_end_date']} (longer than one year)", $longIntakes))
            . ' (correct with academic-intake.php update and the DGT order reference)') . PHP_EOL;
    $allGood = $allGood && $good;

    if ($recordBaseline && $definitionsPresent) {
        (new Migrations($db))->recordBaseline();
        echo "Baseline recorded; later schema changes are applied with migrate.php.\n";
    }
    if (!$allGood) {
        fwrite(STDERR, "Back up first. Inspect SHOW INDEX/SHOW COLUMNS and apply only missing upgrades; do not reset the database.\n");
        exit(2);
    }
    echo "Schema upgrade preflight: all expected definitions present.\n";
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, 'Schema preflight failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
