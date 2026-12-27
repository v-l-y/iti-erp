<?php
/**
 * Seed 4-Year Dummy Test Data for ITI ERP (with Explicit Edge Cases)
 *
 * Creates comprehensive test data for academic sessions 2023, 2024, 2025, 2026
 * covering Electrician, Fitter (two years) and Mechanic Diesel (one year) with multiple
 * batches, students, admissions, enrollments, fees, exams, and certificates,
 * plus dedicated edge-case records for:
 *   - Pending admissions (including correction-required and portal sent-back cases)
 *   - Overpayments (credit balance + refund flow)
 *   - Voided receipts (executed payment reversal + voided receipt + ledger reversal)
 *   - Supplementary passes (failed main attempt -> passed supplementary attempt -> certificate eligibility)
 *
 * Run from backend directory: php tests/seed-4year-test-data.php
 */

require_once __DIR__ . '/../src/Core/bootstrap.php';

$db = Database::connection();
$db->beginTransaction();

/**
 * Helper to fetch an existing row ID or insert a new one when unique constraints are not guaranteed.
 */
function getOrInsertId(PDO $db, string $selectSql, array $selectParams, string $insertSql, array $insertParams): ?int
{
    $stmt = $db->prepare($selectSql);
    $stmt->execute($selectParams);
    $existingId = $stmt->fetchColumn();
    if ($existingId !== false && $existingId !== null) {
        return (int)$existingId;
    }

    $insertStmt = $db->prepare($insertSql);
    $insertStmt->execute($insertParams);

    $stmt->execute($selectParams);
    $newId = $stmt->fetchColumn();
    return ($newId !== false && $newId !== null) ? (int)$newId : null;
}

/**
 * Helper to create a student + 10th qualification + admission (and optional enrollment/fee/exam records).
 */
