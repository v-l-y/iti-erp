<?php
/**
 * Seed 4-Year Dummy Test Data for ITI ERP
 * 
 * Creates comprehensive test data for academic sessions 2023, 2024, 2025, 2026
 * covering Electrician and Fitter trades with multiple batches, students,
 * admissions, enrollments, fees, exams, and certificates.
 * 
 * Run from backend directory: php tests/seed-4year-test-data.php
 */

require_once __DIR__ . '/../src/Core/bootstrap.php';

$db = Database::connection();
$db->beginTransaction();

try {
    $instituteId = 1; // Test ITI institute
    $principalUserId = 1; // principal_test user
    
    echo "=== Seeding 4-Year Test Data ===\n\n";
    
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
        $stmt = $db->prepare("INSERT IGNORE INTO academic_sessions (session_year, session_code) VALUES (?, ?)");
        $stmt->execute([$s['year'], $s['code']]);
        $stmt = $db->prepare("SELECT id FROM academic_sessions WHERE session_year = ?");
        $stmt->execute([$s['year']]);
        $sessionIds[$s['year']] = $stmt->fetchColumn();
        echo "  Session {$s['year']} ({$s['code']}) -> ID: {$sessionIds[$s['year']]}\n";
    }
    
    // ==========================================
    // 2. ACADEMIC INTAKES for each session
    // ==========================================
    echo "\n2. Creating Academic Intakes...\n";
    $intakeData = [
        // 2023 - REGULAR (2-year trades: Electrician, Fitter)
        [2023, 'REGULAR', '2023-08-01', '2023-10-15', '2023-08-17', '2025-05-29', 'June/July 2025', 'COMPLETED', 'DGT CTS Calendar 2023 Annexure-II'],
        [2023, 'BATCH_I', '2023-11-01', '2024-01-15', '2024-01-20', '2024-06-30', 'July 2024', 'COMPLETED', 'DGT CTS Calendar 2023 Batch I'],
        [2023, 'BATCH_II', '2024-07-01', '2024-09-30', '2024-10-01', '2025-03-31', 'April 2025', 'COMPLETED', 'DGT CTS Calendar 2023 Batch II'],
        
        // 2024 - REGULAR
        [2024, 'REGULAR', '2024-08-01', '2024-10-15', '2024-08-17', '2026-05-29', 'June/July 2026', 'COMPLETED', 'DGT CTS Calendar 2024 Annexure-II'],
        [2024, 'BATCH_I', '2024-11-01', '2025-01-15', '2025-01-20', '2025-06-30', 'July 2025', 'COMPLETED', 'DGT CTS Calendar 2024 Batch I'],
        [2024, 'BATCH_II', '2025-07-01', '2025-09-30', '2025-10-01', '2026-03-31', 'April 2026', 'COMPLETED', 'DGT CTS Calendar 2024 Batch II'],
        
        // 2025 - REGULAR (already exists but let's ensure)
        [2025, 'REGULAR', '2025-08-01', '2025-10-15', '2025-08-17', '2027-05-29', 'June/July 2027', 'COMPLETED', 'DGT CTS Calendar 2025 Annexure-II'],
        [2025, 'BATCH_I', '2025-11-01', '2026-01-15', '2026-01-20', '2026-06-30', 'July 2026', 'ACTIVE', 'DGT CTS Calendar 2025 Batch I'],
        [2025, 'BATCH_II', '2026-07-01', '2026-09-30', '2026-10-01', '2027-03-31', 'April 2027', 'PLANNED', 'DGT CTS Calendar 2025 Batch II'],
        
        // 2026 - REGULAR (already exists but let's ensure)
        [2026, 'REGULAR', '2026-08-01', '2026-10-15', '2026-08-17', '2028-05-29', 'June/July 2028', 'ACTIVE', 'DGT CTS Calendar 2026 Annexure-II'],
        [2026, 'BATCH_I', '2026-11-01', '2027-01-15', '2027-01-20', '2027-06-30', 'July 2027', 'ACTIVE', 'DGT CTS Calendar 2026 Batch I'],
        [2026, 'BATCH_II', '2027-07-01', '2027-09-30', '2027-10-01', '2028-03-31', 'April 2028', 'PLANNED', 'DGT CTS Calendar 2026 Batch II'],
    ];
    
    $intakeIds = [];
    foreach ($intakeData as $data) {
        [$year, $pattern, $admStart, $admEnd, $trainStart, $trainEnd, $aitt, $status, $ref] = $data;
        $stmt = $db->prepare("
            INSERT IGNORE INTO academic_intakes 
            (academic_session_id, training_pattern, admission_start_date, admission_end_date, 
             training_start_date, training_period_end_date, expected_aitt_period, status, source_order_reference)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$sessionIds[$year], $pattern, $admStart, $admEnd, $trainStart, $trainEnd, $aitt, $status, $ref]);
        
        $stmt = $db->prepare("SELECT id FROM academic_intakes WHERE academic_session_id = ? AND training_pattern = ?");
        $stmt->execute([$sessionIds[$year], $pattern]);
        $intakeIds["{$year}_{$pattern}"] = $stmt->fetchColumn();
        echo "  {$year} {$pattern} -> ID: {$intakeIds["{$year}_{$pattern}"]}\n";
    }
    
    // ==========================================
    // 3. TRADE UNITS for Electrician and Fitter
    // ==========================================
    echo "\n3. Creating Trade Units...\n";
    $tradeUnits = [
        ['trade_id' => 1, 'unit_number' => 1, 'aff_order' => 'AFF-ELEC-2023-001'], // Electrician Unit 1
        ['trade_id' => 1, 'unit_number' => 2, 'aff_order' => 'AFF-ELEC-2024-001'], // Electrician Unit 2
        ['trade_id' => 2, 'unit_number' => 1, 'aff_order' => 'AFF-FIT-2023-001'],  // Fitter Unit 1
        ['trade_id' => 2, 'unit_number' => 2, 'aff_order' => 'AFF-FIT-2024-001'],  // Fitter Unit 2
    ];
    
    $tradeUnitIds = [];
    foreach ($tradeUnits as $tu) {
        $stmt = $db->prepare("
            INSERT IGNORE INTO trade_units (institute_id, cts_trade_id, unit_number, affiliation_order_number, affiliation_status, status)
            VALUES (?, ?, ?, ?, 'AFFILIATED', 'ACTIVE')
        ");
        $stmt->execute([$instituteId, $tu['trade_id'], $tu['unit_number'], $tu['aff_order']]);
        
        $stmt = $db->prepare("SELECT id FROM trade_units WHERE institute_id = ? AND cts_trade_id = ? AND unit_number = ?");
        $stmt->execute([$instituteId, $tu['trade_id'], $tu['unit_number']]);
        $tradeUnitIds["{$tu['trade_id']}_{$tu['unit_number']}"] = $stmt->fetchColumn();
        
        // Add affiliation history
        $stmt = $db->prepare("
            INSERT IGNORE INTO trade_unit_affiliation_history 
            (institute_id, trade_unit_id, previous_status, new_status, previous_order_number, new_order_number, reason, changed_by)
            VALUES (?, ?, 'PENDING', 'AFFILIATED', NULL, ?, 'Initial affiliation', ?)
        ");
        $stmt->execute([$instituteId, $tradeUnitIds["{$tu['trade_id']}_{$tu['unit_number']}"], $tu['aff_order'], $principalUserId]);
        
        echo "  Trade {$tu['trade_id']} Unit {$tu['unit_number']} -> ID: {$tradeUnitIds["{$tu['trade_id']}_{$tu['unit_number']}"]}\n";
    }
    
    // ==========================================
    // 4. ITSU REGISTRATIONS (Trade Unit + Shift mappings)
    // ==========================================
    echo "\n4. Creating ITSU Registrations...\n";
    // Shifts: 1, 2, 3 for Regular; 6, 7, 8 for Batch II
    $itsuData = [
        // Electrician Unit 1 + Shifts 1, 2, 3
        ['trade_unit_key' => '1_1', 'shift_id' => 1, 'dst' => false],
        ['trade_unit_key' => '1_1', 'shift_id' => 2, 'dst' => false],
        ['trade_unit_key' => '1_1', 'shift_id' => 3, 'dst' => false],
        // Electrician Unit 2 + Shifts 1, 2, 3
        ['trade_unit_key' => '1_2', 'shift_id' => 1, 'dst' => false],
        ['trade_unit_key' => '1_2', 'shift_id' => 2, 'dst' => false],
        ['trade_unit_key' => '1_2', 'shift_id' => 3, 'dst' => false],
        // Fitter Unit 1 + Shifts 1, 2, 3
        ['trade_unit_key' => '2_1', 'shift_id' => 1, 'dst' => false],
        ['trade_unit_key' => '2_1', 'shift_id' => 2, 'dst' => false],
        ['trade_unit_key' => '2_1', 'shift_id' => 3, 'dst' => false],
        // Fitter Unit 2 + Shifts 1, 2, 3
        ['trade_unit_key' => '2_2', 'shift_id' => 1, 'dst' => false],
        ['trade_unit_key' => '2_2', 'shift_id' => 2, 'dst' => false],
        ['trade_unit_key' => '2_2', 'shift_id' => 3, 'dst' => false],
    ];
    
    $itsuIds = [];
    foreach ($itsuData as $idx => $itsu) {
        $stmt = $db->prepare("
            INSERT IGNORE INTO itsu_register (institute_id, trade_unit_id, shift_id, is_dst_affiliated, status)
            VALUES (?, ?, ?, ?, 'ACTIVE')
        ");
        $stmt->execute([$instituteId, $tradeUnitIds[$itsu['trade_unit_key']], $itsu['shift_id'], $itsu['dst'] ? 1 : 0]);
        
        $stmt = $db->prepare("SELECT id FROM itsu_register WHERE institute_id = ? AND trade_unit_id = ? AND shift_id = ?");
        $stmt->execute([$instituteId, $tradeUnitIds[$itsu['trade_unit_key']], $itsu['shift_id']]);
        $itsuIds["{$itsu['trade_unit_key']}_{$itsu['shift_id']}"] = $stmt->fetchColumn();
        echo "  ITSU TradeUnit {$itsu['trade_unit_key']} Shift {$itsu['shift_id']} -> ID: {$itsuIds["{$itsu['trade_unit_key']}_{$itsu['shift_id']}"]}\n";
    }
    
    // ==========================================
    // 5. BATCHES for each academic year and trade
    // ==========================================
    echo "\n5. Creating Batches...\n";
    $batchData = [];
    
    // For each year 2023-2026, create batches for Electrician and Fitter
    // Electrician and Fitter are 24-month (2-year) trades -> REGULAR pattern
    // Also create some 6-month trade batches (Data Entry Operator)
    
    $years = [2023, 2024, 2025, 2026];
    $tradeUnitKeys = ['1_1', '1_2', '2_1', '2_2']; // Electrician U1, U2, Fitter U1, U2
    $shiftIds = [1, 2, 3]; // Regular shifts
    
    $batchIds = [];
    $batchCourseYearIds = [];
    
    foreach ($years as $year) {
        $intakeId = $intakeIds["{$year}_REGULAR"];
        if (!$intakeId) continue;
        
        foreach ($tradeUnitKeys as $tuKey) {
            foreach ($shiftIds as $shiftId) {
                $itsuKey = "{$tuKey}_{$shiftId}";
                $itsuId = $itsuIds[$itsuKey];
                if (!$itsuId) continue;
                
                // Determine trade name for batch code
                $tradeNum = explode('_', $tuKey)[0];
                $tradeCode = $tradeNum == '1' ? '1001' : '1002'; // Electrician=1001, Fitter=1002
                $unitNum = explode('_', $tuKey)[1];
                
                $batchCode = "{$tradeCode}-U{$unitNum}-S{$shiftId}-{$year}-R";
                
                $stmt = $db->prepare("
                    INSERT IGNORE INTO batches (institute_id, itsu_register_id, academic_intake_id, batch_code, status)
                    VALUES (?, ?, ?, ?, 'ACTIVE')
                ");
                $stmt->execute([$instituteId, $itsuId, $intakeId, $batchCode]);
                
                $stmt = $db->prepare("SELECT id FROM batches WHERE institute_id = ? AND batch_code = ?");
                $stmt->execute([$instituteId, $batchCode]);
                $batchId = $stmt->fetchColumn();
                $batchIds["{$year}_{$tuKey}_{$shiftId}"] = $batchId;
                
                // Create Course Year 1 (linked to this intake)
                $stmt = $db->prepare("
                    INSERT IGNORE INTO batch_course_years (institute_id, batch_id, course_year, academic_intake_id, planning_status, training_start_date, expected_end_date)
                    VALUES (?, ?, 1, ?, 'CONFIRMED', ?, ?)
                ");
                // Get training dates from intake
                $stmt2 = $db->prepare("SELECT training_start_date, training_period_end_date FROM academic_intakes WHERE id = ?");
                $stmt2->execute([$intakeId]);
                $intakeDates = $stmt2->fetch(PDO::FETCH_ASSOC);
                
                $stmt->execute([$instituteId, $batchId, $intakeId, $intakeDates['training_start_date'], $intakeDates['training_period_end_date']]);
                
                $stmt = $db->prepare("SELECT id FROM batch_course_years WHERE institute_id = ? AND batch_id = ? AND course_year = 1");
                $stmt->execute([$instituteId, $batchId]);
                $cy1Id = $stmt->fetchColumn();
                $batchCourseYearIds["{$year}_{$tuKey}_{$shiftId}_1"] = $cy1Id;
                
                // Create Course Year 2 (linked to next year's REGULAR intake)
                $nextYear = $year + 1;
                $nextIntakeId = $intakeIds["{$nextYear}_REGULAR"];
                $cy2Status = $nextIntakeId ? 'PLANNED' : 'PLANNED';
                $cy2IntakeId = $nextIntakeId;
                $cy2Start = null;
                $cy2End = null;
                
                if ($nextIntakeId) {
                    $stmt2 = $db->prepare("SELECT training_start_date, training_period_end_date FROM academic_intakes WHERE id = ?");
                    $stmt2->execute([$nextIntakeId]);
                    $nextIntakeDates = $stmt2->fetch(PDO::FETCH_ASSOC);
                    $cy2Start = $nextIntakeDates['training_start_date'];
                    $cy2End = $nextIntakeDates['training_period_end_date'];
                    $cy2Status = 'CONFIRMED';
                }
                
                $stmt = $db->prepare("
                    INSERT IGNORE INTO batch_course_years (institute_id, batch_id, course_year, academic_intake_id, planning_status, training_start_date, expected_end_date)
                    VALUES (?, ?, 2, ?, ?, ?, ?)
                ");
                $stmt->execute([$instituteId, $batchId, $cy2IntakeId, $cy2Status, $cy2Start, $cy2End]);
                
                $stmt = $db->prepare("SELECT id FROM batch_course_years WHERE institute_id = ? AND batch_id = ? AND course_year = 2");
                $stmt->execute([$instituteId, $batchId]);
                $cy2Id = $stmt->fetchColumn();
                $batchCourseYearIds["{$year}_{$tuKey}_{$shiftId}_2"] = $cy2Id;
                
                echo "  Batch {$batchCode} (Year {$year}) -> ID: {$batchId}, CY1: {$cy1Id}, CY2: {$cy2Id}\n";
            }
        }
    }
    
    // Also create some 6-month trade batches (Data Entry Operator - trade_id 3)
    // Trade 3 is Data Entry Operator, 6 months, unit_strength 24
    // Need to create trade unit for it first
    $stmt = $db->prepare("
        INSERT IGNORE INTO trade_units (institute_id, cts_trade_id, unit_number, affiliation_order_number, affiliation_status, status)
        VALUES (?, 3, 1, 'AFF-DEO-2023-001', 'AFFILIATED', 'ACTIVE')
    ");
    $stmt->execute([$instituteId]);
    $stmt = $db->prepare("SELECT id FROM trade_units WHERE institute_id = ? AND cts_trade_id = 3 AND unit_number = 1");
    $stmt->execute([$instituteId]);
    $deoUnitId = $stmt->fetchColumn();
    $tradeUnitIds['3_1'] = $deoUnitId;
    
    // Add ITSU for DEO
    foreach ([1, 2, 3] as $shiftId) {
        $stmt = $db->prepare("
            INSERT IGNORE INTO itsu_register (institute_id, trade_unit_id, shift_id, is_dst_affiliated, status)
            VALUES (?, ?, ?, 0, 'ACTIVE')
        ");
        $stmt->execute([$instituteId, $deoUnitId, $shiftId]);
        $stmt = $db->prepare("SELECT id FROM itsu_register WHERE institute_id = ? AND trade_unit_id = ? AND shift_id = ?");
        $stmt->execute([$instituteId, $deoUnitId, $shiftId]);
        $itsuIds["3_1_{$shiftId}"] = $stmt->fetchColumn();
    }
    
    // DEO batches for each year (BATCH_I and BATCH_II patterns)
    foreach ($years as $year) {
        foreach (['BATCH_I', 'BATCH_II'] as $pattern) {
            $intakeId = $intakeIds["{$year}_{$pattern}"];
            if (!$intakeId) continue;
            
            foreach ([1, 2, 3] as $shiftId) {
                $itsuId = $itsuIds["3_1_{$shiftId}"];
                if (!$itsuId) continue;
                
                $batchCode = "2001-U1-S{$shiftId}-{$year}-" . ($pattern == 'BATCH_I' ? 'I' : 'II');
                
                $stmt = $db->prepare("
                    INSERT IGNORE INTO batches (institute_id, itsu_register_id, academic_intake_id, batch_code, status)
                    VALUES (?, ?, ?, ?, 'ACTIVE')
                ");
                $stmt->execute([$instituteId, $itsuId, $intakeId, $batchCode]);
                
                $stmt = $db->prepare("SELECT id FROM batches WHERE institute_id = ? AND batch_code = ?");
                $stmt->execute([$instituteId, $batchCode]);
                $batchId = $stmt->fetchColumn();
                $batchIds["{$year}_3_1_{$shiftId}_{$pattern}"] = $batchId;
                
                // Only Course Year 1 for 6-month trades
                $stmt2 = $db->prepare("SELECT training_start_date, training_period_end_date FROM academic_intakes WHERE id = ?");
                $stmt2->execute([$intakeId]);
                $intakeDates = $stmt2->fetch(PDO::FETCH_ASSOC);
                
                $stmt = $db->prepare("
                    INSERT IGNORE INTO batch_course_years (institute_id, batch_id, course_year, academic_intake_id, planning_status, training_start_date, expected_end_date)
                    VALUES (?, ?, 1, ?, 'CONFIRMED', ?, ?)
                ");
                $stmt->execute([$instituteId, $batchId, $intakeId, $intakeDates['training_start_date'], $intakeDates['training_period_end_date']]);
                
                $stmt = $db->prepare("SELECT id FROM batch_course_years WHERE institute_id = ? AND batch_id = ? AND course_year = 1");
                $stmt->execute([$instituteId, $batchId]);
                $cy1Id = $stmt->fetchColumn();
                $batchCourseYearIds["{$year}_3_1_{$shiftId}_{$pattern}_1"] = $cy1Id;
                
                echo "  DEO Batch {$batchCode} (Year {$year}) -> ID: {$batchId}, CY1: {$cy1Id}\n";
            }
        }
    }
    
    // ==========================================
    // 6. STUDENTS - Create diverse student profiles
    // ==========================================
    echo "\n6. Creating Students...\n";
    
    $firstNames = ['Rajesh', 'Amit', 'Suresh', 'Ravi', 'Vikash', 'Deepak', 'Manoj', 'Sanjay', 'Arun', 'Kiran',
                   'Priya', 'Sunita', 'Anita', 'Kavita', 'Rekha', 'Pooja', 'Neha', 'Shweta', 'Meena', 'Geeta',
                   'Rahul', 'Rohit', 'Amitabh', 'Sanjay', 'Vivek', 'Ajay', 'Vijay', 'Prakash', 'Mahesh', 'Dinesh',
                   'Sita', 'Gita', 'Radha', 'Meera', 'Lakshmi', 'Durga', 'Saraswati', 'Parvati', 'Anjali', 'Divya'];
    
    $lastNames = ['Kumar', 'Singh', 'Sharma', 'Gupta', 'Verma', 'Yadav', 'Mishra', 'Tiwari', 'Pandey', 'Jha',
                  'Sinha', 'Choudhary', 'Raj', 'Pradhan', 'Mandal', 'Das', 'Roy', 'Bose', 'Ghosh', 'Chatterjee',
                  'Patel', 'Shah', 'Desai', 'Mehta', 'Joshi', 'Trivedi', 'Dave', 'Vyas', 'Thakur', 'Rana'];
    
    $villages = ['Patna', 'Gaya', 'Bhagalpur', 'Muzaffarpur', 'Purnia', 'Darbhanga', 'Bihar Sharif', 'Arrah', 'Begusarai', 'Katihar'];
    $districts = ['Patna', 'Gaya', 'Bhagalpur', 'Muzaffarpur', 'Purnia', 'Darbhanga', 'Nalanda', 'Bhojpur', 'Begusarai', 'Katihar'];
    
    $categories = ['GENERAL', 'OBC', 'SC', 'ST'];
    $biharCategories = ['UR', 'EWS', 'BC', 'EBC', 'RCG', 'SC', 'ST'];
    $genders = ['MALE', 'FEMALE'];
    $qualLevels = ['8TH', '10TH', '12TH', 'DIPLOMA', 'GRADUATE_AND_ABOVE'];
    $subjectBases = ['SCIENCE_MATHEMATICS', 'VOCATIONAL_SAME_SECTOR', 'EQUIVALENT', 'OTHER'];
    
    $studentIds = [];
    $mobileBase = 9000000000;
    
    // Create students for each batch (roughly 10-15 per batch for 2-year trades, 20-24 for 6-month)
    $studentCount = 0;
    $targetStudentsPerBatch = [
        '2year' => 12,  // Electrician/Fitter unit strength 20, admit ~12
        '6month' => 20, // DEO unit strength 24, admit ~20
    ];
    
    foreach ($batchIds as $batchKey => $batchId) {
        // Determine trade type from batch key
        $is2Year = strpos($batchKey, '_REGULAR') !== false || (preg_match('/_\d+_\d+_\d+$/', $batchKey) && !preg_match('/_(BATCH_I|BATCH_II)$/', $batchKey));
        $maxStudents = $is2Year ? $targetStudentsPerBatch['2year'] : $targetStudentsPerBatch['6month'];
        
        // Get batch details
        $stmt = $db->prepare("SELECT itsu_register_id, academic_intake_id FROM batches WHERE id = ?");
        $stmt->execute([$batchId]);
        $batchInfo = $stmt->fetch(PDO::FETCH_ASSOC);
        
        $itsuId = $batchInfo['itsu_register_id'];
        $intakeId = $batchInfo['academic_intake_id'];
        
        // Get intake year for admission date
        $stmt = $db->prepare("SELECT ai.*, asess.session_year FROM academic_intakes ai JOIN academic_sessions asess ON ai.academic_session_id = asess.id WHERE ai.id = ?");
        $stmt->execute([$intakeId]);
        $intakeInfo = $stmt->fetch(PDO::FETCH_ASSOC);
        $sessionYear = $intakeInfo['session_year'];
        $admissionEndDate = $intakeInfo['admission_end_date'];
        
        // Get trade info from ITSU
        $stmt = $db->prepare("
            SELECT tu.cts_trade_id, ct.duration_months, ct.unit_strength 
            FROM itsu_register ir 
            JOIN trade_units tu ON ir.trade_unit_id = tu.id 
            JOIN cts_trades ct ON tu.cts_trade_id = ct.id 
            WHERE ir.id = ?
        ");
        $stmt->execute([$itsuId]);
        $tradeInfo = $stmt->fetch(PDO::FETCH_ASSOC);
        $tradeId = $tradeInfo['cts_trade_id'];
        $duration = $tradeInfo['duration_months'];
        $unitStrength = $tradeInfo['unit_strength'];
        
        // Create students for this batch
        for ($i = 1; $i <= $maxStudents; $i++) {
            $studentCount++;
            $fn = $firstNames[array_rand($firstNames)];
            $ln = $lastNames[array_rand($lastNames)];
            $fullName = "$fn $ln";
            $gender = $genders[array_rand($genders)];
            $mobile = (string)($mobileBase + $studentCount);
            $email = strtolower($fn . $ln . $studentCount) . '@test.local';
            $dobYear = $sessionYear - 18 - rand(0, 4); // Age 18-22 at admission
            $dob = "$dobYear-" . sprintf('%02d', rand(1, 12)) . '-' . sprintf('%02d', rand(1, 28));
            $fatherName = $firstNames[array_rand($firstNames)] . ' ' . $lastNames[array_rand($lastNames)];
            $motherName = $firstNames[array_rand($firstNames)] . ' ' . $lastNames[array_rand($lastNames)];
            $category = $categories[array_rand($categories)];
            $ews = ($category === 'GENERAL') ? (rand(0, 4) === 0 ? 1 : 0) : 0;
            
            // Bihar category logic - must be consistent with SIDH category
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
            // RCG only for female, and only for UR/EWS/BC/EBC (not SC/ST)
            if ($gender === 'FEMALE' && rand(0, 9) === 0 && in_array($biharCat, ['UR', 'EWS', 'BC', 'EBC'])) {
                $biharCat = 'RCG';
            }
            
            $highestQual = '10TH'; // Electrician/Fitter need 10th
            $hasDisability = 0;
            $pwdCategory = null;
            
            // Admission date within intake window
            $admStart = $intakeInfo['admission_start_date'] ?? date('Y-m-d', strtotime("-60 days", strtotime($admissionEndDate)));
            $admDate = date('Y-m-d', strtotime($admStart) + rand(0, max(0, strtotime($admissionEndDate) - strtotime($admStart))));
            
            // Determine trainee type
            $traineeType = rand(0, 3) === 0 ? 'PRIVATE' : 'TRAINEE';
            
            // Insert student
            $stmt = $db->prepare("
                INSERT IGNORE INTO students 
                (institute_id, full_name, mobile_number, gender, date_of_birth, father_guardian_name, mother_name, email,
                 perm_address_line, perm_village_city, perm_district, perm_state, perm_pin_code,
                 corr_same_as_permanent, category, highest_qualification, has_disability, economically_weaker_section,
                 state_reservation_category, bihar_domicile, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Bihar', ?, 1, ?, ?, ?, ?, ?, ?, NOW(), NOW())
            ");
            $pinCode = '8000' . sprintf('%02d', rand(1, 99));
            $stmt->execute([
                $instituteId, $fullName, $mobile, $gender, $dob, $fatherName, $motherName, $email,
                'House No. ' . rand(1, 999), $villages[array_rand($villages)], $districts[array_rand($districts)], $pinCode,
                $category, $highestQual, $hasDisability, $ews, $biharCat, $biharDomicile
            ]);
            
            $stmt = $db->prepare("SELECT id FROM students WHERE institute_id = ? AND mobile_number = ?");
            $stmt->execute([$instituteId, $mobile]);
            $studentId = $stmt->fetchColumn();
            
            if ($studentId) {
                $studentIds[$studentId] = [
                    'batch_id' => $batchId,
                    'intake_id' => $intakeId,
                    'admission_date' => $admDate,
                    'trainee_type' => $traineeType,
                    'trade_id' => $tradeId,
                    'duration' => $duration,
                ];
                
                // Add qualification record (10th with Science/Math for Electrician/Fitter)
                $subjBasis = ($tradeId <= 2) ? 'SCIENCE_MATHEMATICS' : 'OTHER';
                $mathPassed = ($subjBasis === 'SCIENCE_MATHEMATICS') ? 1 : null;
                $sciPassed = ($subjBasis === 'SCIENCE_MATHEMATICS') ? 1 : null;
                $board = 'Bihar School Examination Board';
                $instName = 'Government High School, ' . $villages[array_rand($villages)];
                $rollNo = 'R' . sprintf('%06d', rand(100000, 999999));
                $passYear = $sessionYear - 2;
                $totalMarks = 500;
                $obtMarks = rand(250, 450);
                $percentage = round(($obtMarks / $totalMarks) * 100, 2);
                
                $stmt = $db->prepare("
                    INSERT IGNORE INTO student_qualifications 
                    (institute_id, student_id, qualification_level, subject_basis, vocational_subject, vocational_sector, 
                     equivalence_basis, board_university, institution_name, roll_number, roll_number_absent_reason,
                     passing_year, total_marks, obtained_marks, mathematics_passed, science_passed, created_at)
                    VALUES (?, ?, '10TH', ?, NULL, NULL, NULL, ?, ?, ?, NULL, ?, ?, ?, ?, ?, NOW())
                ");
                $stmt->execute([
                    $instituteId, $studentId, $subjBasis, $board, $instName, $rollNo, $passYear,
                    $totalMarks, $obtMarks, $mathPassed, $sciPassed
                ]);
                
                // Add 12th qualification for some students
                if (rand(0, 2) === 0) {
                    $stmt = $db->prepare("
                        INSERT IGNORE INTO student_qualifications 
                        (institute_id, student_id, qualification_level, subject_basis, board_university, institution_name, roll_number, roll_number_absent_reason, passing_year, total_marks, obtained_marks, created_at)
                        VALUES (?, ?, '12TH', 'OTHER', ?, ?, ?, NULL, ?, ?, ?, NOW())
                    ");
                    $stmt->execute([
                        $instituteId, $studentId, 
                        'Bihar School Examination Board',
                        'Government Inter College, ' . $villages[array_rand($villages)],
                        'R' . sprintf('%06d', rand(100000, 999999)),
                        $sessionYear - 1, 500, rand(250, 450)
                    ]);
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
        
        // Get student details
        $stmt = $db->prepare("SELECT * FROM students WHERE id = ?");
        $stmt->execute([$studentId]);
        $student = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // Get eligibility qualification (10th record)
        $stmt = $db->prepare("SELECT id FROM student_qualifications WHERE institute_id = ? AND student_id = ? AND qualification_level = '10TH'");
        $stmt->execute([$instituteId, $studentId]);
        $eligQualId = $stmt->fetchColumn();
        
        // Application number
        $sessionYear = 2026; // We'll derive from intake
        $stmt = $db->prepare("SELECT asess.session_year FROM academic_intakes ai JOIN academic_sessions asess ON ai.academic_session_id = asess.id WHERE ai.id = ?");
        $stmt->execute([$intakeId]);
        $sessionYear = $stmt->fetchColumn();
        $appNumber = "APP/{$sessionYear}/" . sprintf('%05d', $appCounter++);
        
        // Determine dual mode from ITSU
        $stmt = $db->prepare("SELECT is_dst_affiliated FROM itsu_register ir JOIN batches b ON ir.id = b.itsu_register_id WHERE b.id = ?");
        $stmt->execute([$batchId]);
        $isDst = $stmt->fetchColumn() ? 1 : 0;
        
        // Determine admission status - some approved, some pending, some rejected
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
        
        // decision_on is required for all non-PENDING statuses
        $decisionOn = ($admStatus === 'PENDING') ? null : $admDate;
        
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
                $portalStatus = 'MIGRATED';
                $srn = 'SRN' . sprintf('%08d', rand(10000000, 99999999));
                $portalRef = 'DET-REF-' . sprintf('%04d', rand(1000, 9999));
            } elseif ($portalRoll <= 90) {
                $portalStatus = 'SENT_BACK';
                $portalRef = 'OBS-' . sprintf('%04d', rand(1000, 9999));
            }
        }
        
        $stmt = $db->prepare("
            INSERT IGNORE INTO admissions 
            (institute_id, student_id, batch_id, application_number, state_registration_number, admitted_on,
             trainee_type, is_dual_mode, admission_status, verification_status, portal_status, portal_reference,
             portal_updated_at, portal_updated_by, prn, eligibility_qualification_id,
             eligibility_verified_by, eligibility_verified_on, admission_undertaking, declaration_accepted,
             declared_by, declared_by_name, declared_on, decision_on, decision_note,
             bc_ebc_certificate_authority_id, bc_ebc_certificate_number, bc_ebc_certificate_issue_date,
             quota_type_applied, non_domicile_quota_flag, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 1, 'APPLICANT', ?, ?, ?, ?, NULL, NULL, NULL, ?, ?, 1)
        ");
        $stmt->execute([
            $instituteId, $studentId, $batchId, $appNumber, $srn, $admDate,
            $traineeType, $isDst, $admStatus, $verificationStatus, $portalStatus, $portalRef,
            $portalRef ? date('Y-m-d H:i:s') : null,
            $portalRef ? $principalUserId : null,
            $prn, $eligQualId,
            $eligVerifiedBy, $eligVerifiedOn,
            $student['full_name'], $admDate, $decisionOn, 'Test admission decision',
            $student['state_reservation_category'] ?? 'UR', 0
        ]);
        
        $stmt = $db->prepare("SELECT id FROM admissions WHERE institute_id = ? AND application_number = ?");
        $stmt->execute([$instituteId, $appNumber]);
        $admissionId = $stmt->fetchColumn();
        
        if ($admissionId) {
            $admissionIds[$admissionId] = [
                'student_id' => $studentId,
                'batch_id' => $batchId,
                'status' => $admStatus,
                'portal_status' => $portalStatus,
                'prn' => $prn,
                'admission_date' => $admDate,
                'trade_id' => $sinfo['trade_id'],
                'duration' => $sinfo['duration'],
                'admission_id' => $admissionId,
            ];
            
            // Add review history
            $stmt = $db->prepare("
                INSERT INTO admission_review_history (admission_id, from_status, to_status, decision_note, actor_user_id)
                VALUES (?, 'PENDING', ?, ?, ?)
            ");
            $stmt->execute([$admissionId, $admStatus, 'Test admission review', $principalUserId]);
            
            if ($portalStatus !== 'NOT_TRACKED') {
                $stmt = $db->prepare("
                    INSERT INTO admission_portal_history (institute_id, admission_id, event_type, portal_status, portal_reference, prn, recorded_by)
                    VALUES (?, ?, 'OBSERVED', ?, ?, ?, ?)
                ");
                $stmt->execute([$instituteId, $admissionId, $portalStatus, $portalRef, $prn, $principalUserId]);
            }
        }
    }
    
    echo "Total admissions created: " . count($admissionIds) . "\n";
    
    // ==========================================
    // 8. ENROLLMENTS (for approved admissions)
    // ==========================================
    echo "\n8. Creating Enrollments...\n";
    
    $enrollmentIds = [];
    foreach ($admissionIds as $admId => $ainfo) {
        if ($ainfo['status'] !== 'APPROVED') continue;
        
        $stmt = $db->prepare("
            INSERT IGNORE INTO enrollments (institute_id, admission_id, student_id, status, enrolled_at, created_by)
            VALUES (?, ?, ?, 'ACTIVE', NOW(), 1)
        ");
        $stmt->execute([$instituteId, $admId, $ainfo['student_id']]);
        
        $stmt = $db->prepare("SELECT id FROM enrollments WHERE institute_id = ? AND admission_id = ?");
        $stmt->execute([$instituteId, $admId]);
        $enrollmentId = $stmt->fetchColumn();
        
        if ($enrollmentId) {
            $enrollmentIds[$enrollmentId] = $ainfo;
        }
    }
    
    echo "Total enrollments created: " . count($enrollmentIds) . "\n";
    
    // ==========================================
    // 9. FEE STRUCTURES AND FEE ACCOUNTS
    // ==========================================
    echo "\n9. Creating Fee Structures and Accounts...\n";
    
    // Create fee heads
    $feeHeads = [
        ['code' => 'TUITION', 'name' => 'Tuition Fee', 'desc' => 'Annual tuition fee'],
        ['code' => 'DEV', 'name' => 'Development Fee', 'desc' => 'Institute development fee'],
        ['code' => 'LAB', 'name' => 'Laboratory Fee', 'desc' => 'Lab and practical fee'],
        ['code' => 'LIB', 'name' => 'Library Fee', 'desc' => 'Library and reading room fee'],
        ['code' => 'EXAM', 'name' => 'Examination Fee', 'desc' => 'Internal examination fee'],
        ['code' => 'CAUTION', 'name' => 'Caution Money', 'desc' => 'Refundable caution deposit'],
        ['code' => 'UNIFORM', 'name' => 'Uniform Fee', 'desc' => 'Uniform and kit fee'],
        ['code' => 'INSURANCE', 'name' => 'Student Insurance', 'desc' => 'Group insurance premium'],
    ];
    
    $feeHeadIds = [];
    foreach ($feeHeads as $fh) {
        $stmt = $db->prepare("
            INSERT IGNORE INTO fee_heads (institute_id, head_code, head_name, description, status)
            VALUES (?, ?, ?, ?, 'ACTIVE')
        ");
        $stmt->execute([$instituteId, $fh['code'], $fh['name'], $fh['desc']]);
        $stmt = $db->prepare("SELECT id FROM fee_heads WHERE institute_id = ? AND head_code = ?");
        $stmt->execute([$instituteId, $fh['code']]);
        $feeHeadIds[$fh['code']] = $stmt->fetchColumn();
    }
    
    // Create fee structures for each trade (Electrician, Fitter, DEO)
    // Version 1 for each trade, effective from 2023-01-01
    $feeStructures = [
        ['trade_id' => 1, 'name' => 'Electrician Fee Structure 2023-24', 'version' => 1, 'eff_from' => '2023-01-01', 'items' => [
            'TUITION' => 12000, 'DEV' => 3000, 'LAB' => 5000, 'LIB' => 1000, 'EXAM' => 1500, 'CAUTION' => 2000, 'UNIFORM' => 2500, 'INSURANCE' => 500
        ]],
        ['trade_id' => 1, 'name' => 'Electrician Fee Structure 2025-26', 'version' => 2, 'eff_from' => '2025-01-01', 'items' => [
            'TUITION' => 14000, 'DEV' => 3500, 'LAB' => 6000, 'LIB' => 1200, 'EXAM' => 1800, 'CAUTION' => 2000, 'UNIFORM' => 3000, 'INSURANCE' => 600
        ]],
        ['trade_id' => 2, 'name' => 'Fitter Fee Structure 2023-24', 'version' => 1, 'eff_from' => '2023-01-01', 'items' => [
            'TUITION' => 12000, 'DEV' => 3000, 'LAB' => 5000, 'LIB' => 1000, 'EXAM' => 1500, 'CAUTION' => 2000, 'UNIFORM' => 2500, 'INSURANCE' => 500
        ]],
        ['trade_id' => 2, 'name' => 'Fitter Fee Structure 2025-26', 'version' => 2, 'eff_from' => '2025-01-01', 'items' => [
            'TUITION' => 14000, 'DEV' => 3500, 'LAB' => 6000, 'LIB' => 1200, 'EXAM' => 1800, 'CAUTION' => 2000, 'UNIFORM' => 3000, 'INSURANCE' => 600
        ]],
        ['trade_id' => 3, 'name' => 'DEO Fee Structure 2023-24', 'version' => 1, 'eff_from' => '2023-01-01', 'items' => [
            'TUITION' => 8000, 'DEV' => 2000, 'LAB' => 3000, 'LIB' => 500, 'EXAM' => 1000, 'CAUTION' => 1500, 'UNIFORM' => 1500, 'INSURANCE' => 300
        ]],
        ['trade_id' => 3, 'name' => 'DEO Fee Structure 2025-26', 'version' => 2, 'eff_from' => '2025-01-01', 'items' => [
            'TUITION' => 9500, 'DEV' => 2500, 'LAB' => 3500, 'LIB' => 600, 'EXAM' => 1200, 'CAUTION' => 1500, 'UNIFORM' => 1800, 'INSURANCE' => 400
        ]],
    ];
    
    $feeStructureIds = [];
    foreach ($feeStructures as $fsData) {
        $structCode = ($fsData['trade_id'] == 1 ? 'ELEC' : ($fsData['trade_id'] == 2 ? 'FIT' : 'DEO')) . '-' . $fsData['version'];
        // Only one ACTIVE fee structure per trade; make v1 INACTIVE, v2 ACTIVE
        $status = ($fsData['version'] == 2) ? 'ACTIVE' : 'INACTIVE';
        $activatedBy = ($fsData['version'] == 2) ? 1 : null;
        $activatedAt = ($fsData['version'] == 2) ? 'NOW()' : null;
        
        $stmt = $db->prepare("
            INSERT IGNORE INTO fee_structures (institute_id, cts_trade_id, structure_code, structure_name, version_no, effective_from, status, created_by, activated_by, activated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?)
        ");
        $stmt->execute([$instituteId, $fsData['trade_id'], $structCode, $fsData['name'], $fsData['version'], $fsData['eff_from'], $status, $activatedBy, $activatedAt]);
        
        $stmt = $db->prepare("SELECT id FROM fee_structures WHERE institute_id = ? AND cts_trade_id = ? AND version_no = ?");
        $stmt->execute([$instituteId, $fsData['trade_id'], $fsData['version']]);
        $fsId = $stmt->fetchColumn();
        $feeStructureIds["{$fsData['trade_id']}_{$fsData['version']}"] = $fsId;
        
        // Add fee structure items
        if ($fsId) {
            foreach ($fsData['items'] as $headCode => $amount) {
                $headId = $feeHeadIds[$headCode];
                if (!$headId) continue;
                $stmt = $db->prepare("
                    INSERT IGNORE INTO fee_structure_items (institute_id, fee_structure_id, fee_head_id, amount)
                    VALUES (?, ?, ?, ?)
                ");
                $stmt->execute([$instituteId, $fsId, $headId, $amount]);
            }
        }
        echo "  Fee Structure {$structCode} for Trade {$fsData['trade_id']} -> ID: {$fsId}\n";
    }
    
    // Create fee accounts for each enrollment
    $feeAccountIds = [];
    foreach ($enrollmentIds as $enrollId => $einfo) {
        $studentId = $einfo['student_id'];
        $tradeId = $einfo['trade_id'];
        $admDate = $einfo['admission_date'];
        
        // Determine applicable fee structure version based on admission date
        $admYear = (int)date('Y', strtotime($admDate));
        $fsVersion = ($admYear >= 2025) ? 2 : 1;
        $fsKey = "{$tradeId}_{$fsVersion}";
        $fsId = $feeStructureIds[$fsKey];
        
        if (!$fsId) continue;
        
        $stmt = $db->prepare("
            INSERT IGNORE INTO student_fee_accounts (institute_id, enrollment_id, fee_structure_id, account_status, next_due_date)
            VALUES (?, ?, ?, 'OPEN', ?)
        ");
        // First due date 30 days after admission
        $dueDate = date('Y-m-d', strtotime('+30 days', strtotime($admDate)));
        $stmt->execute([$instituteId, $enrollId, $fsId, $dueDate]);
        
        $stmt = $db->prepare("SELECT id FROM student_fee_accounts WHERE institute_id = ? AND enrollment_id = ?");
        $stmt->execute([$instituteId, $enrollId]);
        $faId = $stmt->fetchColumn();
        
        if ($faId) {
            $feeAccountIds[$faId] = ['enrollment_id' => $enrollId, 'student_id' => $studentId, 'fs_id' => $fsId];
            
            // Create fee charges from structure items
            $stmt = $db->prepare("SELECT fee_head_id, amount FROM fee_structure_items WHERE institute_id = ? AND fee_structure_id = ?");
            $stmt->execute([$instituteId, $fsId]);
            $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            foreach ($items as $item) {
                $stmt = $db->prepare("
                    INSERT IGNORE INTO student_fee_charges (institute_id, student_fee_account_id, fee_head_id, source_structure_item_id, fee_structure_id, description, amount, charged_at, created_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), 1)
                ");
                // Find source_structure_item_id
                $stmt2 = $db->prepare("SELECT id FROM fee_structure_items WHERE institute_id = ? AND fee_structure_id = ? AND fee_head_id = ?");
                $stmt2->execute([$instituteId, $fsId, $item['fee_head_id']]);
                $sourceItemId = $stmt2->fetchColumn();
                
                $headName = '';
                foreach ($feeHeads as $fh) if ($feeHeadIds[$fh['code']] == $item['fee_head_id']) $headName = $fh['name'];
                
                $stmt->execute([$instituteId, $faId, $item['fee_head_id'], $sourceItemId, $fsId, $headName, $item['amount']]);
                
                // Add ledger entry for charge
                $stmt = $db->prepare("
                    INSERT IGNORE INTO student_fee_ledger_entries (institute_id, student_fee_account_id, entry_type, source_type, source_id, debit_amount, credit_amount, posted_at, posted_by)
                    VALUES (?, ?, 'CHARGE', 'CHARGE', ?, ?, 0, NOW(), 1)
                ");
                $stmt->execute([$instituteId, $faId, $sourceItemId, $item['amount']]);
            }
            
            // Update account next_due_date if needed
            $stmt = $db->prepare("UPDATE student_fee_accounts SET next_due_date = ? WHERE id = ?");
            $stmt->execute([$dueDate, $faId]);
        }
    }
    
    echo "Total fee accounts created: " . count($feeAccountIds) . "\n";
    
    // ==========================================
    // 10. PAYMENTS - Various payment scenarios
    // ==========================================
    echo "\n10. Creating Payments...\n";
    
    $paymentCount = 0;
    $receiptCount = 0;
    
    foreach ($feeAccountIds as $faId => $faInfo) {
        // Get total charges for this account
        $stmt = $db->prepare("SELECT SUM(amount) as total FROM student_fee_charges WHERE institute_id = ? AND student_fee_account_id = ?");
        $stmt->execute([$instituteId, $faId]);
        $totalCharges = $stmt->fetchColumn() ?: 0;
        
        // Determine payment scenario
        $scenario = rand(1, 100);
        if ($scenario <= 40) {
            // Full payment
            $numPayments = 1;
            $paymentAmounts = [$totalCharges];
        } elseif ($scenario <= 70) {
            // Two partial payments
            $numPayments = 2;
            $firstPay = round($totalCharges * (0.4 + rand(0, 30) / 100), 2);
            $paymentAmounts = [$firstPay, $totalCharges - $firstPay];
        } elseif ($scenario <= 85) {
            // Three partial payments
            $numPayments = 3;
            $firstPay = round($totalCharges * 0.3, 2);
            $secondPay = round($totalCharges * 0.3, 2);
            $paymentAmounts = [$firstPay, $secondPay, $totalCharges - $firstPay - $secondPay];
        } else {
            // Partial payment only (outstanding balance)
            $numPayments = 1;
            $paymentAmounts = [round($totalCharges * (0.3 + rand(0, 40) / 100), 2)];
        }
        
        $paidSoFar = 0;
        foreach ($paymentAmounts as $payIdx => $amount) {
            $paymentCount++;
            $paidSoFar += $amount;
            
            // Use unique payment number with timestamp to avoid conflicts across runs
            $paymentNumber = "PAY-" . sprintf('%06d', $paymentCount) . "-" . time() . "-" . rand(1000, 9999);
            $idempotencyKey = "idem-" . $paymentNumber;
            $paymentDate = date('Y-m-d H:i:s', strtotime($einfo['admission_date'] ?? '2023-01-01') + rand(0, 365*24*3600));
            $method = ['CASH', 'UPI', 'BANK_TRANSFER', 'CARD', 'CHEQUE'][rand(0, 4)];
            $refNo = $method === 'CASH' ? null : ($method === 'UPI' ? 'UPI' . rand(100000000, 999999999) : ($method === 'BANK_TRANSFER' ? 'NEFT' . rand(100000000, 999999999) : ($method === 'CARD' ? 'CARD' . rand(100000000, 999999999) : 'CHQ' . rand(100000, 999999))));
            
            // For cash payments, need a cash drawer session
            $drawerId = null;
            if ($method === 'CASH') {
                // Create or get an open drawer
                $stmt = $db->prepare("SELECT id FROM cash_drawer_sessions WHERE institute_id = ? AND status = 'OPEN' LIMIT 1");
                $stmt->execute([$instituteId]);
                $drawerId = $stmt->fetchColumn();
                if (!$drawerId) {
                    $stmt = $db->prepare("
                        INSERT INTO cash_drawer_sessions (institute_id, opened_by, opened_at, opening_balance, status)
                        VALUES (?, 1, NOW(), 0, 'OPEN')
                    ");
                    $stmt->execute([$instituteId]);
                    $drawerId = $db->lastInsertId();
                }
            }
            
            $stmt = $db->prepare("
                INSERT INTO fee_payments (institute_id, student_fee_account_id, payment_number, idempotency_key, amount, payment_method, reference_number, payment_date, status, collected_by, cash_drawer_session_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'POSTED', 1, ?)
            ");
            $stmt->execute([$instituteId, $faId, $paymentNumber, $idempotencyKey, $amount, $method, $refNo, $paymentDate, $drawerId]);
            
            $stmt = $db->prepare("SELECT id FROM fee_payments WHERE institute_id = ? AND payment_number = ?");
            $stmt->execute([$instituteId, $paymentNumber]);
            $paymentId = $stmt->fetchColumn();
            
            if ($paymentId) {
                // Allocate payment to charges (oldest first)
                $stmt = $db->prepare("
                    SELECT sfc.id, sfc.amount, 
                           (sfc.amount - COALESCE((SELECT SUM(fpa.allocated_amount) FROM fee_payment_allocations fpa WHERE fpa.student_fee_charge_id = sfc.id), 0)) as outstanding
                    FROM student_fee_charges sfc
                    WHERE sfc.institute_id = ? AND sfc.student_fee_account_id = ?
                    ORDER BY sfc.charged_at
                ");
                $stmt->execute([$instituteId, $faId]);
                $charges = $stmt->fetchAll(PDO::FETCH_ASSOC);
                
                $remainingToAllocate = $amount;
                foreach ($charges as $charge) {
                    if ($remainingToAllocate <= 0) break;
                    $allocAmount = min($charge['outstanding'], $remainingToAllocate);
                    if ($allocAmount <= 0) continue;
                    
                    $stmt = $db->prepare("
                        INSERT IGNORE INTO fee_payment_allocations (institute_id, fee_payment_id, student_fee_charge_id, student_fee_account_id, allocated_amount)
                        VALUES (?, ?, ?, ?, ?)
                    ");
                    $stmt->execute([$instituteId, $paymentId, $charge['id'], $faId, $allocAmount]);
                    $remainingToAllocate -= $allocAmount;
                    
                    // Ledger entry for payment
                    $stmt = $db->prepare("
                        INSERT IGNORE INTO student_fee_ledger_entries (institute_id, student_fee_account_id, entry_type, source_type, source_id, debit_amount, credit_amount, posted_at, posted_by)
                        VALUES (?, ?, 'PAYMENT', 'PAYMENT', ?, 0, ?, NOW(), 1)
                    ");
                    $stmt->execute([$instituteId, $faId, $paymentId, $allocAmount]);
                }
                
                // Create receipt
                $receiptCount++;
                $receiptNumber = "RCT-" . sprintf('%06d', $receiptCount);
                $stmt = $db->prepare("
                    INSERT IGNORE INTO fee_receipts (institute_id, payment_id, student_fee_account_id, receipt_number, received_amount, payment_method, payment_reference, issued_at, issued_by, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, 'ISSUED')
                ");
                $stmt->execute([$instituteId, $paymentId, $faId, $receiptNumber, $amount, $method, $refNo, $paymentDate]);
                
                // Update due date if balance remains
                $stmt = $db->prepare("SELECT SUM(amount) as total_charges FROM student_fee_charges WHERE institute_id = ? AND student_fee_account_id = ?");
                $stmt->execute([$instituteId, $faId]);
                $totalCharges = $stmt->fetchColumn() ?: 0;
                
                $stmt = $db->prepare("SELECT COALESCE(SUM(amount), 0) as total_paid FROM fee_payments WHERE institute_id = ? AND student_fee_account_id = ? AND status = 'POSTED'");
                $stmt->execute([$instituteId, $faId]);
                $totalPaid = $stmt->fetchColumn() ?: 0;
                
                $balance = $totalCharges - $totalPaid;
                if ($balance > 0) {
                    $newDueDate = date('Y-m-d', strtotime('+30 days', strtotime($paymentDate)));
                    $stmt = $db->prepare("UPDATE student_fee_accounts SET next_due_date = ? WHERE id = ?");
                    $stmt->execute([$newDueDate, $faId]);
                    
                    $stmt = $db->prepare("
                        INSERT INTO fee_due_updates (institute_id, student_fee_account_id, payment_id, previous_due_date, next_due_date, change_source, reason, updated_by)
                        VALUES (?, ?, ?, ?, ?, 'PAYMENT', 'Payment received, new due date set', 1)
                    ");
                    $stmt->execute([$instituteId, $faId, $paymentId, $einfo['admission_date'] ?? date('Y-m-d'), $newDueDate]);
                } else {
                    // Account settled
                    $stmt = $db->prepare("UPDATE student_fee_accounts SET next_due_date = NULL WHERE id = ?");
                    $stmt->execute([$faId]);
                    
                    $stmt = $db->prepare("
                        INSERT INTO fee_due_updates (institute_id, student_fee_account_id, payment_id, previous_due_date, next_due_date, change_source, reason, updated_by)
                        VALUES (?, ?, ?, ?, NULL, 'SETTLEMENT', 'Account fully settled', 1)
                    ");
                    $stmt->execute([$instituteId, $faId, $paymentId, $einfo['admission_date'] ?? date('Y-m-d')]);
                }
                
                // Cash drawer movement for cash payments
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
    // 11. EXAMINATION RECORDS
    // ==========================================
    echo "\n11. Creating Examination Records...\n";
    
    // CTS Subjects for Electrician (2-year trade)
    $ctsSubjects = [
        1 => [ // Electrician
            1 => ['Trade Practical', 'Formative Assessment', 'Trade Theory', 'Workshop Calculation & Science', 'Engineering Drawing', 'Employability Skills'],
            2 => ['Trade Practical', 'Formative Assessment', 'Trade Theory', 'Workshop Calculation & Science', 'Engineering Drawing', 'Employability Skills'],
        ],
        2 => [ // Fitter
            1 => ['Trade Practical', 'Formative Assessment', 'Trade Theory', 'Workshop Calculation & Science', 'Engineering Drawing', 'Employability Skills'],
            2 => ['Trade Practical', 'Formative Assessment', 'Trade Theory', 'Workshop Calculation & Science', 'Engineering Drawing', 'Employability Skills'],
        ],
        3 => [ // DEO (6-month, only Course Year 1)
            1 => ['Trade Practical', 'Formative Assessment', 'Trade Theory', 'Employability Skills'],
        ],
    ];
    
    $passMarks = [
        'Trade Practical' => 60, 'Formative Assessment' => 60,
        'Trade Theory' => 33, 'Workshop Calculation & Science' => 33,
        'Engineering Drawing' => 33, 'Employability Skills' => 33,
    ];
    
    $examCount = 0;
    $attemptCount = 0;
    
    foreach ($enrollmentIds as $enrollId => $einfo) {
        $studentId = $einfo['student_id'];
        $tradeId = $einfo['trade_id'];
        $duration = $einfo['duration'];
        $admDate = $einfo['admission_date'];
        $admId = $einfo['admission_id'];
        
        // Determine course years
        $courseYears = ($duration == 24) ? [1, 2] : [1];
        
        // Get batch course year dates for exam scheduling
        $stmt = $db->prepare("SELECT bc.course_year, bc.expected_end_date FROM batch_course_years bc WHERE bc.institute_id = ? AND bc.batch_id = (SELECT batch_id FROM admissions WHERE id = ?)");
        $stmt->execute([$instituteId, $admId]);
        $cyDates = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        
        if (empty($cyDates)) continue;
        
        foreach ($courseYears as $cy) {
            if (!isset($cyDates[$cy])) continue;
            $cyEndDate = $cyDates[$cy];
            
            // Main attempt (attempt_number = 1)
            // Exam date after training end
            $examDate = date('Y-m-d', strtotime('+30 days', strtotime($cyEndDate)));
            $declDate = date('Y-m-d', strtotime('+60 days', strtotime($cyEndDate)));
            
            // Determine result - most pass, some fail
            $resultRoll = rand(1, 100);
            $overallResult = ($resultRoll <= 80) ? 'PASS' : 'FAIL';
            
            $attemptCount++;
            $stmt = $db->prepare("
                INSERT IGNORE INTO student_exam_attempts (institute_id, enrollment_id, course_year, attempt_number, attempt_type, result_status, exam_date, result_declared_on, attendance_percentage, recorded_by)
                VALUES (?, ?, ?, 1, 'MAIN', ?, ?, ?, ?, 1)
            ");
            $attendance = rand(80, 100); // Most have good attendance
            $stmt->execute([$instituteId, $enrollId, $cy, $overallResult, $examDate, $declDate, $attendance]);
            
            $stmt = $db->prepare("SELECT id FROM student_exam_attempts WHERE institute_id = ? AND enrollment_id = ? AND course_year = ? AND attempt_number = 1");
            $stmt->execute([$instituteId, $enrollId, $cy]);
            $attemptId = $stmt->fetchColumn();
            
            if ($attemptId) {
                $examCount++;
                
                // Subject results
                $subjects = $ctsSubjects[$tradeId][$cy] ?? $ctsSubjects[$tradeId][1];
                foreach ($subjects as $subj) {
                    $maxMarks = 100;
                    $passMark = $passMarks[$subj] ?? 33;
                    $passThreshold = round($maxMarks * $passMark / 100);
                    
                    if ($overallResult === 'PASS') {
                        $marks = rand($passThreshold, $maxMarks);
                        $subjResult = 'PASS';
                    } else {
                        // For FAIL, some subjects pass, some fail
                        $subjRoll = rand(1, 100);
                        if ($subjRoll <= 60) {
                            $marks = rand($passThreshold, $maxMarks);
                            $subjResult = 'PASS';
                        } else {
                            $marks = rand(0, $passThreshold - 1);
                            $subjResult = 'FAIL';
                        }
                    }
                    
                    $stmt = $db->prepare("
                        INSERT IGNORE INTO student_exam_subject_results (institute_id, exam_attempt_id, subject_name, maximum_marks, marks_obtained, result_status)
                        VALUES (?, ?, ?, ?, ?, ?)
                    ");
                    $stmt->execute([$instituteId, $attemptId, $subj, $maxMarks, $marks, $subjResult]);
                }
                
                // Supplementary attempts for failed students
                if ($overallResult === 'FAIL') {
                    $numSupp = rand(1, 2); // 1 or 2 supplementary attempts
                    $prevDeclDate = $declDate;
                    
                    for ($suppNum = 2; $suppNum <= $numSupp + 1; $suppNum++) {
                        $suppExamDate = date('Y-m-d', strtotime('+30 days', strtotime($prevDeclDate)));
                        $suppDeclDate = date('Y-m-d', strtotime('+30 days', strtotime($suppExamDate)));
                        
                        // 50% chance to pass in supplementary
                        $suppResultRoll = rand(1, 100);
                        $suppOverall = ($suppResultRoll <= 50) ? 'PASS' : 'FAIL';
                        
                        $attemptCount++;
                        $stmt = $db->prepare("
                            INSERT IGNORE INTO student_exam_attempts (institute_id, enrollment_id, course_year, attempt_number, attempt_type, result_status, exam_date, result_declared_on, attendance_percentage, recorded_by)
                            VALUES (?, ?, ?, ?, 'SUPPLEMENTARY', ?, ?, ?, ?, 1)
                        ");
                        $stmt->execute([$instituteId, $enrollId, $cy, $suppNum, $suppOverall, $suppExamDate, $suppDeclDate, rand(75, 95)]);
                        
                        $stmt = $db->prepare("SELECT id FROM student_exam_attempts WHERE institute_id = ? AND enrollment_id = ? AND course_year = ? AND attempt_number = ?");
                        $stmt->execute([$instituteId, $enrollId, $cy, $suppNum]);
                        $suppAttemptId = $stmt->fetchColumn();
                        
                        if ($suppAttemptId) {
                            // Only record subjects that were failed/absent in previous attempt
                            $stmt = $db->prepare("SELECT subject_name FROM student_exam_subject_results WHERE institute_id = ? AND exam_attempt_id = ? AND result_status IN ('FAIL', 'ABSENT')");
                            $stmt->execute([$instituteId, $attemptId]); // previous attempt
                            $failedSubjects = $stmt->fetchAll(PDO::FETCH_COLUMN);
                            
                            foreach ($failedSubjects as $subj) {
                                $maxMarks = 100;
                                $passMark = $passMarks[$subj] ?? 33;
                                $passThreshold = round($maxMarks * $passMark / 100);
                                
                                if ($suppOverall === 'PASS') {
                                    $marks = rand($passThreshold, $maxMarks);
                                    $subjResult = 'PASS';
                                } else {
                                    $subjRoll = rand(1, 100);
                                    if ($subjRoll <= 60) {
                                        $marks = rand($passThreshold, $maxMarks);
                                        $subjResult = 'PASS';
                                    } else {
                                        $marks = rand(0, $passThreshold - 1);
                                        $subjResult = 'FAIL';
                                    }
                                }
                                
                                $stmt = $db->prepare("
                                    INSERT IGNORE INTO student_exam_subject_results (institute_id, exam_attempt_id, subject_name, maximum_marks, marks_obtained, result_status)
                                    VALUES (?, ?, ?, ?, ?, ?)
                                ");
                                $stmt->execute([$instituteId, $suppAttemptId, $subj, $maxMarks, $marks, $subjResult]);
                            }
                        }
                        
                        $prevDeclDate = $suppDeclDate;
                        $attemptId = $suppAttemptId; // For next iteration's failed subjects
                    }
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
        // Check if all required course years have PASS
        $stmt = $db->prepare("
            SELECT course_year, MAX(CASE WHEN result_status = 'PASS' THEN 1 ELSE 0 END) as has_pass
            FROM student_exam_attempts
            WHERE institute_id = ? AND enrollment_id = ?
            GROUP BY course_year
        ");
        $stmt->execute([$instituteId, $enrollId]);
        $results = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        
        $allPass = true;
        $requiredYears = ($einfo['duration'] == 24) ? [1, 2] : [1];
        foreach ($requiredYears as $cy) {
            if (!isset($results[$cy]) || $results[$cy] != 1) {
                $allPass = false;
                break;
            }
        }
        
        if (!$allPass) continue; // Not eligible for certificate
        
        // Create NOT_ISSUED certificate first
        $stmt = $db->prepare("
            INSERT IGNORE INTO student_certificates (institute_id, enrollment_id, certificate_type, issue_status, recorded_by)
            VALUES (?, ?, 'CTS_FINAL', 'NOT_ISSUED', 1)
        ");
        $stmt->execute([$instituteId, $enrollId]);
        
        $stmt = $db->prepare("SELECT id FROM student_certificates WHERE institute_id = ? AND enrollment_id = ?");
        $stmt->execute([$instituteId, $enrollId]);
        $certId = $stmt->fetchColumn();
        
        if ($certId) {
            // 80% chance to issue
            if (rand(1, 100) <= 80) {
                $ntcNumber = "NTC-" . date('Y') . "-" . sprintf('%06d', $ntcCounter++);
                $issueDate = date('Y-m-d', strtotime('+30 days', strtotime($einfo['admission_date'])));
                
                $stmt = $db->prepare("
                    UPDATE student_certificates 
                    SET issue_status = 'ISSUED', certificate_number = ?, issued_on = ?, issued_by = 1
                    WHERE id = ?
                ");
                $stmt->execute([$ntcNumber, $issueDate, $certId]);
                $certCount++;
            }
        }
    }
    
    echo "Total certificates issued: {$certCount}\n";
    
    // ==========================================
    // 13. FEE WAIVERS, REFUNDS, REVERSALS (some)
    // ==========================================
    echo "\n13. Creating Fee Waivers/Refunds/Reversals...\n";
    
    // Random waivers for some students
    $waiverCount = 0;
    foreach ($feeAccountIds as $faId => $faInfo) {
        if (rand(1, 100) <= 5) { // 5% get waiver
            $waiverCount++;
            $stmt = $db->prepare("
                INSERT IGNORE INTO fee_waivers (institute_id, student_fee_account_id, waiver_number, amount, reason, status, requested_by, approved_by, approved_at)
                VALUES (?, ?, ?, ?, ?, 'APPROVED', 1, 1, NOW())
            ");
            $waiverNum = "WVR-" . sprintf('%06d', $waiverCount);
            $waiverAmt = rand(500, 3000);
            $stmt->execute([$instituteId, $faId, $waiverNum, $waiverAmt, 'Merit-based waiver for test student']);
            
            $stmt = $db->prepare("SELECT id FROM fee_waivers WHERE institute_id = ? AND waiver_number = ?");
            $stmt->execute([$instituteId, $waiverNum]);
            $wvId = $stmt->fetchColumn();
            
            if ($wvId) {
                // Allocate to charges
                $stmt = $db->prepare("SELECT id, amount FROM student_fee_charges WHERE institute_id = ? AND student_fee_account_id = ? ORDER BY charged_at LIMIT 1");
                $stmt->execute([$instituteId, $faId]);
                $charge = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($charge) {
                    $allocAmt = min($waiverAmt, $charge['amount']);
                    $stmt = $db->prepare("
                        INSERT IGNORE INTO fee_waiver_allocations (institute_id, fee_waiver_id, student_fee_charge_id, student_fee_account_id, allocated_amount)
                        VALUES (?, ?, ?, ?, ?)
                    ");
                    $stmt->execute([$instituteId, $wvId, $charge['id'], $faId, $allocAmt]);
                    
                    // Ledger entry
                    $stmt = $db->prepare("
                        INSERT IGNORE INTO student_fee_ledger_entries (institute_id, student_fee_account_id, entry_type, source_type, source_id, debit_amount, credit_amount, posted_at, posted_by)
                        VALUES (?, ?, 'WAIVER', 'WAIVER', ?, 0, ?, NOW(), 1)
                    ");
                    $stmt->execute([$instituteId, $faId, $wvId, $allocAmt]);
                }
            }
        }
    }
    echo "Waivers created: {$waiverCount}\n";
    
    // Some refunds for accounts with credit balance
    $refundCount = 0;
    foreach ($feeAccountIds as $faId => $faInfo) {
        // Check if account has credit (overpayment)
        $stmt = $db->prepare("
            SELECT 
                COALESCE(SUM(sfc.amount), 0) as total_charges,
                COALESCE(SUM(CASE WHEN fle.entry_type = 'PAYMENT' THEN fle.credit_amount ELSE 0 END), 0) as total_payments,
                COALESCE(SUM(CASE WHEN fle.entry_type = 'WAIVER' THEN fle.credit_amount ELSE 0 END), 0) as total_waivers
            FROM student_fee_accounts sfa
            LEFT JOIN student_fee_charges sfc ON sfc.institute_id = sfa.institute_id AND sfc.student_fee_account_id = sfa.id
            LEFT JOIN student_fee_ledger_entries fle ON fle.institute_id = sfa.institute_id AND fle.student_fee_account_id = sfa.id
            WHERE sfa.institute_id = ? AND sfa.id = ?
            GROUP BY sfa.id
        ");
        $stmt->execute([$instituteId, $faId]);
        $bal = $stmt->fetch(PDO::FETCH_ASSOC);
        
        $credit = ($bal['total_payments'] + $bal['total_waivers']) - $bal['total_charges'];
        if ($credit > 100 && rand(1, 100) <= 10) { // 10% of credit accounts get refund
            $refundCount++;
            $refundAmt = min($credit, rand(500, 5000));
            $stmt = $db->prepare("
                INSERT IGNORE INTO fee_refunds (institute_id, student_fee_account_id, refund_number, amount, refund_method, reference_number, reason, status, requested_by, approved_by, approved_at, paid_by, refunded_at)
                VALUES (?, ?, ?, ?, 'BANK_TRANSFER', ?, ?, 'PAID', 1, 1, NOW(), 1, NOW())
            ");
            $refNum = "RFD-" . sprintf('%06d', $refundCount);
            $refRef = 'NEFT' . rand(100000000, 999999999);
            $stmt->execute([$instituteId, $faId, $refNum, $refundAmt, $refRef, 'Refund of excess payment for test student']);
            
            // Ledger entry for refund
            $stmt = $db->prepare("SELECT id FROM fee_refunds WHERE institute_id = ? AND refund_number = ?");
            $stmt->execute([$instituteId, $refNum]);
            $rfId = $stmt->fetchColumn();
            
            if ($rfId) {
                $stmt = $db->prepare("
                    INSERT IGNORE INTO student_fee_ledger_entries (institute_id, student_fee_account_id, entry_type, source_type, source_id, debit_amount, credit_amount, posted_at, posted_by)
                    VALUES (?, ?, 'REFUND', 'REFUND', ?, ?, 0, NOW(), 1)
                ");
                $stmt->execute([$instituteId, $faId, $rfId, $refundAmt]);
            }
        }
    }
    echo "Refunds created: {$refundCount}\n";
    
    // Some payment reversals
    $reversalCount = 0;
    foreach ($feeAccountIds as $faId => $faInfo) {
        $stmt = $db->prepare("SELECT id FROM fee_payments WHERE institute_id = ? AND student_fee_account_id = ? AND status = 'POSTED' ORDER BY RAND() LIMIT 1");
        $stmt->execute([$instituteId, $faId]);
        $paymentId = $stmt->fetchColumn();
        
        if ($paymentId && rand(1, 100) <= 3) { // 3% chance of reversal
            $reversalCount++;
            $stmt = $db->prepare("
                INSERT IGNORE INTO fee_payment_reversals (institute_id, original_payment_id, reversal_number, reason, status, requested_by, approved_by, reversed_at)
                VALUES (?, ?, ?, 'Test reversal for duplicate payment', 'EXECUTED', 1, 1, NOW())
            ");
            $revNum = "REV-" . sprintf('%06d', $reversalCount);
            $stmt->execute([$instituteId, $paymentId, $revNum]);
            
            $stmt = $db->prepare("SELECT id FROM fee_payment_reversals WHERE institute_id = ? AND reversal_number = ?");
            $stmt->execute([$instituteId, $revNum]);
            $revId = $stmt->fetchColumn();
            
            if ($revId) {
                // Update payment status
                $stmt = $db->prepare("UPDATE fee_payments SET status = 'REVERSED' WHERE id = ?");
                $stmt->execute([$paymentId]);
                
                // Void receipt
                $stmt = $db->prepare("UPDATE fee_receipts SET status = 'VOID', voided_at = NOW(), void_reason = 'Payment reversed' WHERE payment_id = ?");
                $stmt->execute([$paymentId]);
                
                // Get payment amount for ledger
                $stmt = $db->prepare("SELECT amount FROM fee_payments WHERE id = ?");
                $stmt->execute([$paymentId]);
                $payAmt = $stmt->fetchColumn();
                
                // Ledger reversal entry
                $stmt = $db->prepare("
                    INSERT IGNORE INTO student_fee_ledger_entries (institute_id, student_fee_account_id, entry_type, source_type, source_id, debit_amount, credit_amount, posted_at, posted_by)
                    VALUES (?, ?, 'REVERSAL', 'REVERSAL', ?, ?, 0, NOW(), 1)
                ");
                $stmt->execute([$instituteId, $faId, $paymentId, $payAmt]);
                
                // Due date update
                $stmt = $db->prepare("
                    INSERT INTO fee_due_updates (institute_id, student_fee_account_id, payment_id, previous_due_date, next_due_date, change_source, reason, updated_by)
                    VALUES (?, ?, ?, NULL, DATE_ADD(NOW(), INTERVAL 30 DAY), 'REVERSAL', 'Payment reversed, due date reset', 1)
                ");
                $stmt->execute([$instituteId, $faId, $paymentId]);
            }
        }
    }
    echo "Reversals created: {$reversalCount}\n";
    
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