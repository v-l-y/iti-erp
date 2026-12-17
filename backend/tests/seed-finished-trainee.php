<?php
declare(strict_types=1);

// API test data: one approved, SIDH-verified 2025 trainee of a six-month trade whose training has ended and whose exam
// result is not recorded yet. A trainee admitted today cannot have a declared result, so frontend/tests/e2e-api.mjs
// records the result and issues the certificate for this one. Each run adds one trainee. Local scratch database only:
//   php backend/tests/seed-finished-trainee.php --database=<name>
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/../src/Core/bootstrap.php';

$db = Database::connection();
$database = $db->query('SELECT DATABASE()')->fetchColumn();
if (!in_array(ApiConfig::get('DB_HOST'), ['127.0.0.1', 'localhost', '::1'], true) || ApiConfig::get('APP_ENV') === 'production'
    || ($argv[1] ?? '') !== "--database={$database}") {
    fwrite(STDERR, "Local test databases only; give --database=<name> of the configured database.\n");
    exit(1);
}

$one = function (string $sql, array $params = []) use ($db): ?int {
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $id = $stmt->fetchColumn();
    return $id === false ? null : (int) $id;
};
$add = function (string $table, array $row) use ($db): int {
    $db->prepare("INSERT INTO {$table} (" . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')
        ->execute(array_values($row));
    return (int) $db->lastInsertId();
};

$institute = $one("SELECT id FROM institutes ORDER BY id LIMIT 1");
$user = $one("SELECT m.user_id FROM user_institute_roles m JOIN roles r ON r.id = m.role_id WHERE r.code = 'PRINCIPAL' AND m.institute_id = ? LIMIT 1", [$institute]);
$trade = $one("SELECT id FROM cts_trades WHERE duration_months <= 6 ORDER BY id LIMIT 1");
$shift = $one('SELECT id FROM shifts WHERE shift_number = 1');
if (!$institute || !$user || !$trade || !$shift) {
    fwrite(STDERR, "Needs an institute with a Principal, a six-month trade and Shift 1.\n");
    exit(1);
}

$db->beginTransaction();
$session = $one('SELECT id FROM academic_sessions WHERE session_year = 2025')
    ?? $add('academic_sessions', ['session_year' => 2025, 'session_code' => '82025']);
$intake = $one("SELECT id FROM academic_intakes WHERE academic_session_id = ? AND training_pattern = 'BATCH_I'", [$session])
    ?? $add('academic_intakes', ['academic_session_id' => $session, 'training_pattern' => 'BATCH_I',
        'admission_start_date' => '2025-06-01', 'admission_end_date' => '2025-08-31', 'training_start_date' => '2025-08-11',
        'training_period_end_date' => '2026-01-31', 'status' => 'COMPLETED', 'source_order_reference' => 'TEST']);
// Unit 40 keeps clear of the units the suite creates.
$unit = $one('SELECT id FROM trade_units WHERE institute_id = ? AND cts_trade_id = ? AND unit_number = 40', [$institute, $trade])
    ?? $add('trade_units', ['institute_id' => $institute, 'cts_trade_id' => $trade, 'unit_number' => 40,
        'affiliation_order_number' => 'TEST', 'affiliation_status' => 'AFFILIATED']);
$itsu = $one('SELECT id FROM itsu_register WHERE institute_id = ? AND trade_unit_id = ? AND shift_id = ?', [$institute, $unit, $shift])
    ?? $add('itsu_register', ['institute_id' => $institute, 'trade_unit_id' => $unit, 'shift_id' => $shift, 'is_dst_affiliated' => 0]);
$batch = $one('SELECT id FROM batches WHERE institute_id = ? AND itsu_register_id = ? AND academic_intake_id = ?', [$institute, $itsu, $intake]);
if (!$batch) {
    $batch = $add('batches', ['institute_id' => $institute, 'itsu_register_id' => $itsu, 'academic_intake_id' => $intake,
        'batch_code' => 'TEST-FINISHED-2025-I', 'status' => 'ACTIVE']);
    $add('batch_course_years', ['institute_id' => $institute, 'batch_id' => $batch, 'course_year' => 1, 'academic_intake_id' => $intake,
        'planning_status' => 'CONFIRMED', 'training_start_date' => '2025-08-11', 'expected_end_date' => '2026-01-31']);
}

$key = substr((string) hrtime(true), -9);
$student = $add('students', ['institute_id' => $institute, 'full_name' => 'Finished Trainee', 'mobile_number' => '7' . $key,
    'aadhaar_not_available' => 1, 'gender' => 'MALE', 'date_of_birth' => '2005-01-01', 'father_guardian_name' => 'Father Name',
    'mother_name' => 'Mother Name', 'marital_status' => 'UNMARRIED', 'nationality' => 'Indian', 'email' => "finished{$key}@test.local",
    'category' => 'GENERAL', 'highest_qualification' => '10TH', 'has_disability' => 0, 'economically_weaker_section' => 0,
    'state_reservation_category' => 'UR', 'bihar_domicile' => 1]);
$qualification = $add('student_qualifications', ['institute_id' => $institute, 'student_id' => $student, 'qualification_level' => '10TH',
    'subject_basis' => 'OTHER', 'board_university' => 'BSEB', 'institution_name' => 'Test School', 'roll_number' => "R{$key}",
    'passing_year' => 2021, 'result_type' => 'MARKS', 'total_marks' => 500, 'obtained_marks' => 300]);
$admission = $add('admissions', ['institute_id' => $institute, 'student_id' => $student, 'batch_id' => $batch,
    'application_number' => "TEST/2025/{$key}", 'state_registration_number' => "SRNT{$key}", 'admitted_on' => '2025-08-01',
    'trainee_type' => 'TRAINEE', 'admission_source' => 'MANAGEMENT', 'is_dual_mode' => 0, 'admission_status' => 'APPROVED',
    'verification_status' => 'VERIFIED', 'portal_status' => 'SIDH_VERIFIED', 'portal_reference' => "SIDH-{$key}", 'prn' => "PRNT{$key}",
    'eligibility_qualification_id' => $qualification, 'admission_undertaking' => 1, 'anti_ragging_undertaking' => 1,
    'declaration_accepted' => 1, 'declared_by' => 'APPLICANT', 'declared_by_name' => 'Finished Trainee', 'declared_on' => '2025-08-01',
    'declared_place' => 'Patna', 'decision_on' => '2025-08-02', 'medical_fitness_certified' => 1, 'created_by' => $user]);
$enrollment = $add('enrollments', ['institute_id' => $institute, 'admission_id' => $admission, 'student_id' => $student,
    'status' => 'ACTIVE', 'enrolled_at' => '2025-08-02 10:00:00', 'confirmed_at' => '2025-08-02 10:00:00',
    'confirmed_by' => $user, 'created_by' => $user]);
$db->commit();
echo "Finished trainee ready: enrollment {$enrollment}\n";