function seedEdgeCaseStudent(
    PDO $db,
    int $instituteId,
    int $principalUserId,
    int $batchId,
    int $intakeId,
    array $intakeInfo,
    int $tradeId,
    int $duration,
    string $appNumber,
    string $fullName,
    string $mobile,
    string $email,
    string $admDate,
    string $admStatus,
    string $portalStatus = 'NOT_TRACKED',
    ?string $prn = null,
    ?string $srn = null,
    ?string $portalRef = null
): array {
    $sessionYear = (int)$intakeInfo['session_year'];
    $dob = sprintf('%04d-06-15', $sessionYear - 19);

    $studentId = getOrInsertId(
        $db,
        "SELECT id FROM students WHERE institute_id = ? AND mobile_number = ?",
        [$instituteId, $mobile],
        "INSERT IGNORE INTO students
         (institute_id, full_name, mobile_number, gender, date_of_birth, father_guardian_name, mother_name, email,
          perm_address_line, perm_village_city, perm_district, perm_state, perm_pin_code,
          corr_same_as_permanent, category, highest_qualification, has_disability, economically_weaker_section,
          state_reservation_category, bihar_domicile, created_at, updated_at)
         VALUES (?, ?, ?, 'MALE', ?, 'Ramesh Prasad', 'Sunita Devi', ?,
                 'Edge Case Lane 10', 'Patna', 'Patna', 'Bihar', '800001',
                 1, 'OBC', '10TH', 0, 0, 'BC', 1, NOW(), NOW())",
        [$instituteId, $fullName, $mobile, $dob, $email]
    );

    $eligQualId = getOrInsertId(
        $db,
        "SELECT id FROM student_qualifications WHERE institute_id = ? AND student_id = ? AND qualification_level = '10TH'",
        [$instituteId, $studentId],
        "INSERT IGNORE INTO student_qualifications
         (institute_id, student_id, qualification_level, subject_basis, vocational_subject, vocational_sector,
          equivalence_basis, board_university, institution_name, roll_number, roll_number_absent_reason,
          passing_year, total_marks, obtained_marks, mathematics_passed, science_passed, created_at)
         VALUES (?, ?, '10TH', 'SCIENCE_MATHEMATICS', NULL, NULL, NULL, 'Bihar School Examination Board',
                 'High School Patna', ?, NULL, ?, 500, 385, 1, 1, NOW())",
        [$instituteId, $studentId, 'EC' . substr($mobile, -6), $sessionYear - 2]
    );

    $stmt = $db->prepare("SELECT is_dst_affiliated FROM itsu_register ir JOIN batches b ON ir.id = b.itsu_register_id WHERE b.id = ?");
    $stmt->execute([$batchId]);
    $isDst = $stmt->fetchColumn() ? 1 : 0;

    $verificationStatus = ($portalStatus === 'SIDH_VERIFIED') ? 'VERIFIED' : 'PENDING';
    $eligVerifiedBy = ($admStatus === 'APPROVED') ? $principalUserId : null;
    $eligVerifiedOn = ($admStatus === 'APPROVED') ? $admDate : null;

    $admissionId = getOrInsertId(
        $db,
        "SELECT id FROM admissions WHERE institute_id = ? AND application_number = ?",
        [$instituteId, $appNumber],
        "INSERT IGNORE INTO admissions
         (institute_id, student_id, batch_id, application_number, state_registration_number, admitted_on,
          trainee_type, is_dual_mode, admission_status, verification_status, portal_status, portal_return_stage, portal_reference,
          portal_updated_at, portal_updated_by, prn, eligibility_qualification_id,
          eligibility_verified_by, eligibility_verified_on, admission_undertaking, declaration_accepted,
          declared_by, declared_by_name, declared_on, decision_on, decision_note,
          bc_ebc_certificate_authority_id, bc_ebc_certificate_number, bc_ebc_certificate_issue_date,
          quota_type_applied, non_domicile_quota_flag, created_by)
         VALUES (?, ?, ?, ?, ?, ?, 'TRAINEE', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 1, 'APPLICANT', ?, ?, ?, ?, NULL, NULL, NULL, 'BC', 0, 1)",
        [
            $instituteId, $studentId, $batchId, $appNumber, $srn, $admDate,
            $isDst, $admStatus, $verificationStatus, $portalStatus,
            $portalStatus === 'SENT_BACK' ? 'DET' : null, $portalRef,
            $portalRef ? date('Y-m-d H:i:s') : null,
            $portalRef ? $principalUserId : null,
            $prn, $eligQualId, $eligVerifiedBy, $eligVerifiedOn,
            $fullName, $admDate,
            ($admStatus === 'PENDING') ? null : $admDate,
            ($admStatus === 'PENDING') ? null : "Edge case admission ({$admStatus})",
        ]
    );

    $stmt = $db->prepare("
        INSERT INTO admission_review_history (admission_id, from_status, to_status, decision_note, actor_user_id)
        SELECT ?, 'PENDING', ?, ?, ?
        WHERE NOT EXISTS (SELECT 1 FROM admission_review_history WHERE admission_id = ? AND to_status = ?)
    ");
    $stmt->execute([$admissionId, $admStatus, "Edge case review: {$admStatus}", $principalUserId, $admissionId, $admStatus]);

    if ($portalStatus !== 'NOT_TRACKED') {
        $stmt = $db->prepare("
            INSERT INTO admission_portal_history (institute_id, admission_id, event_type, portal_status, return_stage, portal_reference, prn, recorded_by)
            SELECT ?, ?, 'OBSERVED', ?, ?, ?, ?, ?
            WHERE NOT EXISTS (SELECT 1 FROM admission_portal_history WHERE admission_id = ? AND portal_status = ?)
        ");
        $stmt->execute([$instituteId, $admissionId, $portalStatus, $portalStatus === 'SENT_BACK' ? 'DET' : null, $portalRef, $prn, $principalUserId, $admissionId, $portalStatus]);
    }

    $enrollmentId = null;
    if ($admStatus === 'APPROVED') {
        $verified = $portalStatus === 'SIDH_VERIFIED' && $prn !== null && trim((string) $prn) !== '';
        $enrollmentStatus = $verified ? 'ACTIVE' : 'PROVISIONAL';
        $enrollmentId = getOrInsertId(
            $db,
            "SELECT id FROM enrollments WHERE institute_id = ? AND admission_id = ?",
            [$instituteId, $admissionId],
            "INSERT IGNORE INTO enrollments (institute_id, admission_id, student_id, status, enrolled_at, confirmed_at, confirmed_by, created_by)
             VALUES (?, ?, ?, ?, NOW(), " . ($verified ? 'NOW()' : 'NULL') . ", " . ($verified ? '?' : 'NULL') . ", 1)",
            $verified ? [$instituteId, $admissionId, $studentId, $enrollmentStatus, $principalUserId]
                : [$instituteId, $admissionId, $studentId, $enrollmentStatus]
        );
    }

    return [
        'student_id' => $studentId,
        'admission_id' => $admissionId,
        'enrollment_id' => $enrollmentId,
        'batch_id' => $batchId,
        'intake_id' => $intakeId,
        'trade_id' => $tradeId,
        'duration' => $duration,
        'admission_date' => $admDate,
        'portal_status' => $portalStatus,
        'prn' => $prn,
        'confirmed' => $admStatus === 'APPROVED' && $portalStatus === 'SIDH_VERIFIED' && $prn !== null && trim((string) $prn) !== '',
    ];
}

try {
    $instituteId = 1; // Test ITI institute
    $principalUserId = 1; // principal_test user

    echo "=== Seeding 4-Year Test Data (with Explicit Edge Cases) ===\n\n";

    // ==========================================
    // 1. ACADEMIC SESSIONS (2023, 2024, 2025, 2026)
    // ==========================================
    echo "1. Creating Academic Sessions...\n";
    $sessions = [
        ['year' => 2023, 'code' => '82023'],
        ['year' => 2024, 'code' => '82024'],
        ['year' => 2025, 'code' => '82025'],
        ['year' => 2026, 'code' => '82026'],
    ];

    $sessionIds = [];
    foreach ($sessions as $s) {
        $sessionId = getOrInsertId(
            $db,
            "SELECT id FROM academic_sessions WHERE session_year = ?",
            [$s['year']],
            "INSERT IGNORE INTO academic_sessions (session_year, session_code) VALUES (?, ?)",
            [$s['year'], $s['code']]
        );
        $sessionIds[$s['year']] = $sessionId;
        echo "  Session {$s['year']} ({$s['code']}) -> ID: {$sessionId}\n";
    }

    // ==========================================
    // 2. ACADEMIC INTAKES for each session
    // ==========================================
    echo "\n2. Creating Academic Intakes...\n";
    // REGULAR calendar end = end of that course year (DGT calendar: training to 29 May, AITT June/July),
    // not the end of a two-year trade; Second Year uses the next session's REGULAR calendar.
    $intakeData = [
        // 2023
        [2023, 'REGULAR',  '2023-08-01', '2023-10-15', '2023-08-17', '2024-05-29', 'June/July 2024', 'COMPLETED', 'DGT CTS Calendar 2023 Annexure-II'],
        [2023, 'BATCH_I',  '2023-11-01', '2024-01-15', '2024-01-20', '2024-06-30', 'July 2024',      'COMPLETED', 'DGT CTS Calendar 2023 Batch I'],
        [2023, 'BATCH_II', '2024-07-01', '2024-09-30', '2024-10-01', '2025-03-31', 'April 2025',     'COMPLETED', 'DGT CTS Calendar 2023 Batch II'],

        // 2024
        [2024, 'REGULAR',  '2024-08-01', '2024-10-15', '2024-08-17', '2025-05-29', 'June/July 2025', 'COMPLETED', 'DGT CTS Calendar 2024 Annexure-II'],
        [2024, 'BATCH_I',  '2024-11-01', '2025-01-15', '2025-01-20', '2025-06-30', 'July 2025',      'COMPLETED', 'DGT CTS Calendar 2024 Batch I'],
        [2024, 'BATCH_II', '2025-07-01', '2025-09-30', '2025-10-01', '2026-03-31', 'April 2026',     'COMPLETED', 'DGT CTS Calendar 2024 Batch II'],

        // 2025
        [2025, 'REGULAR',  '2025-08-01', '2025-10-15', '2025-08-17', '2026-05-29', 'June/July 2026', 'ACTIVE',    'DGT CTS Calendar 2025 Annexure-II'],
        [2025, 'BATCH_I',  '2025-11-01', '2026-01-15', '2026-01-20', '2026-06-30', 'July 2026',      'ACTIVE',    'DGT CTS Calendar 2025 Batch I'],
        [2025, 'BATCH_II', '2026-07-01', '2026-09-30', '2026-10-01', '2027-03-31', 'April 2027',     'PLANNED',   'DGT CTS Calendar 2025 Batch II'],

        // 2026
        [2026, 'REGULAR',  '2026-08-01', '2026-10-15', '2026-08-17', '2027-05-29', 'June/July 2027', 'ACTIVE',    'DGT CTS Calendar 2026 Annexure-II'],
        [2026, 'BATCH_I',  '2026-11-01', '2027-01-15', '2027-01-20', '2027-06-30', 'July 2027',      'ACTIVE',    'DGT CTS Calendar 2026 Batch I'],
        [2026, 'BATCH_II', '2027-07-01', '2027-09-30', '2027-10-01', '2028-03-31', 'April 2028',     'PLANNED',   'DGT CTS Calendar 2026 Batch II'],
    ];

    $intakeIds = [];
    $intakeMeta = [];
    foreach ($intakeData as $data) {
        [$year, $pattern, $admStart, $admEnd, $trainStart, $trainEnd, $aitt, $status, $ref] = $data;
        $sessionId = $sessionIds[$year];

        $intakeId = getOrInsertId(
            $db,
            "SELECT id FROM academic_intakes WHERE academic_session_id = ? AND training_pattern = ?",
            [$sessionId, $pattern],
            "INSERT IGNORE INTO academic_intakes
             (academic_session_id, training_pattern, admission_start_date, admission_end_date,
              training_start_date, training_period_end_date, expected_aitt_period, status, source_order_reference)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$sessionId, $pattern, $admStart, $admEnd, $trainStart, $trainEnd, $aitt, $status, $ref]
        );

        $key = "{$year}_{$pattern}";
        $intakeIds[$key] = $intakeId;
        $intakeMeta[$intakeId] = [
            'session_year' => $year,
            'training_pattern' => $pattern,
            'admission_start_date' => $admStart,
            'admission_end_date' => $admEnd,
            'training_start_date' => $trainStart,
            'training_period_end_date' => $trainEnd,
        ];
        echo "  {$year} {$pattern} -> ID: {$intakeId}\n";
    }

    // ==========================================
    // 3. TRADE UNITS for Electrician, Fitter and Mechanic Diesel
    // ==========================================
    echo "\n3. Creating Trade Units...\n";
    // Electrician and Fitter are trades 1 and 2. Values as in backend/README.md (Mechanic Diesel CTS 2.0 NSQF-3, p. 11).
    $dieselTradeId = getOrInsertId(
        $db,
        "SELECT id FROM cts_trades WHERE dgt_trade_code = ?",
        ['DGT/1006'],
        "INSERT INTO cts_trades (trade_name, dgt_trade_code, trade_code, duration_months, unit_strength, entry_qualification,
                                 minimum_age_years, entry_qualification_level, entry_subject_rule)
         VALUES ('Mechanic Diesel', 'DGT/1006', '1006', 12, 24, '10th class examination passed with Science and Mathematics',
                 14, '10TH', 'SCIENCE_MATHEMATICS')",
        []
    );
    $tradeUnits = [
        ['trade_id' => 1, 'unit_number' => 1, 'aff_order' => 'AFF-ELEC-2023-001'],
        ['trade_id' => 1, 'unit_number' => 2, 'aff_order' => 'AFF-ELEC-2024-001'],
        ['trade_id' => 2, 'unit_number' => 1, 'aff_order' => 'AFF-FIT-2023-001'],
        ['trade_id' => 2, 'unit_number' => 2, 'aff_order' => 'AFF-FIT-2024-001'],
        ['trade_id' => $dieselTradeId, 'unit_number' => 1, 'aff_order' => 'AFF-DSL-2023-001'],
    ];

    $tradeUnitIds = [];
    foreach ($tradeUnits as $tu) {
        $tuId = getOrInsertId(
            $db,
            "SELECT id FROM trade_units WHERE institute_id = ? AND cts_trade_id = ? AND unit_number = ?",
            [$instituteId, $tu['trade_id'], $tu['unit_number']],
            "INSERT IGNORE INTO trade_units (institute_id, cts_trade_id, unit_number, affiliation_order_number, affiliation_status, status)
             VALUES (?, ?, ?, ?, 'AFFILIATED', 'ACTIVE')",
            [$instituteId, $tu['trade_id'], $tu['unit_number'], $tu['aff_order']]
        );
        $tuKey = "{$tu['trade_id']}_{$tu['unit_number']}";
        $tradeUnitIds[$tuKey] = $tuId;

        $stmt = $db->prepare("
            INSERT IGNORE INTO trade_unit_affiliation_history
            (institute_id, trade_unit_id, previous_status, new_status, previous_order_number, new_order_number, reason, changed_by)
            VALUES (?, ?, 'PENDING', 'AFFILIATED', NULL, ?, 'Initial affiliation', ?)
        ");
        $stmt->execute([$instituteId, $tuId, $tu['aff_order'], $principalUserId]);

        echo "  Trade {$tu['trade_id']} Unit {$tu['unit_number']} -> ID: {$tuId}\n";
    }

    // ==========================================
    // 4. ITSU REGISTRATIONS
    // ==========================================
    echo "\n4. Creating ITSU Registrations...\n";
    $itsuData = [
        ['trade_unit_key' => '1_1', 'shift_id' => 1, 'dst' => false],
        ['trade_unit_key' => '1_1', 'shift_id' => 2, 'dst' => false],
        ['trade_unit_key' => '1_2', 'shift_id' => 1, 'dst' => false],
        ['trade_unit_key' => '1_2', 'shift_id' => 2, 'dst' => false],
        ['trade_unit_key' => '2_1', 'shift_id' => 1, 'dst' => false],
        ['trade_unit_key' => '2_1', 'shift_id' => 2, 'dst' => false],
        ['trade_unit_key' => '2_2', 'shift_id' => 1, 'dst' => false],
        ['trade_unit_key' => '2_2', 'shift_id' => 2, 'dst' => false],
        ['trade_unit_key' => "{$dieselTradeId}_1", 'shift_id' => 1, 'dst' => false],
        ['trade_unit_key' => "{$dieselTradeId}_1", 'shift_id' => 2, 'dst' => false],
    ];

    $itsuIds = [];
    foreach ($itsuData as $itsu) {
        $tuId = $tradeUnitIds[$itsu['trade_unit_key']];
        $itsuId = getOrInsertId(
            $db,
            "SELECT id FROM itsu_register WHERE institute_id = ? AND trade_unit_id = ? AND shift_id = ?",
            [$instituteId, $tuId, $itsu['shift_id']],
            "INSERT IGNORE INTO itsu_register (institute_id, trade_unit_id, shift_id, is_dst_affiliated, status)
             VALUES (?, ?, ?, ?, 'ACTIVE')",
            [$instituteId, $tuId, $itsu['shift_id'], $itsu['dst'] ? 1 : 0]
        );
        $key = "{$itsu['trade_unit_key']}_{$itsu['shift_id']}";
        $itsuIds[$key] = $itsuId;
        echo "  ITSU TradeUnit {$itsu['trade_unit_key']} Shift {$itsu['shift_id']} -> ID: {$itsuId}\n";
    }

    // ==========================================
    // 5. BATCHES for each academic year and trade
    // ==========================================
    echo "\n5. Creating Batches...\n";
    $years = [2023, 2024, 2025, 2026];
    $tradeUnitKeys = array_keys($tradeUnitIds);
    $shiftIds = [1, 2];

    $batchIds = [];
    $batchCourseYearIds = [];
    // Keep batches that already exist in this institute (for example local-UI batches) so they also get seeded.
    $preExistingBatchIds = $db->query("SELECT id FROM batches WHERE institute_id = " . (int) $instituteId)->fetchAll(PDO::FETCH_COLUMN);

    foreach ($years as $year) {
        $intakeId = $intakeIds["{$year}_REGULAR"] ?? null;
        if (!$intakeId) {
            continue;
        }
        $intakeDates = $intakeMeta[$intakeId];

        foreach ($tradeUnitKeys as $tuKey) {
            [$tradeNum, $unitNum] = explode('_', $tuKey);
            $twoYear = (int) $tradeNum !== $dieselTradeId;
            // A two-year trade's ITSU stays with its batch for both years (ITSU_OCCUPIED, DGT NIMS FAQ Q25),
            // so each unit admits every other year: unit 1 in 2023/2025, unit 2 in 2024/2026. Mechanic Diesel takes one year and admits every year.
            if ($twoYear && ((($year - 2023) % 2 === 0) !== ($unitNum === '1'))) {
                continue;
            }
            $tradeCode = $twoYear ? ($tradeNum === '1' ? '1001' : '1002') : '1006';

            foreach ($shiftIds as $shiftId) {
                $itsuKey = "{$tuKey}_{$shiftId}";
                $itsuId = $itsuIds[$itsuKey] ?? null;
                if (!$itsuId) {
                    continue;
                }

                $batchCode = "{$tradeCode}-U{$unitNum}-S{$shiftId}-{$year}-R";
                // Reuse an existing batch on the same ITSU and intake (for example one created in the local UI).
                $batchId = getOrInsertId(
                    $db,
                    "SELECT id FROM batches WHERE institute_id = ? AND itsu_register_id = ? AND academic_intake_id = ?",
                    [$instituteId, $itsuId, $intakeId],
                    "INSERT IGNORE INTO batches (institute_id, itsu_register_id, academic_intake_id, batch_code, status)
                     VALUES (?, ?, ?, ?, 'ACTIVE')",
                    [$instituteId, $itsuId, $intakeId, $batchCode]
                );
                if (!$batchId) {
                    echo "  SKIP batch {$batchCode}: existing row could not be resolved\n";
                    continue;
                }
                $batchIds["{$year}_{$tuKey}_{$shiftId}"] = $batchId;

                $cy1Id = getOrInsertId(
                    $db,
                    "SELECT id FROM batch_course_years WHERE institute_id = ? AND batch_id = ? AND course_year = 1",
                    [$instituteId, $batchId],
                    "INSERT IGNORE INTO batch_course_years
                     (institute_id, batch_id, course_year, academic_intake_id, planning_status, training_start_date, expected_end_date)
                     VALUES (?, ?, 1, ?, 'CONFIRMED', ?, ?)",
                    [$instituteId, $batchId, $intakeId, $intakeDates['training_start_date'], $intakeDates['training_period_end_date']]
                );
                $batchCourseYearIds["{$year}_{$tuKey}_{$shiftId}_1"] = $cy1Id;
                if (!$twoYear) {
                    echo "  Batch {$batchCode} (Year {$year}) -> ID: {$batchId}, CY1: {$cy1Id}\n";
                    continue;
                }

                $nextYear = $year + 1;
                $nextIntakeId = $intakeIds["{$nextYear}_REGULAR"] ?? null;
                $cy2Status = 'PLANNED';
                $cy2Start = null;
                $cy2End = null;

                if ($nextIntakeId && isset($intakeMeta[$nextIntakeId])) {
                    $nextIntakeDates = $intakeMeta[$nextIntakeId];
                    $cy2Start = $nextIntakeDates['training_start_date'];
                    $cy2End = $nextIntakeDates['training_period_end_date'];
                    $cy2Status = 'CONFIRMED';
                }

                $cy2Id = getOrInsertId(
                    $db,
                    "SELECT id FROM batch_course_years WHERE institute_id = ? AND batch_id = ? AND course_year = 2",
                    [$instituteId, $batchId],
                    "INSERT IGNORE INTO batch_course_years
                     (institute_id, batch_id, course_year, academic_intake_id, planning_status, training_start_date, expected_end_date)
                     VALUES (?, ?, 2, ?, ?, ?, ?)",
                    [$instituteId, $batchId, $nextIntakeId, $cy2Status, $cy2Start, $cy2End]
                );
                $batchCourseYearIds["{$year}_{$tuKey}_{$shiftId}_2"] = $cy2Id;

                echo "  Batch {$batchCode} (Year {$year}) -> ID: {$batchId}, CY1: {$cy1Id}, CY2: {$cy2Id}\n";
            }
        }
    }

    // Add pre-existing batches that the four-year schedule did not cover (for example DEO or other shifts).
    $scheduledBatchIds = array_filter($batchIds, static fn($id) => $id !== null);
    foreach ($preExistingBatchIds as $existingBatchId) {
        $existingBatchId = (int) $existingBatchId;
        if (!in_array($existingBatchId, $scheduledBatchIds, true)) {
            $batchIds["existing_{$existingBatchId}"] = $existingBatchId;
        }
    }

    // ==========================================
    // 6. STUDENTS - Create diverse student profiles
    // ==========================================
    echo "\n6. Creating Students...\n";

    $firstNames = [
        'Rajesh', 'Amit', 'Suresh', 'Ravi', 'Vikash', 'Deepak', 'Manoj', 'Sanjay', 'Arun', 'Kiran',
        'Priya', 'Sunita', 'Anita', 'Kavita', 'Rekha', 'Pooja', 'Neha', 'Shweta', 'Meena', 'Geeta',
        'Rahul', 'Rohit', 'Amitabh', 'Prabhat', 'Vivek', 'Ajay', 'Vijay', 'Prakash', 'Mahesh', 'Dinesh',
        'Sita', 'Gita', 'Radha', 'Meera', 'Lakshmi', 'Durga', 'Saraswati', 'Parvati', 'Anjali', 'Divya',
    ];

    $lastNames = [
        'Kumar', 'Singh', 'Sharma', 'Gupta', 'Verma', 'Yadav', 'Mishra', 'Tiwari', 'Pandey', 'Jha',
        'Sinha', 'Choudhary', 'Raj', 'Pradhan', 'Mandal', 'Das', 'Roy', 'Bose', 'Ghosh', 'Chatterjee',
        'Patel', 'Shah', 'Desai', 'Mehta', 'Joshi', 'Trivedi', 'Dave', 'Vyas', 'Thakur', 'Rana',
    ];

    $villages = ['Patna', 'Gaya', 'Bhagalpur', 'Muzaffarpur', 'Purnia', 'Darbhanga', 'Bihar Sharif', 'Arrah', 'Begusarai', 'Katihar'];
    $districts = ['Patna', 'Gaya', 'Bhagalpur', 'Muzaffarpur', 'Purnia', 'Darbhanga', 'Nalanda', 'Bhojpur', 'Begusarai', 'Katihar'];

    $categories = ['GENERAL', 'OBC', 'SC', 'ST'];
    $genders = ['MALE', 'FEMALE'];

    $studentIds = [];
    $mobileBase = 9000000000;
    $studentCount = 0;

    $targetStudentsPerBatch = [
        '2year' => 12,
        '1year' => 16,
    ];

    foreach ($batchIds as $batchKey => $batchId) {
        $stmt = $db->prepare("SELECT itsu_register_id, academic_intake_id FROM batches WHERE id = ?");
        $stmt->execute([$batchId]);
        $batchInfo = $stmt->fetch(PDO::FETCH_ASSOC);

        $itsuId = (int)$batchInfo['itsu_register_id'];
        $intakeId = (int)$batchInfo['academic_intake_id'];
        $intakeInfo = $intakeMeta[$intakeId];
        $sessionYear = (int)$intakeInfo['session_year'];
        $admStart = $intakeInfo['admission_start_date'];
        $admissionEndDate = $intakeInfo['admission_end_date'];

        $stmt = $db->prepare("
            SELECT tu.cts_trade_id, ct.duration_months
            FROM itsu_register ir
            JOIN trade_units tu ON ir.trade_unit_id = tu.id
            JOIN cts_trades ct ON tu.cts_trade_id = ct.id
            WHERE ir.id = ?
        ");
        $stmt->execute([$itsuId]);
        $tradeInfo = $stmt->fetch(PDO::FETCH_ASSOC);
        $tradeId = (int)$tradeInfo['cts_trade_id'];
        $duration = (int)$tradeInfo['duration_months'];

        $maxStudents = $targetStudentsPerBatch[$duration > 12 ? '2year' : '1year'];

        for ($i = 1; $i <= $maxStudents; $i++) {
            $studentCount++;
            $fn = $firstNames[array_rand($firstNames)];
            $ln = $lastNames[array_rand($lastNames)];
            $fullName = "{$fn} {$ln}";
            $gender = $genders[array_rand($genders)];
            $mobile = (string)($mobileBase + $studentCount);
            $email = strtolower($fn . $ln . $studentCount) . '@test.local';
            $dobYear = $sessionYear - 18 - rand(0, 4);
            $dob = sprintf('%04d-%02d-%02d', $dobYear, rand(1, 12), rand(1, 28));
            $fatherName = $firstNames[array_rand($firstNames)] . ' ' . $lastNames[array_rand($lastNames)];
            $motherName = $firstNames[array_rand($firstNames)] . ' ' . $lastNames[array_rand($lastNames)];
            $category = $categories[array_rand($categories)];
            $ews = ($category === 'GENERAL') ? (rand(0, 4) === 0 ? 1 : 0) : 0;

            $biharCat = 'UR';
            $biharDomicile = 1;
            if ($category === 'SC') {
                $biharCat = 'SC';
            } elseif ($category === 'ST') {
                $biharCat = 'ST';
            } elseif ($category === 'OBC') {
                $biharCat = rand(0, 1) ? 'BC' : 'EBC';
            } elseif ($category === 'GENERAL' && $ews) {
                $biharCat = 'EWS';
            }
            if ($gender === 'FEMALE' && rand(0, 9) === 0 && in_array($biharCat, ['UR', 'EWS', 'BC', 'EBC'], true)) {
                $biharCat = 'RCG';
            }

            $admTimestamp = strtotime($admStart) + rand(0, max(0, strtotime($admissionEndDate) - strtotime($admStart)));
            $admDate = date('Y-m-d', $admTimestamp);
            $traineeType = (rand(0, 3) === 0) ? 'PRIVATE' : 'TRAINEE';
            $village = $villages[array_rand($villages)];
            $district = $districts[array_rand($districts)];
            $pinCode = '8000' . sprintf('%02d', rand(1, 99));

            $studentId = getOrInsertId(
                $db,
                "SELECT id FROM students WHERE institute_id = ? AND mobile_number = ?",
                [$instituteId, $mobile],
                "INSERT IGNORE INTO students
                 (institute_id, full_name, mobile_number, gender, date_of_birth, father_guardian_name, mother_name, email,
                  perm_address_line, perm_village_city, perm_district, perm_state, perm_pin_code,
                  corr_same_as_permanent, category, highest_qualification, has_disability, economically_weaker_section,
                  state_reservation_category, bihar_domicile, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Bihar', ?, 1, ?, '10TH', 0, ?, ?, ?, NOW(), NOW())",
                [
                    $instituteId, $fullName, $mobile, $gender, $dob, $fatherName, $motherName, $email,
                    'House No. ' . rand(1, 999), $village, $district, $pinCode,
                    $category, $ews, $biharCat, $biharDomicile,
                ]
            );

            if ($studentId) {
                $studentIds[$studentId] = [
                    'batch_id' => $batchId,
                    'intake_id' => $intakeId,
                    'admission_date' => $admDate,
                    'trainee_type' => $traineeType,
                    'trade_id' => $tradeId,
                    'duration' => $duration,
                ];

                $subjBasis = 'SCIENCE_MATHEMATICS';
                $mathPassed = 1;
                $sciPassed = 1;
                $rollNo = 'R' . sprintf('%06d', rand(100000, 999999));

                getOrInsertId(
                    $db,
                    "SELECT id FROM student_qualifications WHERE institute_id = ? AND student_id = ? AND qualification_level = '10TH'",
                    [$instituteId, $studentId],
                    "INSERT IGNORE INTO student_qualifications
                     (institute_id, student_id, qualification_level, subject_basis, vocational_subject, vocational_sector,
                      equivalence_basis, board_university, institution_name, roll_number, roll_number_absent_reason,
                      passing_year, total_marks, obtained_marks, mathematics_passed, science_passed, created_at)
                     VALUES (?, ?, '10TH', ?, NULL, NULL, NULL, 'Bihar School Examination Board', ?, ?, NULL, ?, 500, ?, ?, ?, NOW())",
                    [
                        $instituteId, $studentId, $subjBasis,
                        'Government High School, ' . $village, $rollNo,
                        $sessionYear - 2, rand(250, 450), $mathPassed, $sciPassed,
                    ]
                );

                if (rand(0, 2) === 0) {
                    getOrInsertId(
                        $db,
                        "SELECT id FROM student_qualifications WHERE institute_id = ? AND student_id = ? AND qualification_level = '12TH'",
                        [$instituteId, $studentId],
                        "INSERT IGNORE INTO student_qualifications
                         (institute_id, student_id, qualification_level, subject_basis, board_university, institution_name,
                          roll_number, roll_number_absent_reason, passing_year, total_marks, obtained_marks, created_at)
                         VALUES (?, ?, '12TH', 'OTHER', 'Bihar School Examination Board', ?, ?, NULL, ?, 500, ?, NOW())",
                        [
                            $instituteId, $studentId,
                            'Government Inter College, ' . $village,
                            'R' . sprintf('%06d', rand(100000, 999999)),
                            $sessionYear - 1, rand(250, 450),
                        ]
                    );
                }
            }
        }

        echo "  Batch {$batchKey}: Created {$maxStudents} students\n";
    }

    echo "\nTotal students created: " . count($studentIds) . "\n";

    // ==========================================
    // 7. ADMISSIONS
    // ==========================================
    echo "\n7. Creating Admissions...\n";

    $admissionIds = [];
    $appCounter = 1;

    foreach ($studentIds as $studentId => $sinfo) {
        $batchId = $sinfo['batch_id'];
        $intakeId = $sinfo['intake_id'];
        $admDate = $sinfo['admission_date'];
        $traineeType = $sinfo['trainee_type'];
        $tradeId = $sinfo['trade_id'];
        $duration = $sinfo['duration'];

        $stmt = $db->prepare("SELECT * FROM students WHERE id = ?");
        $stmt->execute([$studentId]);
        $student = $stmt->fetch(PDO::FETCH_ASSOC);

        $stmt = $db->prepare("SELECT id FROM student_qualifications WHERE institute_id = ? AND student_id = ? AND qualification_level = '10TH'");
        $stmt->execute([$instituteId, $studentId]);
        $eligQualId = $stmt->fetchColumn() ?: null;

        $sessionYear = (int)$intakeMeta[$intakeId]['session_year'];
        $appNumber = "APP/{$sessionYear}/" . sprintf('%05d', $appCounter++);

        $stmt = $db->prepare("SELECT is_dst_affiliated FROM itsu_register ir JOIN batches b ON ir.id = b.itsu_register_id WHERE b.id = ?");
        $stmt->execute([$batchId]);
        $isDst = $stmt->fetchColumn() ? 1 : 0;

        $statusRoll = rand(1, 100);
        if ($statusRoll <= 75) {
            $admStatus = 'APPROVED';
        } elseif ($statusRoll <= 90) {
            $admStatus = 'PENDING';
        } elseif ($statusRoll <= 95) {
            $admStatus = 'CORRECTION_REQUIRED';
        } else {
            $admStatus = 'REJECTED';
        }

        $portalStatus = 'NOT_TRACKED';
        $verificationStatus = 'PENDING';
        $prn = null;
        $srn = null;
        $portalRef = null;
        $eligVerifiedBy = null;
        $eligVerifiedOn = null;

        if ($admStatus === 'APPROVED') {
            $portalRoll = rand(1, 100);
            if ($portalRoll <= 60) {
                $portalStatus = 'SIDH_VERIFIED';
                $verificationStatus = 'VERIFIED';
                $srn = 'SRN' . sprintf('%08d', rand(10000000, 99999999));
                $prn = 'PRN' . sprintf('%011d', rand(10000000000, 99999999999));
                $portalRef = 'SIDH-REF-' . sprintf('%04d', rand(1000, 9999));
                $eligVerifiedBy = $principalUserId;
                $eligVerifiedOn = $admDate;
            } elseif ($portalRoll <= 80) {
                $portalStatus = 'DET_UPLOADED';
                $srn = 'SRN' . sprintf('%08d', rand(10000000, 99999999));
                $portalRef = 'DET-REF-' . sprintf('%04d', rand(1000, 9999));
            } elseif ($portalRoll <= 90) {
                // A record is sent back only after its DET upload, so it already has the SRN.
                $portalStatus = 'SENT_BACK';
                $srn = 'SRN' . sprintf('%08d', rand(10000000, 99999999));
                $portalRef = 'OBS-' . sprintf('%04d', rand(1000, 9999));
            }
        }

        $admissionId = getOrInsertId(
            $db,
            "SELECT id FROM admissions WHERE institute_id = ? AND application_number = ?",
            [$instituteId, $appNumber],
            "INSERT IGNORE INTO admissions
             (institute_id, student_id, batch_id, application_number, state_registration_number, admitted_on,
              trainee_type, is_dual_mode, admission_status, verification_status, portal_status, portal_return_stage, portal_reference,
              portal_updated_at, portal_updated_by, prn, eligibility_qualification_id,
              eligibility_verified_by, eligibility_verified_on, admission_undertaking, declaration_accepted,
              declared_by, declared_by_name, declared_on, decision_on, decision_note,
              bc_ebc_certificate_authority_id, bc_ebc_certificate_number, bc_ebc_certificate_issue_date,
              quota_type_applied, non_domicile_quota_flag, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 1, 'APPLICANT', ?, ?, ?, ?, NULL, NULL, NULL, ?, ?, 1)",
            [
                $instituteId, $studentId, $batchId, $appNumber, $srn, $admDate,
                $traineeType, $isDst, $admStatus, $verificationStatus, $portalStatus,
                $portalStatus === 'SENT_BACK' ? 'DET' : null, $portalRef,
                $portalRef ? date('Y-m-d H:i:s') : null,
                $portalRef ? $principalUserId : null,
                $prn, $eligQualId,
                $eligVerifiedBy, $eligVerifiedOn,
                $student['full_name'], $admDate,
                ($admStatus === 'PENDING') ? null : $admDate,
                ($admStatus === 'PENDING') ? null : 'Test admission decision',
                $student['state_reservation_category'] ?? 'UR', 0,
            ]
        );

        if ($admissionId) {
            $admissionIds[$admissionId] = [
                'student_id' => $studentId,
                'batch_id' => $batchId,
                'trade_id' => $tradeId,
                'duration' => $duration,
                'status' => $admStatus,
                'portal_status' => $portalStatus,
                'prn' => $prn,
                'admission_date' => $admDate,
            ];

            $stmt = $db->prepare("
                INSERT INTO admission_review_history (admission_id, from_status, to_status, decision_note, actor_user_id)
                SELECT ?, 'PENDING', ?, ?, ?
                WHERE NOT EXISTS (SELECT 1 FROM admission_review_history WHERE admission_id = ? AND to_status = ?)
            ");
            $stmt->execute([$admissionId, $admStatus, 'Test admission review', $principalUserId, $admissionId, $admStatus]);

            if ($portalStatus !== 'NOT_TRACKED') {
                $stmt = $db->prepare("
                    INSERT INTO admission_portal_history (institute_id, admission_id, event_type, portal_status, return_stage, portal_reference, prn, recorded_by)
                    SELECT ?, ?, 'OBSERVED', ?, ?, ?, ?, ?
                    WHERE NOT EXISTS (SELECT 1 FROM admission_portal_history WHERE admission_id = ? AND portal_status = ?)
                ");
                $stmt->execute([$instituteId, $admissionId, $portalStatus, $portalStatus === 'SENT_BACK' ? 'DET' : null, $portalRef, $prn, $principalUserId, $admissionId, $portalStatus]);
            }
        }
    }

    // Explicit Edge Cases 1: Pending Admissions (PENDING, CORRECTION_REQUIRED, APPROVED + SENT_BACK)
    echo "  Adding explicit pending/review edge-case admissions...\n";
    $pendingIntake2026 = $intakeIds['2026_REGULAR'] ?? null;
    $pendingBatch2026 = $batchIds['2026_1_2_1'] ?? null;
    if ($pendingIntake2026 && $pendingBatch2026) {
        $pInfo = $intakeMeta[$pendingIntake2026];
        $edgePendingAdmissions = [
            ['APP/EC/PEND-001', 'Edge Pending Applicant One',   '9900000001', 'edge.pending1@test.local', '2026-08-25', 'PENDING',             'NOT_TRACKED', null, null, null],
            ['APP/EC/PEND-002', 'Edge Pending Applicant Two',   '9900000002', 'edge.pending2@test.local', '2026-09-02', 'PENDING',             'NOT_TRACKED', null, null, null],
            ['APP/EC/CORR-003', 'Edge Correction Required One', '9900000003', 'edge.corr3@test.local',    '2026-09-08', 'CORRECTION_REQUIRED', 'NOT_TRACKED', null, null, null],
            ['APP/EC/SENT-004', 'Edge Sent Back Portal One',    '9900000004', 'edge.sent4@test.local',    '2026-09-12', 'APPROVED',            'SENT_BACK',   null, 'SRN99000004', 'OBS-EC-004'],
        ];
        foreach ($edgePendingAdmissions as [$appNo, $name, $mob, $mail, $aDate, $aStatus, $pStatus, $pPrn, $pSrn, $pRef]) {
            $ecAdm = seedEdgeCaseStudent(
                $db, $instituteId, $principalUserId, $pendingBatch2026, $pendingIntake2026,
                $pInfo, 1, 24, $appNo, $name, $mob, $mail, $aDate, $aStatus, $pStatus, $pPrn, $pSrn, $pRef
            );
            $admissionIds[$ecAdm['admission_id']] = [
                'student_id' => $ecAdm['student_id'],
                'batch_id' => $ecAdm['batch_id'],
                'trade_id' => $ecAdm['trade_id'],
                'duration' => $ecAdm['duration'],
                'status' => $aStatus,
                'portal_status' => $pStatus,
                'prn' => $pPrn,
                'admission_date' => $aDate,
            ];
        }
    }

    echo "Total admissions created: " . count($admissionIds) . "\n";

    // ==========================================
    // 8. ENROLLMENTS (for approved admissions)
    // ==========================================
    echo "\n8. Creating Enrollments...\n";

    $enrollmentIds = [];
    foreach ($admissionIds as $admId => $ainfo) {
        if ($ainfo['status'] !== 'APPROVED') {
            continue;
        }

        $verified = $ainfo['portal_status'] === 'SIDH_VERIFIED' && $ainfo['prn'] !== null && trim((string) $ainfo['prn']) !== '';
        $enrollmentId = getOrInsertId(
            $db,
            "SELECT id FROM enrollments WHERE institute_id = ? AND admission_id = ?",
            [$instituteId, $admId],
            "INSERT IGNORE INTO enrollments (institute_id, admission_id, student_id, status, enrolled_at, confirmed_at, confirmed_by, created_by)
             VALUES (?, ?, ?, ?, NOW(), " . ($verified ? 'NOW()' : 'NULL') . ", " . ($verified ? '1' : 'NULL') . ", 1)",
            [$instituteId, $admId, $ainfo['student_id'], $verified ? 'ACTIVE' : 'PROVISIONAL']
        );

        if ($enrollmentId) {
            $enrollmentIds[$enrollmentId] = [
                'admission_id' => $admId,
                'student_id' => $ainfo['student_id'],
                'batch_id' => $ainfo['batch_id'],
                'trade_id' => $ainfo['trade_id'],
                'duration' => $ainfo['duration'],
                'admission_date' => $ainfo['admission_date'],
                // Exams need a SIDH-confirmed (ACTIVE) enrollment with its PRN.
                'confirmed' => $verified,
            ];
        }
    }

    // Explicit Edge Cases 2 & 3: Dedicated enrollments for Overpayment + Refund, Voided Receipt, and Supplementary Pass
    $edgeOverpayEnrollmentId = null;
    $edgeVoidReceiptEnrollmentId = null;
    $edgeSuppPassEnrollmentId = null;

    $ecIntake2023 = $intakeIds['2023_REGULAR'] ?? null;
    $ecBatch2023 = $batchIds['2023_1_1_1'] ?? null;
    if ($ecIntake2023 && $ecBatch2023) {
        $ecInfo2023 = $intakeMeta[$ecIntake2023];

        // Overpayment edge case
        $ecOverpay = seedEdgeCaseStudent(
            $db, $instituteId, $principalUserId, $ecBatch2023, $ecIntake2023,
            $ecInfo2023, 1, 24, 'APP/EC/OVER-001', 'Edge Overpayment Trainee',
            '9900000101', 'edge.overpay@test.local', '2023-08-22', 'APPROVED',
            'SIDH_VERIFIED', 'PRN99000000101', 'SRN99000101', 'SIDH-EC-OVER-001'
        );
        $edgeOverpayEnrollmentId = $ecOverpay['enrollment_id'];
        $enrollmentIds[$edgeOverpayEnrollmentId] = $ecOverpay;

        // Voided receipt edge case
        $ecVoid = seedEdgeCaseStudent(
            $db, $instituteId, $principalUserId, $ecBatch2023, $ecIntake2023,
            $ecInfo2023, 1, 24, 'APP/EC/VOID-001', 'Edge Voided Receipt Trainee',
            '9900000102', 'edge.void@test.local', '2023-08-24', 'APPROVED',
            'SIDH_VERIFIED', 'PRN99000000102', 'SRN99000102', 'SIDH-EC-VOID-001'
        );
        $edgeVoidReceiptEnrollmentId = $ecVoid['enrollment_id'];
        $enrollmentIds[$edgeVoidReceiptEnrollmentId] = $ecVoid;

        // Supplementary pass edge case (2-year Electrician: CY1 and CY2 both passed via supplementary)
        $ecSupp = seedEdgeCaseStudent(
            $db, $instituteId, $principalUserId, $ecBatch2023, $ecIntake2023,
            $ecInfo2023, 1, 24, 'APP/EC/SUPP-001', 'Edge Supplementary Pass Trainee',
            '9900000103', 'edge.supp@test.local', '2023-08-26', 'APPROVED',
            'SIDH_VERIFIED', 'PRN99000000103', 'SRN99000103', 'SIDH-EC-SUPP-001'
        );
        $edgeSuppPassEnrollmentId = $ecSupp['enrollment_id'];
        $enrollmentIds[$edgeSuppPassEnrollmentId] = $ecSupp;
    }

    echo "Total enrollments created: " . count($enrollmentIds) . "\n";

    // ==========================================
    // 9. FEE STRUCTURES AND FEE ACCOUNTS
    // ==========================================
    echo "\n9. Creating Fee Structures and Accounts...\n";

    $feeHeads = [
        ['code' => 'TUITION',   'name' => 'Tuition Fee',       'desc' => 'Annual tuition fee'],
        ['code' => 'DEV',       'name' => 'Development Fee',   'desc' => 'Institute development fee'],
        ['code' => 'LAB',       'name' => 'Laboratory Fee',    'desc' => 'Lab and practical fee'],
        ['code' => 'LIB',       'name' => 'Library Fee',       'desc' => 'Library and reading room fee'],
        ['code' => 'EXAM',      'name' => 'Examination Fee',   'desc' => 'Internal examination fee'],
        ['code' => 'CAUTION',   'name' => 'Caution Money',     'desc' => 'Refundable caution deposit'],
        ['code' => 'UNIFORM',   'name' => 'Uniform Fee',       'desc' => 'Uniform and kit fee'],
        ['code' => 'INSURANCE', 'name' => 'Student Insurance', 'desc' => 'Group insurance premium'],
    ];

    $feeHeadIds = [];
    $feeHeadNamesById = [];
    foreach ($feeHeads as $fh) {
        $fhId = getOrInsertId(
            $db,
            "SELECT id FROM fee_heads WHERE institute_id = ? AND head_code = ?",
            [$instituteId, $fh['code']],
            "INSERT IGNORE INTO fee_heads (institute_id, head_code, head_name, description, status)
             VALUES (?, ?, ?, ?, 'ACTIVE')",
            [$instituteId, $fh['code'], $fh['name'], $fh['desc']]
        );
        $feeHeadIds[$fh['code']] = $fhId;
        $feeHeadNamesById[$fhId] = $fh['name'];
    }

    $feeStructures = [
        ['trade_id' => 1, 'name' => 'Electrician Fee Structure 2023-24', 'version' => 1, 'eff_from' => '2023-01-01', 'items' => [
            'TUITION' => 12000, 'DEV' => 3000, 'LAB' => 5000, 'LIB' => 1000, 'EXAM' => 1500, 'CAUTION' => 2000, 'UNIFORM' => 2500, 'INSURANCE' => 500,
        ]],
        ['trade_id' => 1, 'name' => 'Electrician Fee Structure 2025-26', 'version' => 2, 'eff_from' => '2025-01-01', 'items' => [
            'TUITION' => 14000, 'DEV' => 3500, 'LAB' => 6000, 'LIB' => 1200, 'EXAM' => 1800, 'CAUTION' => 2000, 'UNIFORM' => 3000, 'INSURANCE' => 600,
        ]],
        ['trade_id' => 2, 'name' => 'Fitter Fee Structure 2023-24', 'version' => 1, 'eff_from' => '2023-01-01', 'items' => [
            'TUITION' => 12000, 'DEV' => 3000, 'LAB' => 5000, 'LIB' => 1000, 'EXAM' => 1500, 'CAUTION' => 2000, 'UNIFORM' => 2500, 'INSURANCE' => 500,
        ]],
        ['trade_id' => 2, 'name' => 'Fitter Fee Structure 2025-26', 'version' => 2, 'eff_from' => '2025-01-01', 'items' => [
            'TUITION' => 14000, 'DEV' => 3500, 'LAB' => 6000, 'LIB' => 1200, 'EXAM' => 1800, 'CAUTION' => 2000, 'UNIFORM' => 3000, 'INSURANCE' => 600,
        ]],
        ['trade_id' => $dieselTradeId, 'name' => 'Mechanic Diesel Fee Structure 2023-24', 'version' => 1, 'eff_from' => '2023-01-01', 'items' => [
            'TUITION' => 8000, 'DEV' => 2000, 'LAB' => 3000, 'LIB' => 500, 'EXAM' => 1000, 'CAUTION' => 1500, 'UNIFORM' => 1500, 'INSURANCE' => 300,
        ]],
        ['trade_id' => $dieselTradeId, 'name' => 'Mechanic Diesel Fee Structure 2025-26', 'version' => 2, 'eff_from' => '2025-01-01', 'items' => [
            'TUITION' => 9500, 'DEV' => 2500, 'LAB' => 3500, 'LIB' => 600, 'EXAM' => 1200, 'CAUTION' => 1500, 'UNIFORM' => 1800, 'INSURANCE' => 400,
        ]],
        ['trade_id' => 4, 'name' => 'Data Entry Operator Fee Structure 2025-26', 'version' => 2, 'eff_from' => '2025-01-01', 'items' => [
            'TUITION' => 6000, 'DEV' => 1500, 'LAB' => 2000, 'LIB' => 400, 'EXAM' => 800, 'CAUTION' => 1000, 'UNIFORM' => 1200, 'INSURANCE' => 300,
        ]],
    ];

    $feeStructureIds = [];
    foreach ($feeStructures as $fsData) {
        $structPrefix = match ((int) $fsData['trade_id']) {
            1 => 'ELEC',
            2 => 'FIT',
            3 => 'DSL',
            4 => 'DEO',
            default => 'TR' . $fsData['trade_id'],
        };
        $structCode = $structPrefix . '-' . $fsData['version'];
        $stmt = $db->prepare("SELECT id FROM fee_structures WHERE institute_id = ? AND cts_trade_id = ? AND version_no = ?");
        $stmt->execute([$instituteId, $fsData['trade_id'], $fsData['version']]);
        $fsId = $stmt->fetchColumn();
        $isNewStructure = false;
        if ($fsId !== false) {
            $fsId = (int) $fsId;
        } else {
            // Only one ACTIVE structure per trade (uq_fee_structure_active_trade): retire any
            // existing ACTIVE version first, as fees.approve activation does in the app.
            $db->prepare("
                UPDATE fee_structures
                SET status = 'INACTIVE',
                    effective_to = COALESCE(effective_to, GREATEST(effective_from, ?))
                WHERE institute_id = ? AND cts_trade_id = ? AND status = 'ACTIVE'
            ")->execute([
                date('Y-m-d', strtotime($fsData['eff_from'] . ' -1 day')),
                $instituteId, $fsData['trade_id'],
            ]);
            $db->prepare("
                INSERT INTO fee_structures
                (institute_id, cts_trade_id, structure_code, structure_name, version_no, effective_from, effective_to, status, created_by, activated_by, activated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, 1, NOW())
            ")->execute([
                $instituteId, $fsData['trade_id'], $structCode, $fsData['name'], $fsData['version'], $fsData['eff_from'],
                $fsData['version'] === 1 ? '2024-12-31' : null, $fsData['version'] === 1 ? 'INACTIVE' : 'ACTIVE',
            ]);
            $fsId = (int) $db->lastInsertId();
            $isNewStructure = true;
        }
        $feeStructureIds["{$fsData['trade_id']}_{$fsData['version']}"] = $fsId;

        $itemCountStmt = $db->prepare("SELECT COUNT(*) FROM fee_structure_items WHERE institute_id = ? AND fee_structure_id = ?");
        $itemCountStmt->execute([$instituteId, $fsId]);
        $hasExistingItems = ((int) $itemCountStmt->fetchColumn()) > 0;
        if (!$isNewStructure && $hasExistingItems) {
            echo "  Fee Structure {$structCode} for Trade {$fsData['trade_id']} -> ID: {$fsId} (kept existing items)\n";
            continue;
        }

        foreach ($fsData['items'] as $headCode => $amount) {
            $headId = $feeHeadIds[$headCode] ?? null;
            if (!$headId) {
                continue;
            }
            getOrInsertId(
                $db,
                "SELECT id FROM fee_structure_items WHERE institute_id = ? AND fee_structure_id = ? AND fee_head_id = ?",
                [$instituteId, $fsId, $headId],
                "INSERT IGNORE INTO fee_structure_items (institute_id, fee_structure_id, fee_head_id, amount)
                 VALUES (?, ?, ?, ?)",
                [$instituteId, $fsId, $headId, $amount]
            );
        }
        echo "  Fee Structure {$structCode} for Trade {$fsData['trade_id']} -> ID: {$fsId}\n";
    }

    $feeAccountIds = [];
    $enrollmentToFeeAccount = [];
    foreach ($enrollmentIds as $enrollId => $einfo) {
        $studentId = $einfo['student_id'];
        $tradeId = $einfo['trade_id'];
        $admDate = $einfo['admission_date'];

        $admYear = (int)date('Y', strtotime($admDate));
        $fsVersion = ($admYear >= 2025) ? 2 : 1;
        $fsId = $feeStructureIds["{$tradeId}_{$fsVersion}"] ?? null;
        if (!$fsId) {
            continue;
        }

        $dueDate = date('Y-m-d', strtotime('+30 days', strtotime($admDate)));
        $faId = getOrInsertId(
            $db,
            "SELECT id FROM student_fee_accounts WHERE institute_id = ? AND enrollment_id = ?",
            [$instituteId, $enrollId],
            "INSERT IGNORE INTO student_fee_accounts (institute_id, enrollment_id, fee_structure_id, account_status, next_due_date)
             VALUES (?, ?, ?, 'OPEN', ?)",
            [$instituteId, $enrollId, $fsId, $dueDate]
        );

        if ($faId) {
            $feeAccountIds[$faId] = [
                'enrollment_id' => $enrollId,
                'student_id' => $studentId,
                'fs_id' => $fsId,
                'admission_date' => $admDate,
            ];
            $enrollmentToFeeAccount[$enrollId] = $faId;

            $stmt = $db->prepare("SELECT id, fee_head_id, amount FROM fee_structure_items WHERE institute_id = ? AND fee_structure_id = ?");
            $stmt->execute([$instituteId, $fsId]);
            $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($items as $item) {
                $sourceItemId = (int)$item['id'];
                $headId = (int)$item['fee_head_id'];
                $amount = (float)$item['amount'];
                $headName = $feeHeadNamesById[$headId] ?? 'Fee Charge';

                $stmtCheck = $db->prepare("
                    SELECT id FROM student_fee_charges
                    WHERE institute_id = ? AND student_fee_account_id = ? AND source_structure_item_id = ?
                ");
                $stmtCheck->execute([$instituteId, $faId, $sourceItemId]);
                $chargeId = $stmtCheck->fetchColumn();

                if (!$chargeId) {
                    $stmtInsCharge = $db->prepare("
                        INSERT INTO student_fee_charges
                        (institute_id, student_fee_account_id, fee_head_id, source_structure_item_id, fee_structure_id, description, amount, charged_at, created_by)
                        VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), 1)
                    ");
                    $stmtInsCharge->execute([$instituteId, $faId, $headId, $sourceItemId, $fsId, $headName, $amount]);
                    $chargeId = (int)$db->lastInsertId();
                } else {
                    $chargeId = (int)$chargeId;
                }

                $stmtCheckLedger = $db->prepare("
                    SELECT id FROM student_fee_ledger_entries
                    WHERE institute_id = ? AND student_fee_account_id = ? AND entry_type = 'CHARGE' AND source_type = 'CHARGE' AND source_id = ?
                ");
                $stmtCheckLedger->execute([$instituteId, $faId, $chargeId]);
                if (!$stmtCheckLedger->fetchColumn()) {
                    $stmtLedger = $db->prepare("
                        INSERT INTO student_fee_ledger_entries
                        (institute_id, student_fee_account_id, entry_type, source_type, source_id, debit_amount, credit_amount, posted_at, posted_by)
                        VALUES (?, ?, 'CHARGE', 'CHARGE', ?, ?, 0, NOW(), 1)
                    ");
                    $stmtLedger->execute([$instituteId, $faId, $chargeId, $amount]);
                }
            }
        }
    }

    echo "Total fee accounts created: " . count($feeAccountIds) . "\n";

    // ==========================================
    // 10. PAYMENTS - Various payment scenarios + Overpayment Edge Case
    // ==========================================
    echo "\n10. Creating Payments...\n";

    $paymentCount = 0;
    $receiptCount = 0;
    $paymentMethods = ['CASH', 'UPI', 'BANK_TRANSFER', 'CARD', 'CHEQUE'];
    $edgeOverpayAccountId = $edgeOverpayEnrollmentId ? ($enrollmentToFeeAccount[$edgeOverpayEnrollmentId] ?? null) : null;
    $edgeVoidAccountId = $edgeVoidReceiptEnrollmentId ? ($enrollmentToFeeAccount[$edgeVoidReceiptEnrollmentId] ?? null) : null;

    foreach ($feeAccountIds as $faId => $faInfo) {
        $accountAdmDate = $faInfo['admission_date'];

        $stmt = $db->prepare("SELECT SUM(amount) AS total FROM student_fee_charges WHERE institute_id = ? AND student_fee_account_id = ?");
        $stmt->execute([$instituteId, $faId]);
        $totalCharges = round((float)($stmt->fetchColumn() ?: 0), 2);
        if ($totalCharges <= 0) {
            continue;
        }

        // Explicit Overpayment Edge Case: pay totalCharges + 2500.00 in two payments
        if ($edgeOverpayAccountId && (int)$faId === (int)$edgeOverpayAccountId) {
            $paymentAmounts = [$totalCharges, 2500.00];
        } else {
            $scenario = rand(1, 100);
            if ($scenario <= 40) {
                $paymentAmounts = [$totalCharges];
            } elseif ($scenario <= 70) {
                $firstPay = round($totalCharges * ((40 + rand(0, 30)) / 100), 2);
                $secondPay = round($totalCharges - $firstPay, 2);
                $paymentAmounts = [$firstPay, $secondPay];
            } elseif ($scenario <= 85) {
                $firstPay = round($totalCharges * 0.3, 2);
                $secondPay = round($totalCharges * 0.3, 2);
                $thirdPay = round($totalCharges - $firstPay - $secondPay, 2);
                $paymentAmounts = [$firstPay, $secondPay, $thirdPay];
            } else {
                $partial = round($totalCharges * ((30 + rand(0, 40)) / 100), 2);
                $paymentAmounts = [$partial];
            }
        }

        foreach ($paymentAmounts as $amount) {
            if ($amount <= 0) {
                continue;
            }
            $paymentCount++;

            $paymentNumber = 'PAY-' . sprintf('%06d', $paymentCount);
            $idempotencyKey = 'idem-' . $paymentNumber . '-' . rand(1000, 9999);
            $paymentDate = date('Y-m-d H:i:s', strtotime($accountAdmDate) + rand(0, 365 * 24 * 3600));
            $method = ($edgeVoidAccountId && (int)$faId === (int)$edgeVoidAccountId) ? 'UPI' : $paymentMethods[array_rand($paymentMethods)];

            $refNo = null;
            if ($method === 'UPI') {
                $refNo = 'UPI' . rand(100000000, 999999999);
            } elseif ($method === 'BANK_TRANSFER') {
                $refNo = 'NEFT' . rand(100000000, 999999999);
            } elseif ($method === 'CARD') {
                $refNo = 'CARD' . rand(100000000, 999999999);
            } elseif ($method === 'CHEQUE') {
                $refNo = 'CHQ' . rand(100000000, 999999999);
            }

            $drawerId = null;
            if ($method === 'CASH') {
                $stmt = $db->prepare("SELECT id FROM cash_drawer_sessions WHERE institute_id = ? AND status = 'OPEN' LIMIT 1");
                $stmt->execute([$instituteId]);
                $drawerId = $stmt->fetchColumn();
                if (!$drawerId) {
                    $stmt = $db->prepare("
                        INSERT INTO cash_drawer_sessions (institute_id, opened_by, opened_at, opening_balance, status)
                        VALUES (?, 1, NOW(), 0, 'OPEN')
                    ");
                    $stmt->execute([$instituteId]);
                    $drawerId = (int)$db->lastInsertId();
                    // Opening balance lives on the drawer session only (chk_cash_movement_amount requires amount > 0).
                } else {
                    $drawerId = (int)$drawerId;
                }
            }

            $paymentId = getOrInsertId(
                $db,
                "SELECT id FROM fee_payments WHERE institute_id = ? AND payment_number = ?",
                [$instituteId, $paymentNumber],
                "INSERT IGNORE INTO fee_payments
                 (institute_id, student_fee_account_id, payment_number, idempotency_key, amount, payment_method, reference_number, payment_date, status, collected_by, cash_drawer_session_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'POSTED', 1, ?)",
                [$instituteId, $faId, $paymentNumber, $idempotencyKey, $amount, $method, $refNo, $paymentDate, $drawerId]
            );

            if ($paymentId) {
                $stmt = $db->prepare("
                    SELECT sfc.id, sfc.amount,
                           (sfc.amount - COALESCE((SELECT SUM(fpa.allocated_amount) FROM fee_payment_allocations fpa WHERE fpa.student_fee_charge_id = sfc.id), 0)) AS outstanding
                    FROM student_fee_charges sfc
                    WHERE sfc.institute_id = ? AND sfc.student_fee_account_id = ?
                    ORDER BY sfc.charged_at
                ");
                $stmt->execute([$instituteId, $faId]);
                $charges = $stmt->fetchAll(PDO::FETCH_ASSOC);

                $remainingToAllocate = $amount;
                $totalAllocatedForPayment = 0.0;
                foreach ($charges as $charge) {
                    if ($remainingToAllocate <= 0) {
                        break;
                    }
                    $outstanding = round((float)$charge['outstanding'], 2);
                    $allocAmount = round(min($outstanding, $remainingToAllocate), 2);
                    if ($allocAmount <= 0) {
                        continue;
                    }

                    $stmt = $db->prepare("
                        INSERT IGNORE INTO fee_payment_allocations (institute_id, fee_payment_id, student_fee_charge_id, student_fee_account_id, allocated_amount)
                        VALUES (?, ?, ?, ?, ?)
                    ");
                    $stmt->execute([$instituteId, $paymentId, $charge['id'], $faId, $allocAmount]);
                    $remainingToAllocate = round($remainingToAllocate - $allocAmount, 2);
                    $totalAllocatedForPayment = round($totalAllocatedForPayment + $allocAmount, 2);
                }

                // Post PAYMENT ledger entry for the full payment amount (including any overpayment credit)
                $stmt = $db->prepare("
                    INSERT IGNORE INTO student_fee_ledger_entries
                    (institute_id, student_fee_account_id, entry_type, source_type, source_id, debit_amount, credit_amount, posted_at, posted_by)
                    VALUES (?, ?, 'PAYMENT', 'PAYMENT', ?, 0, ?, NOW(), 1)
                ");
                $stmt->execute([$instituteId, $faId, $paymentId, $amount]);

                $receiptCount++;
                $receiptNumber = 'RCT-' . sprintf('%06d', $receiptCount);
                $stmt = $db->prepare("
                    INSERT IGNORE INTO fee_receipts
                    (institute_id, payment_id, student_fee_account_id, receipt_number, received_amount, payment_method, payment_reference, issued_at, issued_by, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, 'ISSUED')
                ");
                $stmt->execute([$instituteId, $paymentId, $faId, $receiptNumber, $amount, $method, $refNo, $paymentDate]);

                $stmt = $db->prepare("SELECT COALESCE(SUM(amount), 0) AS total_charges FROM student_fee_charges WHERE institute_id = ? AND student_fee_account_id = ?");
                $stmt->execute([$instituteId, $faId]);
                $currentCharges = round((float)$stmt->fetchColumn(), 2);

                $stmt = $db->prepare("SELECT COALESCE(SUM(amount), 0) AS total_paid FROM fee_payments WHERE institute_id = ? AND student_fee_account_id = ? AND status = 'POSTED'");
                $stmt->execute([$instituteId, $faId]);
                $currentPaid = round((float)$stmt->fetchColumn(), 2);

                $balance = round($currentCharges - $currentPaid, 2);
                if ($balance > 0) {
                    $newDueDate = date('Y-m-d', strtotime('+30 days', strtotime($paymentDate)));
                    $stmt = $db->prepare("UPDATE student_fee_accounts SET next_due_date = ? WHERE id = ?");
                    $stmt->execute([$newDueDate, $faId]);

                    $stmt = $db->prepare("
                        INSERT INTO fee_due_updates (institute_id, student_fee_account_id, payment_id, previous_due_date, next_due_date, change_source, reason, updated_by)
                        VALUES (?, ?, ?, ?, ?, 'PAYMENT', 'Payment received, new due date set', 1)
                    ");
                    $stmt->execute([$instituteId, $faId, $paymentId, $accountAdmDate, $newDueDate]);
                } else {
                    $stmt = $db->prepare("UPDATE student_fee_accounts SET next_due_date = NULL WHERE id = ?");
                    $stmt->execute([$faId]);

                    $stmt = $db->prepare("
                        INSERT INTO fee_due_updates (institute_id, student_fee_account_id, payment_id, previous_due_date, next_due_date, change_source, reason, updated_by)
                        VALUES (?, ?, ?, ?, NULL, 'SETTLEMENT', 'Account settled or in credit', 1)
                    ");
                    $stmt->execute([$instituteId, $faId, $paymentId, $accountAdmDate]);
                }

                if ($method === 'CASH' && $drawerId) {
                    $stmt = $db->prepare("
                        INSERT INTO cash_drawer_movements (institute_id, cash_drawer_session_id, movement_type, source_type, source_id, amount, created_by)
                        VALUES (?, ?, 'PAYMENT_IN', 'PAYMENT', ?, ?, 1)
                    ");
                    $stmt->execute([$instituteId, $drawerId, $paymentId, $amount]);
                }
            }
        }
    }

    echo "Total payments: {$paymentCount}, Total receipts: {$receiptCount}\n";

    // ==========================================
    // 11. EXAMINATION RECORDS + Supplementary Pass Edge Case
    // ==========================================
    echo "\n11. Creating Examination Records...\n";

    $ctsSubjects = [
        1 => [
            1 => ['Trade Practical', 'Formative Assessment', 'Trade Theory', 'Workshop Calculation and Science', 'Engineering Drawing', 'Employability Skills'],
            2 => ['Trade Practical', 'Formative Assessment', 'Trade Theory', 'Workshop Calculation and Science', 'Engineering Drawing', 'Employability Skills'],
        ],
        2 => [
            1 => ['Trade Practical', 'Formative Assessment', 'Trade Theory', 'Workshop Calculation and Science', 'Engineering Drawing', 'Employability Skills'],
            2 => ['Trade Practical', 'Formative Assessment', 'Trade Theory', 'Workshop Calculation and Science', 'Engineering Drawing', 'Employability Skills'],
        ],
        $dieselTradeId => [
            1 => ['Trade Practical', 'Formative Assessment', 'Trade Theory', 'Workshop Calculation and Science', 'Engineering Drawing', 'Employability Skills'],
        ],
        4 => [
            1 => ['Trade Practical', 'Formative Assessment', 'Trade Theory', 'Employability Skills'],
        ],
    ];

    $passMarks = [
        'Trade Practical' => 60,
        'Formative Assessment' => 60,
        'Trade Theory' => 33,
        'Workshop Calculation and Science' => 33,
        'Engineering Drawing' => 33,
        'Employability Skills' => 33,
    ];

    $attemptCount = 0;
    $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');

    foreach ($enrollmentIds as $enrollId => $einfo) {
        // Explicit Supplementary Pass Edge Case is seeded deterministically below
        if ($edgeSuppPassEnrollmentId && (int)$enrollId === (int)$edgeSuppPassEnrollmentId) {
            continue;
        }
        // AITT results are recorded only for SIDH-confirmed (ACTIVE) enrollments with a PRN.
        if (empty($einfo['confirmed'])) {
            continue;
        }

        $batchId = (int)$einfo['batch_id'];
        $tradeId = (int)$einfo['trade_id'];
        $duration = (int)$einfo['duration'];

        $courseYears = ($duration === 24) ? [1, 2] : [1];

        $stmt = $db->prepare("SELECT course_year, expected_end_date FROM batch_course_years WHERE institute_id = ? AND batch_id = ?");
        $stmt->execute([$instituteId, $batchId]);
        $cyEndDates = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        if (empty($cyEndDates)) {
            continue;
        }

        foreach ($courseYears as $cy) {
            if (empty($cyEndDates[$cy])) {
                continue;
            }
            $cyEndDate = $cyEndDates[$cy];

            $examDate = date('Y-m-d', strtotime('+30 days', strtotime($cyEndDate)));
            $declDate = date('Y-m-d', strtotime('+60 days', strtotime($cyEndDate)));

            // A result cannot be declared in the future.
            if ($declDate > $today) {
                continue;
            }

            $overallResult = (rand(1, 100) <= 80) ? 'PASS' : 'FAIL';

            $attemptId = getOrInsertId(
                $db,
                "SELECT id FROM student_exam_attempts WHERE institute_id = ? AND enrollment_id = ? AND course_year = ? AND attempt_number = 1",
                [$instituteId, $enrollId, $cy],
                "INSERT IGNORE INTO student_exam_attempts
                 (institute_id, enrollment_id, course_year, attempt_number, attempt_type, result_status, exam_date, result_declared_on, attendance_percentage, recorded_by)
                 VALUES (?, ?, ?, 1, 'MAIN', ?, ?, ?, ?, 1)",
                [$instituteId, $enrollId, $cy, $overallResult, $examDate, $declDate, rand(80, 100)]
            );

            if ($attemptId) {
                $attemptCount++;

                $subjects = $ctsSubjects[$tradeId][$cy] ?? $ctsSubjects[$tradeId][1];
                // A failed attempt has at least one failed subject.
                $mustFail = $overallResult === 'FAIL' ? $subjects[array_rand($subjects)] : null;
                foreach ($subjects as $subj) {
                    $maxMarks = 100;
                    $passMark = $passMarks[$subj] ?? 33;
                    $passThreshold = (int)round($maxMarks * $passMark / 100);

                    if ($overallResult === 'PASS') {
                        $marks = rand($passThreshold, $maxMarks);
                        $subjResult = 'PASS';
                    } else {
                        if ($subj !== $mustFail && rand(1, 100) <= 60) {
                            $marks = rand($passThreshold, $maxMarks);
                            $subjResult = 'PASS';
                        } else {
                            $marks = rand(0, max(0, $passThreshold - 1));
                            $subjResult = 'FAIL';
                        }
                    }

                    $stmt = $db->prepare("
                        INSERT IGNORE INTO student_exam_subject_results
                        (institute_id, exam_attempt_id, subject_name, maximum_marks, marks_obtained, result_status)
                        VALUES (?, ?, ?, ?, ?, ?)
                    ");
                    $stmt->execute([$instituteId, $attemptId, $subj, $maxMarks, $marks, $subjResult]);
                }

                if ($overallResult === 'FAIL') {
                    $numSupp = rand(1, 2);
                    $prevDeclDate = $declDate;
                    $prevAttemptId = $attemptId;

                    for ($suppNum = 2; $suppNum <= $numSupp + 1; $suppNum++) {
                        $suppExamDate = date('Y-m-d', strtotime('+30 days', strtotime($prevDeclDate)));
                        $suppDeclDate = date('Y-m-d', strtotime('+30 days', strtotime($suppExamDate)));
                        if ($suppDeclDate > $today) {
                            break;
                        }
                        $suppOverall = (rand(1, 100) <= 50) ? 'PASS' : 'FAIL';

                        $suppAttemptId = getOrInsertId(
                            $db,
                            "SELECT id FROM student_exam_attempts WHERE institute_id = ? AND enrollment_id = ? AND course_year = ? AND attempt_number = ?",
                            [$instituteId, $enrollId, $cy, $suppNum],
                            "INSERT IGNORE INTO student_exam_attempts
                             (institute_id, enrollment_id, course_year, attempt_number, attempt_type, result_status, exam_date, result_declared_on, attendance_percentage, recorded_by)
                             VALUES (?, ?, ?, ?, 'SUPPLEMENTARY', ?, ?, ?, ?, 1)",
                            [$instituteId, $enrollId, $cy, $suppNum, $suppOverall, $suppExamDate, $suppDeclDate, rand(75, 95)]
                        );

                        if ($suppAttemptId) {
                            $attemptCount++;

                            $stmt = $db->prepare("
                                SELECT subject_name FROM student_exam_subject_results
                                WHERE institute_id = ? AND exam_attempt_id = ? AND result_status IN ('FAIL', 'ABSENT')
                            ");
                            $stmt->execute([$instituteId, $prevAttemptId]);
                            $failedSubjects = $stmt->fetchAll(PDO::FETCH_COLUMN);

                            $mustFail = $suppOverall === 'FAIL' ? $failedSubjects[array_rand($failedSubjects)] : null;
                            foreach ($failedSubjects as $subj) {
                                $maxMarks = 100;
                                $passMark = $passMarks[$subj] ?? 33;
                                $passThreshold = (int)round($maxMarks * $passMark / 100);

                                if ($suppOverall === 'PASS') {
                                    $marks = rand($passThreshold, $maxMarks);
                                    $subjResult = 'PASS';
                                } else {
                                    if ($subj !== $mustFail && rand(1, 100) <= 60) {
                                        $marks = rand($passThreshold, $maxMarks);
                                        $subjResult = 'PASS';
                                    } else {
                                        $marks = rand(0, max(0, $passThreshold - 1));
                                        $subjResult = 'FAIL';
                                    }
                                }

                                $stmtInsSubj = $db->prepare("
                                    INSERT IGNORE INTO student_exam_subject_results
                                    (institute_id, exam_attempt_id, subject_name, maximum_marks, marks_obtained, result_status)
                                    VALUES (?, ?, ?, ?, ?, ?)
                                ");
                                $stmtInsSubj->execute([$instituteId, $suppAttemptId, $subj, $maxMarks, $marks, $subjResult]);
                            }

                            $prevAttemptId = $suppAttemptId;
                        }

                        // Nothing is left to re-sit after a pass.
                        if ($suppOverall === 'PASS') {
                            break;
                        }
                        $prevDeclDate = $suppDeclDate;
                    }
                }
            }
        }
    }

    // Explicit Supplementary Pass Edge Case: CY1 fails MAIN -> passes SUPPLEMENTARY; CY2 passes MAIN
    if ($edgeSuppPassEnrollmentId && $ecBatch2023) {
        $stmt = $db->prepare("SELECT course_year, expected_end_date FROM batch_course_years WHERE institute_id = ? AND batch_id = ?");
        $stmt->execute([$instituteId, $ecBatch2023]);
        $ecCyEndDates = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        if (!empty($ecCyEndDates[1])) {
            $cy1End = $ecCyEndDates[1];
            $mExam1 = date('Y-m-d', strtotime('+30 days', strtotime($cy1End)));
            $mDecl1 = date('Y-m-d', strtotime('+60 days', strtotime($cy1End)));
            $sExam1 = date('Y-m-d', strtotime('+30 days', strtotime($mDecl1)));
            $sDecl1 = date('Y-m-d', strtotime('+30 days', strtotime($sExam1)));

            $mainAtt1 = getOrInsertId(
                $db,
                "SELECT id FROM student_exam_attempts WHERE institute_id = ? AND enrollment_id = ? AND course_year = 1 AND attempt_number = 1",
                [$instituteId, $edgeSuppPassEnrollmentId],
                "INSERT IGNORE INTO student_exam_attempts
                 (institute_id, enrollment_id, course_year, attempt_number, attempt_type, result_status, exam_date, result_declared_on, attendance_percentage, recorded_by)
                 VALUES (?, ?, 1, 1, 'MAIN', 'FAIL', ?, ?, 86, 1)",
                [$instituteId, $edgeSuppPassEnrollmentId, $mExam1, $mDecl1]
            );
            if ($mainAtt1) {
                $attemptCount++;
                foreach ($ctsSubjects[1][1] as $subj) {
                    $isFailed = ($subj === 'Trade Theory');
                    $marks = $isFailed ? 22 : 78;
                    $res = $isFailed ? 'FAIL' : 'PASS';
                    $db->prepare("
                        INSERT IGNORE INTO student_exam_subject_results
                        (institute_id, exam_attempt_id, subject_name, maximum_marks, marks_obtained, result_status)
                        VALUES (?, ?, ?, 100, ?, ?)
                    ")->execute([$instituteId, $mainAtt1, $subj, $marks, $res]);
                }
            }

            $suppAtt1 = getOrInsertId(
                $db,
                "SELECT id FROM student_exam_attempts WHERE institute_id = ? AND enrollment_id = ? AND course_year = 1 AND attempt_number = 2",
                [$instituteId, $edgeSuppPassEnrollmentId],
                "INSERT IGNORE INTO student_exam_attempts
                 (institute_id, enrollment_id, course_year, attempt_number, attempt_type, result_status, exam_date, result_declared_on, attendance_percentage, recorded_by)
                 VALUES (?, ?, 1, 2, 'SUPPLEMENTARY', 'PASS', ?, ?, 88, 1)",
                [$instituteId, $edgeSuppPassEnrollmentId, $sExam1, $sDecl1]
            );
            if ($suppAtt1) {
                $attemptCount++;
                $db->prepare("
                    INSERT IGNORE INTO student_exam_subject_results
                    (institute_id, exam_attempt_id, subject_name, maximum_marks, marks_obtained, result_status)
                    VALUES (?, ?, 'Trade Theory', 100, 64, 'PASS')
                ")->execute([$instituteId, $suppAtt1]);
            }
        }

        if (!empty($ecCyEndDates[2])) {
            $cy2End = $ecCyEndDates[2];
            $mExam2 = date('Y-m-d', strtotime('+30 days', strtotime($cy2End)));
            $mDecl2 = date('Y-m-d', strtotime('+60 days', strtotime($cy2End)));

            $mainAtt2 = getOrInsertId(
                $db,
                "SELECT id FROM student_exam_attempts WHERE institute_id = ? AND enrollment_id = ? AND course_year = 2 AND attempt_number = 1",
                [$instituteId, $edgeSuppPassEnrollmentId],
                "INSERT IGNORE INTO student_exam_attempts
                 (institute_id, enrollment_id, course_year, attempt_number, attempt_type, result_status, exam_date, result_declared_on, attendance_percentage, recorded_by)
                 VALUES (?, ?, 2, 1, 'MAIN', 'PASS', ?, ?, 91, 1)",
                [$instituteId, $edgeSuppPassEnrollmentId, $mExam2, $mDecl2]
            );
            if ($mainAtt2) {
                $attemptCount++;
                foreach ($ctsSubjects[1][2] as $subj) {
                    $db->prepare("
                        INSERT IGNORE INTO student_exam_subject_results
                        (institute_id, exam_attempt_id, subject_name, maximum_marks, marks_obtained, result_status)
                        VALUES (?, ?, ?, 100, 82, 'PASS')
                    ")->execute([$instituteId, $mainAtt2, $subj]);
                }
            }
        }
    }

    echo "Total exam attempts: {$attemptCount}\n";

    // ==========================================
    // 12. CERTIFICATES
    // ==========================================
    echo "\n12. Creating Certificates...\n";

    $certCount = 0;
    $ntcCounter = 1;

    foreach ($enrollmentIds as $enrollId => $einfo) {
        // The latest attempt of each course year decides the result (an earlier PASS does not count).
        $stmt = $db->prepare("
            SELECT a.course_year, CASE WHEN a.result_status = 'PASS' THEN 1 ELSE 0 END AS has_pass
            FROM student_exam_attempts a
            WHERE a.institute_id = ? AND a.enrollment_id = ?
              AND a.attempt_number = (SELECT MAX(b.attempt_number) FROM student_exam_attempts b
                                      WHERE b.institute_id = a.institute_id AND b.enrollment_id = a.enrollment_id
                                        AND b.course_year = a.course_year)
        ");
        $stmt->execute([$instituteId, $enrollId]);
        $results = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        $allPass = true;
        $requiredYears = ((int)$einfo['duration'] === 24) ? [1, 2] : [1];
        foreach ($requiredYears as $cy) {
            if (empty($results[$cy]) || (int)$results[$cy] !== 1) {
                $allPass = false;
                break;
            }
        }

        if (!$allPass || empty($einfo['confirmed'])) {
            continue;
        }

        // Completion comes first: it needs a confirmed ACTIVE enrollment, and creates the certificate record.
        $db->prepare("
            UPDATE enrollments SET status = 'COMPLETED', ended_at = NOW(), ended_by = 1,
                   ended_reason = 'Every required course year passed (test data)'
            WHERE institute_id = ? AND id = ? AND status = 'ACTIVE'
        ")->execute([$instituteId, $enrollId]);

        $certId = getOrInsertId(
            $db,
            "SELECT id FROM student_certificates WHERE institute_id = ? AND enrollment_id = ? AND certificate_type = 'CTS_FINAL'",
            [$instituteId, $enrollId],
            "INSERT IGNORE INTO student_certificates (institute_id, enrollment_id, certificate_type, issue_status, recorded_by)
             VALUES (?, ?, 'CTS_FINAL', 'NOT_ISSUED', 1)",
            [$instituteId, $enrollId]
        );

        $shouldIssue = ($edgeSuppPassEnrollmentId && (int)$enrollId === (int)$edgeSuppPassEnrollmentId) || (rand(1, 100) <= 80);
        if ($certId && $shouldIssue) {
            $stmtLatestPass = $db->prepare("
                SELECT MAX(result_declared_on)
                FROM student_exam_attempts
                WHERE institute_id = ? AND enrollment_id = ? AND result_status = 'PASS' AND result_declared_on IS NOT NULL
            ");
            $stmtLatestPass->execute([$instituteId, $enrollId]);
            $latestPassDate = $stmtLatestPass->fetchColumn();

            $issueBaseDate = $latestPassDate ?: $einfo['admission_date'];
            $issueDate = date('Y-m-d', strtotime('+15 days', strtotime($issueBaseDate)));
            $issueYear = date('Y', strtotime($issueDate));
            $ntcNumber = "NTC-{$issueYear}-" . sprintf('%06d', $ntcCounter++);

            $stmt = $db->prepare("
                UPDATE student_certificates
                SET issue_status = 'ISSUED', certificate_number = ?, issued_on = ?, issued_by = 1
                WHERE id = ?
            ");
            $stmt->execute([$ntcNumber, $issueDate, $certId]);
            $certCount++;
        }
    }

    echo "Total certificates issued: {$certCount}\n";

    // ==========================================
    // 13. FEE WAIVERS, REFUNDS (Overpayment Edge Case), REVERSALS (Voided Receipt Edge Case)
    // ==========================================
    echo "\n13. Creating Fee Waivers/Refunds/Reversals...\n";

    $waiverCount = 0;
    foreach ($feeAccountIds as $faId => $faInfo) {
        if (rand(1, 100) <= 5) {
            $waiverCount++;
            $waiverNum = 'WVR-' . sprintf('%06d', $waiverCount);
            $waiverAmt = (float)rand(500, 3000);

            $wvId = getOrInsertId(
                $db,
                "SELECT id FROM fee_waivers WHERE institute_id = ? AND waiver_number = ?",
                [$instituteId, $waiverNum],
                "INSERT IGNORE INTO fee_waivers
                 (institute_id, student_fee_account_id, waiver_number, amount, reason, status, requested_by, approved_by, approved_at)
                 VALUES (?, ?, ?, ?, 'Merit-based waiver for test student', 'APPROVED', 1, 1, NOW())",
                [$instituteId, $faId, $waiverNum, $waiverAmt]
            );

            if ($wvId) {
                $stmt = $db->prepare("SELECT id, amount FROM student_fee_charges WHERE institute_id = ? AND student_fee_account_id = ? ORDER BY charged_at LIMIT 1");
                $stmt->execute([$instituteId, $faId]);
                $charge = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($charge) {
                    $allocAmt = min($waiverAmt, (float)$charge['amount']);
                    // The waiver amount must equal its allocations and its ledger credit.
                    $db->prepare("UPDATE fee_waivers SET amount = ? WHERE id = ?")->execute([$allocAmt, $wvId]);
                    $stmt = $db->prepare("
                        INSERT IGNORE INTO fee_waiver_allocations
                        (institute_id, fee_waiver_id, student_fee_charge_id, student_fee_account_id, allocated_amount)
                        VALUES (?, ?, ?, ?, ?)
                    ");
                    $stmt->execute([$instituteId, $wvId, $charge['id'], $faId, $allocAmt]);

                    $stmt = $db->prepare("
                        INSERT IGNORE INTO student_fee_ledger_entries
                        (institute_id, student_fee_account_id, entry_type, source_type, source_id, debit_amount, credit_amount, posted_at, posted_by)
                        VALUES (?, ?, 'WAIVER', 'WAIVER', ?, 0, ?, NOW(), 1)
                    ");
                    $stmt->execute([$instituteId, $faId, $wvId, $allocAmt]);
                }
            }
        }
    }
    echo "Waivers created: {$waiverCount}\n";

    $refundCount = 0;
    foreach ($feeAccountIds as $faId => $faInfo) {
        $stmt = $db->prepare("
            SELECT
                (SELECT COALESCE(SUM(sfc.amount), 0) FROM student_fee_charges sfc
                  WHERE sfc.institute_id = sfa.institute_id AND sfc.student_fee_account_id = sfa.id) AS total_charges,
                (SELECT COALESCE(SUM(fle.credit_amount), 0) FROM student_fee_ledger_entries fle
                  WHERE fle.institute_id = sfa.institute_id AND fle.student_fee_account_id = sfa.id
                    AND fle.entry_type = 'PAYMENT') AS total_payments,
                (SELECT COALESCE(SUM(fle.credit_amount), 0) FROM student_fee_ledger_entries fle
                  WHERE fle.institute_id = sfa.institute_id AND fle.student_fee_account_id = sfa.id
                    AND fle.entry_type = 'WAIVER') AS total_waivers
            FROM student_fee_accounts sfa
            WHERE sfa.institute_id = ? AND sfa.id = ?
        ");
        $stmt->execute([$instituteId, $faId]);
        $bal = $stmt->fetch(PDO::FETCH_ASSOC);

        $credit = $bal ? (((float)$bal['total_payments'] + (float)$bal['total_waivers']) - (float)$bal['total_charges']) : 0.0;
        $isExplicitOverpay = ($edgeOverpayAccountId && (int)$faId === (int)$edgeOverpayAccountId);

        if ($credit > 100 && ($isExplicitOverpay || rand(1, 100) <= 10)) {
            $refundCount++;
            $refundAmt = $isExplicitOverpay ? min($credit, 2500.00) : min($credit, (float)rand(500, 5000));
            $refNum = 'RFD-' . sprintf('%06d', $refundCount);
            $refRef = 'NEFT' . rand(100000000, 999999999);

            $rfId = getOrInsertId(
                $db,
                "SELECT id FROM fee_refunds WHERE institute_id = ? AND refund_number = ?",
                [$instituteId, $refNum],
                "INSERT IGNORE INTO fee_refunds
                 (institute_id, student_fee_account_id, refund_number, amount, refund_method, reference_number, reason, status, requested_by, approved_by, approved_at, paid_by, refunded_at)
                 VALUES (?, ?, ?, ?, 'BANK_TRANSFER', ?, 'Refund of excess overpayment', 'PAID', 1, 1, NOW(), 1, NOW())",
                [$instituteId, $faId, $refNum, $refundAmt, $refRef]
            );

            if ($rfId) {
                $stmt = $db->prepare("
                    INSERT IGNORE INTO student_fee_ledger_entries
                    (institute_id, student_fee_account_id, entry_type, source_type, source_id, debit_amount, credit_amount, posted_at, posted_by)
                    VALUES (?, ?, 'REFUND', 'REFUND', ?, ?, 0, NOW(), 1)
                ");
                $stmt->execute([$instituteId, $faId, $rfId, $refundAmt]);
            }
        }
    }
    echo "Refunds created: {$refundCount}\n";

    $reversalCount = 0;
    foreach ($feeAccountIds as $faId => $faInfo) {
        $isExplicitVoid = ($edgeVoidAccountId && (int)$faId === (int)$edgeVoidAccountId);

        $stmt = $db->prepare("SELECT id, amount FROM fee_payments WHERE institute_id = ? AND student_fee_account_id = ? AND status = 'POSTED' ORDER BY id ASC LIMIT 1");
        $stmt->execute([$instituteId, $faId]);
        $paymentRow = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($paymentRow && ($isExplicitVoid || rand(1, 100) <= 3)) {
            $paymentId = (int)$paymentRow['id'];
            $payAmt = (float)$paymentRow['amount'];
            $reversalCount++;
            $revNum = 'REV-' . sprintf('%06d', $reversalCount);

            $revId = getOrInsertId(
                $db,
                "SELECT id FROM fee_payment_reversals WHERE institute_id = ? AND reversal_number = ?",
                [$instituteId, $revNum],
                "INSERT IGNORE INTO fee_payment_reversals
                 (institute_id, original_payment_id, reversal_number, reason, status, requested_by, approved_by, reversed_at)
                 VALUES (?, ?, ?, 'Payment reversed and receipt voided for test case', 'EXECUTED', 1, 1, NOW())",
                [$instituteId, $paymentId, $revNum]
            );

            if ($revId) {
                $stmt = $db->prepare("UPDATE fee_payments SET status = 'REVERSED' WHERE id = ?");
                $stmt->execute([$paymentId]);

                $stmt = $db->prepare("UPDATE fee_receipts SET status = 'VOID', voided_at = NOW(), void_reason = 'Payment reversed' WHERE payment_id = ?");
                $stmt->execute([$paymentId]);

                $stmt = $db->prepare("
                    INSERT IGNORE INTO student_fee_ledger_entries
                    (institute_id, student_fee_account_id, entry_type, source_type, source_id, debit_amount, credit_amount, posted_at, posted_by)
                    VALUES (?, ?, 'REVERSAL', 'REVERSAL', ?, ?, 0, NOW(), 1)
                ");
                $stmt->execute([$instituteId, $faId, $revId, $payAmt]);

                $stmt = $db->prepare("
                    INSERT INTO fee_due_updates (institute_id, student_fee_account_id, payment_id, previous_due_date, next_due_date, change_source, reason, updated_by)
                    VALUES (?, ?, ?, NULL, DATE_ADD(NOW(), INTERVAL 30 DAY), 'REVERSAL', 'Payment reversed, due date reset', 1)
                ");
                $stmt->execute([$instituteId, $faId, $paymentId]);
                $db->prepare("UPDATE student_fee_accounts SET next_due_date = DATE_ADD(CURDATE(), INTERVAL 30 DAY) WHERE id = ?")->execute([$faId]);
            }
        }
    }
    // A waiver can settle an account: no balance, no due date.
    $db->prepare("
        UPDATE student_fee_accounts f SET f.next_due_date = NULL
        WHERE f.institute_id = ? AND f.next_due_date IS NOT NULL
          AND (SELECT COALESCE(SUM(l.debit_amount - l.credit_amount), 0) FROM student_fee_ledger_entries l
               WHERE l.institute_id = f.institute_id AND l.student_fee_account_id = f.id) <= 0
    ")->execute([$instituteId]);
    echo "Reversals created: {$reversalCount}\n";

    // ==========================================
    // 14. ADMISSION FORM FIELDS (9 and 11 December 2026)
    // ==========================================
    // Fills what the current form requires, so a seeded application can be edited; only empty values are filled.
    echo "\n14. Completing Admission Form Fields...\n";
    $seeded = "s.institute_id = {$instituteId} AND s.email LIKE '%@test.local'";
    $db->exec("UPDATE students s SET
                 nationality = COALESCE(nationality, 'Indian'), marital_status = COALESCE(marital_status, 'UNMARRIED'),
                 aadhaar_not_available = COALESCE(aadhaar_not_available, uid_hash IS NULL),
                 perm_post_office = COALESCE(perm_post_office, 'Patna GPO'), perm_police_station = COALESCE(perm_police_station, 'Kotwali')
               WHERE {$seeded}");
    // A seeded 12th record makes 12th the highest qualification.
    $db->exec("UPDATE students s JOIN student_qualifications q ON q.student_id = s.id AND q.institute_id = s.institute_id
                 AND q.qualification_level = '12TH' AND q.removed_at IS NULL
               SET s.highest_qualification = '12TH' WHERE {$seeded} AND s.highest_qualification = '10TH'");
    // Two in three come from ITICAT counselling, the rest from a management seat. One in four pending applications still
    // awaits the medical certificate.
    $db->exec("UPDATE admissions a JOIN students s ON s.id = a.student_id AND s.institute_id = a.institute_id SET
                 a.iticat_roll_number = IF(a.id % 3, CONCAT('ITICAT', a.id), NULL), a.iticat_rank = IF(a.id % 3, a.id, NULL),
                 a.allotment_letter_number = IF(a.id % 3, CONCAT('AL/', a.id), NULL),
                 a.allotment_round = IF(a.id % 3, 'ROUND_1', NULL),
                 a.admission_source = IF(a.id % 3, 'ITICAT_COUNSELLING', 'MANAGEMENT'),
                 a.bc_ebc_certificate_number = IF(s.state_reservation_category IN ('SC','ST','BC','EBC','RCG'), CONCAT('CASTE/', a.id), NULL),
                 a.bc_ebc_certificate_issue_date = IF(s.state_reservation_category IN ('SC','ST','BC','EBC','RCG'), DATE_SUB(a.admitted_on, INTERVAL 60 DAY), NULL),
                 a.caste_certificate_authority = IF(s.state_reservation_category IN ('SC','ST','BC','EBC','RCG'), 'Circle Officer, Patna', NULL),
                 a.ews_certificate_number = IF(s.economically_weaker_section OR s.state_reservation_category = 'EWS', CONCAT('EWS/', a.id), NULL),
                 a.residential_certificate_number = IF(s.bihar_domicile, CONCAT('RES/', a.id), NULL),
                 a.other_quota = 'NONE', a.hostel_required = 0, a.anti_ragging_undertaking = 1, a.declared_place = 'Patna',
                 a.medical_fitness_certified = IF(a.admission_status = 'APPROVED' OR a.id % 4, 1, 0)
               WHERE {$seeded} AND a.admission_source IS NULL");
    // Document details and previous ITI / CTS training (17 December 2026): deterministic samples for the new
    // optional fields. Details stay NULL where their answer does not apply.
    $db->exec("UPDATE admissions a JOIN students s ON s.id = a.student_id AND s.institute_id = a.institute_id SET
                 a.ews_certificate_issue_date = COALESCE(a.ews_certificate_issue_date, DATE_SUB(a.admitted_on, INTERVAL 45 DAY)),
                 a.ews_certificate_authority = COALESCE(a.ews_certificate_authority, 'Circle Officer, Patna')
               WHERE {$seeded} AND a.ews_certificate_number IS NOT NULL");
    $db->exec("UPDATE admissions a JOIN students s ON s.id = a.student_id AND s.institute_id = a.institute_id SET
                 a.residential_certificate_issue_date = COALESCE(a.residential_certificate_issue_date, DATE_SUB(a.admitted_on, INTERVAL 30 DAY)),
                 a.residential_certificate_authority = COALESCE(a.residential_certificate_authority, 'Circle Officer, Patna')
               WHERE {$seeded} AND a.residential_certificate_number IS NOT NULL");
    $db->exec("UPDATE admissions a JOIN students s ON s.id = a.student_id AND s.institute_id = a.institute_id SET
                 a.medical_certificate_number = COALESCE(a.medical_certificate_number, CONCAT('MED/', a.id)),
                 a.medical_certificate_issue_date = COALESCE(a.medical_certificate_issue_date, DATE_SUB(a.admitted_on, INTERVAL 7 DAY)),
                 a.medical_certificate_issuer = COALESCE(a.medical_certificate_issuer,
                   ELT(1 + (a.id % 3), 'Dr. A. K. Sharma, MBBS', 'Dr. S. Kumari, MBBS', 'Dr. M. Alam, MBBS'))
               WHERE {$seeded} AND a.medical_fitness_certified = 1");
    $db->exec("UPDATE admissions a JOIN students s ON s.id = a.student_id AND s.institute_id = a.institute_id SET
                 a.tc_certificate_number = COALESCE(a.tc_certificate_number, CONCAT('TC/', a.id)),
                 a.tc_certificate_issue_date = COALESCE(a.tc_certificate_issue_date, DATE_SUB(a.admitted_on, INTERVAL 20 DAY)),
                 a.tc_certificate_issuing_school = COALESCE(a.tc_certificate_issuing_school,
                   (SELECT q.institution_name FROM student_qualifications q
                     WHERE q.institute_id = a.institute_id AND q.student_id = a.student_id AND q.removed_at IS NULL
                       AND q.institution_name IS NOT NULL ORDER BY q.id LIMIT 1))
               WHERE {$seeded}");
    $db->exec("UPDATE admissions a JOIN students s ON s.id = a.student_id AND s.institute_id = a.institute_id SET
                 a.previous_iti_training = IF(a.id % 7 = 0, 1, 0)
               WHERE {$seeded} AND a.previous_iti_training IS NULL");
    $db->exec("UPDATE admissions a JOIN students s ON s.id = a.student_id AND s.institute_id = a.institute_id SET
                 a.previous_iti_name = COALESCE(a.previous_iti_name,
                   ELT(1 + (a.id % 4), 'Government ITI, Patna', 'Government ITI, Muzaffarpur', 'Government ITI, Gaya', 'Government ITI, Bhagalpur')),
                 a.previous_iti_trade = COALESCE(a.previous_iti_trade, ELT(1 + (a.id % 3), 'Electrician', 'Fitter', 'Mechanic Diesel')),
                 a.previous_iti_session = COALESCE(a.previous_iti_session, CONCAT(YEAR(a.admitted_on) - 3, '-', RIGHT(YEAR(a.admitted_on) - 2, 2))),
                 a.previous_iti_enrolment_number = COALESCE(a.previous_iti_enrolment_number, CONCAT('OLD/', a.id))
               WHERE {$seeded} AND a.previous_iti_training = 1");
    echo "Document details and previous ITI training samples filled.\n";
    // Result samples among the 10th records: of every ten, one CBSE CGPA and one with a certificate number only.
    // The rest keep their marks and roll number.
    $db->exec("UPDATE student_qualifications q JOIN students s ON s.id = q.student_id AND s.institute_id = q.institute_id SET
                 q.board_university = 'CBSE', q.total_marks = NULL, q.obtained_marks = NULL, q.result_type = 'CGPA', q.cgpa = 5 + (q.student_id % 50) / 10
               WHERE {$seeded} AND q.qualification_level = '10TH' AND q.student_id % 10 = 3 AND q.cgpa IS NULL");
    $db->exec("UPDATE student_qualifications q JOIN students s ON s.id = q.student_id AND s.institute_id = q.institute_id SET
                 q.certificate_number = CONCAT('CERT', q.id), q.roll_number = NULL
               WHERE {$seeded} AND q.qualification_level = '10TH' AND q.student_id % 10 = 7 AND q.certificate_number IS NULL");
    // One in ten has a grade; the others their marks, with the Science and Mathematics marks of the 10th. BSEB records have a roll code.
    $db->exec("UPDATE student_qualifications q JOIN students s ON s.id = q.student_id AND s.institute_id = q.institute_id SET
                 q.total_marks = NULL, q.obtained_marks = NULL, q.result_type = 'GRADE', q.grade = 'B+'
               WHERE {$seeded} AND q.qualification_level = '10TH' AND q.student_id % 10 = 5 AND q.grade IS NULL");
    $db->exec("UPDATE student_qualifications q JOIN students s ON s.id = q.student_id AND s.institute_id = q.institute_id SET
                 q.result_type = 'MARKS' WHERE {$seeded} AND q.result_type IS NULL AND q.total_marks IS NOT NULL");
    $db->exec("UPDATE student_qualifications q JOIN students s ON s.id = q.student_id AND s.institute_id = q.institute_id SET
                 q.subject_marks = CONCAT('[{\"subject\":\"Science\",\"max_marks\":\"100.00\",\"obtained_marks\":\"', 45 + q.student_id % 50,
                   '.00\"},{\"subject\":\"Mathematics\",\"max_marks\":\"100.00\",\"obtained_marks\":\"', 40 + q.student_id % 55, '.00\"}]')
               WHERE {$seeded} AND q.qualification_level = '10TH' AND q.subject_basis = 'SCIENCE_MATHEMATICS'
                 AND q.result_type = 'MARKS' AND q.subject_marks IS NULL");
    $db->exec("UPDATE student_qualifications q JOIN students s ON s.id = q.student_id AND s.institute_id = q.institute_id SET
                 q.board_university = 'BSEB', q.roll_code = 31000 + q.student_id % 900
               WHERE {$seeded} AND q.board_university IN ('BSEB', 'Bihar School Examination Board') AND q.roll_code IS NULL");
    $samples = $db->query("SELECT SUM(q.cgpa IS NOT NULL), SUM(q.roll_number IS NULL) FROM student_qualifications q
                             JOIN students s ON s.id = q.student_id AND s.institute_id = q.institute_id WHERE {$seeded}")->fetch(PDO::FETCH_NUM);
    echo "CGPA samples: {$samples[0]}\nCertificate-number-only samples: {$samples[1]}\n";

    $db->commit();
    echo "\n=== Seeding Complete ===\n";
    echo "Summary:\n";
    echo "  Academic Sessions: " . count($sessionIds) . "\n";
    echo "  Academic Intakes: " . count($intakeIds) . "\n";
    echo "  Trade Units: " . count($tradeUnitIds) . "\n";
    echo "  ITSU Registrations: " . count($itsuIds) . "\n";
    echo "  Batches: " . count($batchIds) . "\n";
    echo "  Students: " . count($studentIds) . "\n";
    echo "  Admissions: " . count($admissionIds) . "\n";
    echo "  Enrollments: " . count($enrollmentIds) . "\n";
    echo "  Fee Structures: " . count($feeStructureIds) . "\n";
    echo "  Fee Accounts: " . count($feeAccountIds) . "\n";
    echo "  Payments: {$paymentCount}\n";
    echo "  Receipts: {$receiptCount}\n";
    echo "  Exam Attempts: {$attemptCount}\n";
    echo "  Certificates Issued: {$certCount}\n";
    echo "  Waivers: {$waiverCount}\n";
    echo "  Refunds: {$refundCount}\n";
    echo "  Reversals: {$reversalCount}\n";
} catch (Exception $e) {
    $db->rollBack();
    echo "ERROR: " . $e->getMessage() . "\n";
    echo "Stack trace: " . $e->getTraceAsString() . "\n";
    exit(1);
}
