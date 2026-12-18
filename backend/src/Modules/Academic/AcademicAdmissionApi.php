<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/../../Core/AdmissionPortalPolicy.php';
require_once __DIR__ . '/../Fees/FeeApi.php';
require_once __DIR__ . '/AdmissionChecks.php';
require_once __DIR__ . '/AdmissionQualifications.php';
require_once __DIR__ . '/AdmissionEligibility.php';
require_once __DIR__ . '/AdmissionForm.php';
require_once __DIR__ . '/AdmissionApplications.php';

final class AcademicAdmissionApi extends ApiModule
{
    private readonly AdmissionChecks $checks;

    public function __construct(PDO $db, ApiRequest $request)
    {
        parent::__construct($db, $request);
        $this->checks = new AdmissionChecks($db);
    }

    public function academicSessions(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        ApiResponse::json(['data' => $this->db->query('SELECT id, session_year, session_code FROM academic_sessions ORDER BY session_year DESC')->fetchAll()]);
    }

    public function academicIntakes(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->query("SELECT ai.id, acs.session_year AS dgt_session, acs.session_code AS dgt_session_code, ai.academic_session_id, training_pattern, CASE training_pattern WHEN 'REGULAR' THEN 'One & Two Year Trades' WHEN 'BATCH_I' THEN 'Six Months — Batch-I' WHEN 'BATCH_II' THEN 'Six Months — Batch-II' END AS training_pattern_label,
            admission_start_date, admission_end_date, training_start_date,
            training_period_end_date, expected_aitt_period, status, source_order_reference
            FROM academic_intakes ai JOIN academic_sessions acs ON acs.id = ai.academic_session_id ORDER BY acs.session_year DESC, training_start_date, ai.id");
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function academicIntakeDateHistory(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->query(
            "SELECT h.id, acs.session_year AS dgt_session, acs.session_code AS dgt_session_code, ai.training_pattern,
                    CASE ai.training_pattern WHEN 'REGULAR' THEN 'One & Two Year Trades' WHEN 'BATCH_I' THEN 'Six Months — Batch-I' WHEN 'BATCH_II' THEN 'Six Months — Batch-II' END AS training_pattern_label,
                    h.previous_admission_start_date, h.previous_admission_end_date,
                    h.new_admission_start_date, h.new_admission_end_date,
                    h.previous_training_start_date, h.previous_training_period_end_date,
                    h.new_training_start_date, h.new_training_period_end_date,
                    h.previous_source_order_reference, h.new_source_order_reference,
                    h.change_reason, COALESCE(u.username, 'Trusted operator') AS changed_by,
                    h.changed_at
             FROM academic_intake_date_history h
             JOIN academic_intakes ai ON ai.id = h.academic_intake_id
             JOIN academic_sessions acs ON acs.id = ai.academic_session_id
             LEFT JOIN users u ON u.id = h.changed_by
             ORDER BY h.changed_at DESC, h.id DESC"
        );
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function batches(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->prepare(
            "SELECT b.id, b.batch_code, b.status, b.itsu_register_id, g.trade_unit_id, g.is_dst_affiliated, u.cts_trade_id,
                    t.unit_strength AS seat_capacity,
                    t.unit_strength, u.unit_number, u.affiliation_order_number,
                    g.status AS itsu_status, u.status AS unit_status,
                    (SELECT COUNT(*) FROM admissions a WHERE a.institute_id = b.institute_id AND a.batch_id = b.id
                        AND a.admission_status = 'APPROVED') AS approved_admissions,
                    " . SeatRule::batchColumns('b') . ",
                    t.trade_name, t.dgt_trade_code, t.duration_months, t.status AS trade_status, t.entry_qualification, t.entry_subjects, t.minimum_age_years, t.maximum_age_years, t.entry_qualification_level, t.entry_subject_rule,
                    u.affiliation_status, g.shift_id, s.shift_name, s.shift_number, s.status AS shift_status,
                    b.academic_intake_id, acs.session_year AS dgt_session, acs.session_code AS dgt_session_code, ai.training_pattern, CASE ai.training_pattern WHEN 'REGULAR' THEN 'One & Two Year Trades' WHEN 'BATCH_I' THEN 'Six Months — Batch-I' WHEN 'BATCH_II' THEN 'Six Months — Batch-II' END AS training_pattern_label,
                    ai.admission_start_date, ai.admission_end_date, ai.training_start_date,
                    ai.training_period_end_date, ai.status AS intake_status
             FROM batches b
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             JOIN shifts s ON s.id = g.shift_id
             JOIN academic_intakes ai ON ai.id = b.academic_intake_id
             JOIN academic_sessions acs ON acs.id = ai.academic_session_id
             WHERE b.institute_id = ? ORDER BY ai.training_start_date DESC, t.trade_name, b.batch_code"
        );
        $stmt->execute([$instituteId]);
        // Admission status follows the linked intake's effective closing date (extensions update it) and today's IST date.
        $today = DateValue::todayIst();
        $rows = array_map(static fn(array $row): array => $row + [
            'admission_status' => DateValue::admissionStatus($row['admission_end_date'], $today),
        ], $stmt->fetchAll());
        ApiResponse::json(['data' => $rows]);
    }

    public function createBatch(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'batch.manage');
        $body = $this->validatedBody();
        ApiValidator::requireValid($body, [
            'itsu_register_id' => ['required' => true, 'type' => 'integer', 'min' => 1],
            'academic_intake_id' => ['required' => true, 'type' => 'integer', 'min' => 1],
            'status' => ['type' => 'string', 'values' => ['PLANNED', 'ACTIVE']],
        ]);
        $itsuId = filter_var($body['itsu_register_id'] ?? null, FILTER_VALIDATE_INT);
        $intakeId = filter_var($body['academic_intake_id'] ?? null, FILTER_VALIDATE_INT);
        $status = $body['status'] ?? 'PLANNED';
        if (!$itsuId || !$intakeId || !in_array($status, ['PLANNED','ACTIVE'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Batch details are invalid.', 422);
        }
        // Activating a batch is the Principal's lifecycle action (batch.status), also when it is created active.
        if ($status === 'ACTIVE') $this->authorizeInstitute($session, $instituteId, 'batch.status');
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $context = $pdo->prepare(
                "SELECT t.id AS trade_id, t.trade_code, t.duration_months, u.unit_number, s.shift_number
                 FROM itsu_register g
                 JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
                 JOIN cts_trades t ON t.id = u.cts_trade_id
                 JOIN shifts s ON s.id = g.shift_id
                 WHERE g.id = ? AND g.institute_id = ? AND g.status = 'ACTIVE'
                   AND u.status = 'ACTIVE' AND u.affiliation_status = 'AFFILIATED'
                   AND TRIM(COALESCE(u.affiliation_order_number, '')) <> ''
                   AND t.status = 'ACTIVE' AND s.status = 'ACTIVE' FOR UPDATE"
            );
            $context->execute([$itsuId, $instituteId]);
            $registration = $context->fetch(PDO::FETCH_ASSOC);
            if (!$registration) ApiResponse::error('ITSU_NOT_ELIGIBLE', 'Selected ITSU must be active with confirmed trade-unit affiliation.', 422);
            $query = $pdo->prepare('SELECT ai.*, acs.session_year AS dgt_session, acs.session_code AS dgt_session_code FROM academic_intakes ai JOIN academic_sessions acs ON acs.id = ai.academic_session_id WHERE ai.id = ? FOR UPDATE');
            $query->execute([$intakeId]);
            $intake = $query->fetch(PDO::FETCH_ASSOC);
            if (!$intake || $intake['status'] !== 'ACTIVE') {
                ApiResponse::error('INTAKE_NOT_ACTIVE', 'Select an active academic intake.', 422);
            }
            $months = (int) $registration['duration_months'];
            $allowed = $months <= 6 ? ['BATCH_I','BATCH_II'] : ['REGULAR'];
            if (!in_array($intake['training_pattern'], $allowed, true)) {
                ApiResponse::error('INVALID_TRAINING_PATTERN', 'Academic Intake is not compatible with the trade duration.', 422);
            }
            AdmissionChecks::requireIntakeShift($intake['training_pattern'], (int) $registration['shift_number']);
            $trade = (string) $registration['trade_code'];
            if (!preg_match('/^[0-9]{1,16}$/D', $trade)) $trade = 'T' . $registration['trade_id'];
            $suffix = match ($intake['training_pattern']) {
                'BATCH_I' => '-I', 'BATCH_II' => '-II', default => ''
            };
            $code = sprintf('%s-U%d-S%d-%d%s', $trade, $registration['unit_number'],
                $registration['shift_number'], $intake['dgt_session'], $suffix);
            $stmt = $pdo->prepare(
                'INSERT INTO batches (institute_id, itsu_register_id, academic_intake_id, batch_code, status)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $stmt->execute([$instituteId, $itsuId, $intakeId, $code, $status]);
            $batchId = (int) $pdo->lastInsertId();
            $plan = $pdo->prepare(
                'INSERT INTO batch_course_years (institute_id, batch_id, course_year, academic_intake_id, planning_status, training_start_date, expected_end_date)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $plan->execute([$instituteId, $batchId, 1, $intakeId, 'CONFIRMED',
                $intake['training_start_date'], $intake['training_period_end_date']]);
            if ($months > 12) {
                $nextCalendar = $pdo->prepare(
                    "SELECT ai.id, ai.status, training_start_date, training_period_end_date FROM academic_intakes ai JOIN academic_sessions acs ON acs.id = ai.academic_session_id
                     WHERE acs.session_year = ? AND training_pattern = 'REGULAR'"
                );
                $nextCalendar->execute([(int) $intake['dgt_session'] + 1]);
                $nextDates = $nextCalendar->fetch();
                $calendarReady = $nextDates && in_array($nextDates['status'], ['ACTIVE', 'COMPLETED'], true);
                $plan->execute([$instituteId, $batchId, 2, $nextDates['id'] ?? null, 'PLANNED',
                    $calendarReady ? $nextDates['training_start_date'] : null,
                    $calendarReady ? $nextDates['training_period_end_date'] : null]);
            }
            CourseYearIntake::validateBatch($pdo, $instituteId, $batchId);
            CourseYearIntake::recordCreation($pdo, $instituteId, $batchId, (int)$session['user_id']);
            $this->checks->requireFreeItsu($instituteId, $batchId);
            $this->audit((int) $session['user_id'], null, $instituteId, 'BATCH_CREATED', 'SUCCESS');
            $pdo->commit();
        } catch (CourseYearPlanException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            ApiResponse::error($error->errorCode, $error->getMessage(), 422);
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') {
                ApiResponse::error('BATCH_EXISTS', 'This ITSU already has a batch for the selected intake.', 409);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id' => $batchId, 'batch_code' => $code], 201);
    }

    public function updateBatchStatus(array $session, int $instituteId, int $batchId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'batch.status');
        $status = $this->validatedBody()['status'] ?? null;
        if (!in_array($status, ['ACTIVE', 'COMPLETED', 'CANCELLED'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Choose ACTIVE, COMPLETED or CANCELLED.', 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $query = $pdo->prepare(
                "SELECT b.status, u.status AS unit_status, u.affiliation_status, u.affiliation_order_number, g.status AS itsu_status,
                        t.status AS trade_status, s.status AS shift_status, s.shift_number,
                        ai.status AS intake_status, ai.training_pattern
                 FROM batches b
                 JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
                 JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
                 JOIN cts_trades t ON t.id = u.cts_trade_id
                 JOIN shifts s ON s.id = g.shift_id
                 JOIN academic_intakes ai ON ai.id = b.academic_intake_id
                 JOIN academic_sessions acs ON acs.id = ai.academic_session_id
                 WHERE b.id = ? AND b.institute_id = ? FOR UPDATE"
            );
            $query->execute([$batchId, $instituteId]);
            $current = $query->fetch(PDO::FETCH_ASSOC);
            if (!$current) {
                $pdo->rollBack();
                ApiResponse::error('BATCH_NOT_FOUND', 'Batch was not found in this institute.', 404);
            }
            if ($current['status'] === $status) {
                $pdo->commit();
                ApiResponse::json(['ok' => true, 'status' => $status, 'no_change' => true]);
            }

            $allowed = match ($current['status']) {
                'PLANNED' => ['ACTIVE', 'CANCELLED'],
                'ACTIVE' => ['COMPLETED', 'CANCELLED'],
                default => [],
            };
            if (!in_array($status, $allowed, true)) {
                $pdo->rollBack();
                ApiResponse::error('INVALID_BATCH_TRANSITION', 'This batch status cannot transition to the requested status.', 409);
            }
            if ($status === 'ACTIVE') {
                $this->checks->requireFreeItsu($instituteId, $batchId);
                if ($current['unit_status'] !== 'ACTIVE' || $current['affiliation_status'] !== 'AFFILIATED'
                    || trim((string) $current['affiliation_order_number']) === ''
                    || $current['itsu_status'] !== 'ACTIVE' || $current['intake_status'] !== 'ACTIVE'
                    || $current['trade_status'] !== 'ACTIVE' || $current['shift_status'] !== 'ACTIVE') {
                    ApiResponse::error('BATCH_NOT_READY', 'Activate the intake, trade, shift and ITSU, and confirm trade-unit affiliation.', 422);
                }
                AdmissionChecks::requireIntakeShift($current['training_pattern'], (int) $current['shift_number']);
            }
            if ($status === 'COMPLETED' || $status === 'CANCELLED') {
                $open = $pdo->prepare(
                    "SELECT
                        (SELECT COUNT(*) FROM admissions a
                         WHERE a.institute_id = ? AND a.batch_id = ?
                           AND a.admission_status IN ('PENDING','CORRECTION_REQUIRED')) AS pending_admissions,
                        (SELECT COUNT(*) FROM enrollments e
                         JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
                         WHERE e.institute_id = ? AND a.batch_id = ? AND e.status IN ('PROVISIONAL','ACTIVE')) AS active_enrollments"
                );
                $open->execute([$instituteId, $batchId, $instituteId, $batchId]);
                $counts = $open->fetch(PDO::FETCH_ASSOC);
                $pending = (int) $counts['pending_admissions'];
                $active = (int) $counts['active_enrollments'];
                if ($pending > 0 || $active > 0) {
                    $pdo->rollBack();
                    ApiResponse::error('BATCH_HAS_OPEN_TRAINEES', sprintf(
                        'Resolve the %d pending admission(s) and %d provisional or active enrollment(s) in this batch before marking it %s.',
                        $pending, $active, $status
                    ), 409);
                }
            }

            $update = $pdo->prepare('UPDATE batches SET status = ? WHERE id = ? AND institute_id = ?');
            $update->execute([$status, $batchId, $instituteId]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'BATCH_STATUS_' . $status, 'SUCCESS');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['ok' => true, 'status' => $status]);
    }

    // Admission lists carry only what the registers and pickers show; personal details (Aadhaar, date of birth,
    // parents, address, 10th certificate) come from the single-record detail below.
    private const ADMISSION_FROM = "FROM admissions a
             JOIN students st ON st.id = a.student_id AND st.institute_id = a.institute_id
             JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
             JOIN academic_intakes ai ON ai.id = b.academic_intake_id
             JOIN academic_sessions acs ON acs.id = ai.academic_session_id
             LEFT JOIN users portal_user ON portal_user.id = a.portal_updated_by";

    /** SQL condition: the application can still be edited, so its missing details are actionable. */
    private static function pendingDetailsLiveSql(): string
    {
        return "a.prn IS NULL
            AND a.portal_status IN ('NOT_TRACKED','SENT_BACK')
            AND a.admission_status IN ('PENDING','CORRECTION_REQUIRED','APPROVED')
            AND NOT EXISTS (SELECT 1 FROM enrollments live_e WHERE live_e.institute_id = a.institute_id
                            AND live_e.admission_id = a.id AND live_e.status IN ('WITHDRAWN','CANCELLED'))";
    }

    /**
     * SQL expression counting the groups of optional admission details still awaited, for the list aliases
     * a (admissions) and st (students). Keep in sync with pendingDetailLabels() used by the detail endpoint.
     */
    private static function pendingDetailsSql(): string
    {
        $part = static fn(string $condition): string => "(CASE WHEN {$condition} THEN 1 ELSE 0 END)";
        return implode(' + ', [
            $part("st.email IS NULL OR TRIM(st.email) = ''"),
            $part('st.uid_hash IS NULL AND COALESCE(st.aadhaar_not_available, 0) = 0'),
            $part("st.nationality IS NULL OR TRIM(st.nationality) = ''"),
            $part('a.admission_source IS NULL'),
            $part('st.state_reservation_category IS NULL'),
            $part("st.state_reservation_category IN ('SC','ST','BC','EBC','RCG') AND (a.bc_ebc_certificate_number IS NULL OR a.bc_ebc_certificate_issue_date IS NULL OR a.caste_certificate_authority IS NULL)"),
            $part("(st.economically_weaker_section = 1 OR st.state_reservation_category = 'EWS') AND (a.ews_certificate_number IS NULL OR a.ews_certificate_issue_date IS NULL OR a.ews_certificate_authority IS NULL)"),
            $part('st.bihar_domicile = 1 AND (a.residential_certificate_number IS NULL OR a.residential_certificate_issue_date IS NULL OR a.residential_certificate_authority IS NULL)'),
            $part('st.perm_address_line IS NULL OR st.perm_village_city IS NULL OR st.perm_post_office IS NULL OR st.perm_police_station IS NULL OR st.perm_district IS NULL OR st.perm_state IS NULL OR st.perm_pin_code IS NULL'),
            $part('a.declaration_accepted = 0'),
            $part('a.admission_undertaking = 0'),
            $part('a.anti_ragging_undertaking = 0'),
            $part('st.has_disability = 1 AND (st.pwd_category IS NULL OR st.pwd_percentage IS NULL OR st.udid_number IS NULL)'),
            $part("a.other_quota IS NOT NULL AND a.other_quota <> 'NONE' AND a.other_quota_detail IS NULL"),
            $part('a.previous_iti_training IS NULL'),
            $part('a.previous_iti_training = 1 AND (a.previous_iti_name IS NULL OR a.previous_iti_trade IS NULL OR a.previous_iti_session IS NULL OR a.previous_iti_enrolment_number IS NULL)'),
            $part("a.admission_source = 'ITICAT_COUNSELLING' AND (a.iticat_roll_number IS NULL OR a.allotment_letter_number IS NULL OR a.allotment_round IS NULL)"),
        ]);
    }

    /** Readable labels shared with the manual portal endpoint and the trusted SIDH sync. */
    private static function pendingDetailLabels(array $row): array
    {
        return AdmissionPortalPolicy::pendingDetailLabels($row);
    }

    public function admissions(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'admission.view');
        $where = 'a.institute_id = ?';
        $params = [$instituteId];
        $batchId = $this->request->integerQuery('batch_id');
        if ($batchId !== null) {
            $where .= ' AND a.batch_id = ?';
            $params[] = $batchId;
        }
        $this->respondList(
            "SELECT a.id, a.application_number, a.student_id, st.full_name, st.mobile_number,
                    a.batch_id, b.batch_code, acs.session_year AS academic_year,
                    a.state_registration_number, acs.session_code AS dgt_session_code, a.admitted_on, a.trainee_type, a.admission_status,
                    a.portal_status, a.portal_return_stage, a.portal_reference, a.portal_updated_at,
                    portal_user.username AS portal_updated_by,
                    a.verification_status, a.prn, a.decision_on, a.decision_note, st.email IS NOT NULL AS has_email,
                    (st.user_id IS NOT NULL) AS has_user_login,
                    EXISTS (SELECT 1 FROM student_qualifications q
                            JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
                            JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
                            JOIN cts_trades t ON t.id = u.cts_trade_id
                            WHERE q.id = a.eligibility_qualification_id AND (q.qualification_level = 'OTHER'
                              OR q.subject_basis = 'EQUIVALENT'
                              OR (t.entry_subject_rule = 'SCIENCE_MATHEMATICS' AND q.subject_basis = 'VOCATIONAL_SAME_SECTOR'))) AS eligibility_needs_verification,
                    (SELECT e.status FROM enrollments e WHERE e.institute_id = a.institute_id AND e.admission_id = a.id) AS enrollment_status,
                    (CASE WHEN " . self::pendingDetailsLiveSql() . "
                          THEN (" . self::pendingDetailsSql() . ") ELSE 0 END) AS pending_details_count",
            self::ADMISSION_FROM, $where, $params, 'a.created_at DESC, a.id DESC',
            ['st.full_name', 'st.mobile_number', 'a.application_number', 'a.iticat_roll_number', 'a.state_registration_number', 'b.batch_code', 'a.prn', 'a.admission_status', 'a.portal_status', 'CAST(a.id AS CHAR)'],
            ['admission_status' => 'a.admission_status', 'portal_status' => 'a.portal_status'],
        );
    }

    public function admissionDetail(array $session, int $instituteId, int $admissionId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'admission.view');
        $stmt = $this->db->prepare(
            "SELECT a.id, a.student_id, st.full_name, st.mobile_number, st.email,
                    st.uid_last4, st.gender, st.date_of_birth, st.father_guardian_name, st.mother_name, st.category,
                    st.highest_qualification, st.has_disability, st.pwd_category, st.economically_weaker_section,
                    st.state_reservation_category, st.bihar_domicile,
                    st.full_name_hindi, st.guardian_name, st.marital_status, st.blood_group, st.nationality, st.religion,
                    st.aadhaar_not_available, st.alternate_mobile, st.perm_post_office, st.perm_police_station,
                    st.corr_post_office, st.corr_police_station, st.pwd_percentage, st.udid_number,
                    st.bank_account_holder, st.bank_name, st.bank_ifsc, st.bank_account_number,
                    a.admission_source, a.iticat_roll_number, a.iticat_rank, a.iticat_registration_number, a.allotment_letter_number, a.allotment_round,
                    a.bc_ebc_certificate_number, a.bc_ebc_certificate_issue_date, a.caste_certificate_authority,
                    a.ews_certificate_number, a.ews_certificate_issue_date, a.ews_certificate_authority,
                    a.residential_certificate_number, a.residential_certificate_issue_date, a.residential_certificate_authority,
                    a.other_quota, a.other_quota_detail,
                    a.medical_fitness_certified, a.medical_certificate_number, a.medical_certificate_issue_date, a.medical_certificate_issuer,
                    a.tc_certificate_number, a.tc_certificate_issue_date, a.tc_certificate_issuing_school,
                    a.previous_iti_training, a.previous_iti_name, a.previous_iti_trade, a.previous_iti_session, a.previous_iti_enrolment_number,
                    a.hostel_required, a.anti_ragging_undertaking, a.declared_place,
                    a.batch_id, b.batch_code, acs.session_year AS academic_year,
                    a.state_registration_number, acs.session_code AS dgt_session_code, a.admitted_on,
                    a.trainee_type, a.is_dual_mode, a.admission_status,
                    (SELECT e.status FROM enrollments e WHERE e.institute_id = a.institute_id AND e.admission_id = a.id) AS enrollment_status,
                    a.portal_status, a.portal_return_stage, a.portal_reference, a.portal_updated_at,
                    portal_user.username AS portal_updated_by,
                    a.verification_status, a.prn, a.decision_on, a.decision_note,
                    a.application_number, a.admission_undertaking, a.declaration_accepted, a.declared_by, a.declared_by_name, a.declared_on,
                    eq.qualification_level AS eligibility_qualification, eq.subject_basis AS eligibility_subject_basis,
                    a.eligibility_verified_on, verifier.username AS eligibility_verified_by,
                    st.perm_address_line, st.perm_village_city, st.perm_block_locality, st.perm_district, st.perm_state, st.perm_pin_code,
                    st.corr_same_as_permanent, st.corr_address_line, st.corr_village_city, st.corr_block_locality, st.corr_district,
                    st.corr_state, st.corr_pin_code, st.apaar_id, st.apaar_consent,
                    st.apaar_consent_form_reference, st.apaar_consent_signed_at, st.apaar_consent_signed_by,
                    i.official_name AS institute_name, i.mis_code, t.trade_name, t.entry_qualification, t.entry_subjects,
                    t.entry_qualification_level, t.entry_subject_rule, s.shift_name, u.unit_number
             " . self::ADMISSION_FROM . "
             JOIN institutes i ON i.id = a.institute_id
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             JOIN shifts s ON s.id = g.shift_id
             LEFT JOIN student_qualifications eq ON eq.id = a.eligibility_qualification_id AND eq.institute_id = a.institute_id
             LEFT JOIN users verifier ON verifier.id = a.eligibility_verified_by
             WHERE a.institute_id = ? AND a.id = ?"
        );
        $stmt->execute([$instituteId, $admissionId]);
        $row = $stmt->fetch();
        if (!$row) ApiResponse::error('ADMISSION_NOT_FOUND', 'Admission was not found.', 404);
        // Aadhaar is shown masked; the full number needs the Principal's review permission (aadhaar endpoint, audited).
        $row['uid_masked'] = AadhaarVault::mask($row['uid_last4']);
        $qualifications = $this->db->prepare(
            'SELECT qualification_level, qualification_name, subject_basis, vocational_subject, vocational_sector, equivalence_basis,
                    board_university, institution_name, roll_code, roll_number, certificate_number, passing_year, result_type, grade, total_marks, obtained_marks, cgpa, subject_marks, mathematics_passed, science_passed,
                    CASE WHEN total_marks > 0 THEN ROUND(obtained_marks * 100 / total_marks, 2) END AS percentage
             FROM student_qualifications WHERE institute_id = ? AND student_id = ? AND removed_at IS NULL ORDER BY passing_year, id'
        );
        $qualifications->execute([$instituteId, $row['student_id']]);
        $row['qualifications'] = array_map(static function (array $record): array {
            $record['subject_marks'] = $record['subject_marks'] === null ? [] : json_decode($record['subject_marks'], true, 4, JSON_THROW_ON_ERROR);
            return $record;
        }, $qualifications->fetchAll());
        $changes = $this->db->prepare(
            'SELECT h.created_at, h.action, h.qualification_level, h.before_values, h.after_values, u.username AS changed_by
             FROM student_qualification_history h LEFT JOIN users u ON u.id = h.actor_user_id
             WHERE h.institute_id = ? AND h.student_id = ? ORDER BY h.id'
        );
        $changes->execute([$instituteId, $row['student_id']]);
        $row['qualification_changes'] = $changes->fetchAll();
        $row['pending_details'] = self::pendingDetailLabels($row);
        $row['pending_details_count'] = count($row['pending_details']);
        ApiResponse::json(['data' => $row]);
    }

    public function enrollments(array $session, int $instituteId): never
    {
        // Trainee names, mobiles, PRN/SRN and fee status: only for staff of a screen that works with trainees,
        // not for every user who can view the institute profile.
        $this->authorizeInstituteAny($session, $instituteId, ['admission.view', 'examination.view', 'fees.view']);
        $this->respondList(
            "SELECT e.id, e.admission_id, e.student_id, st.full_name, st.mobile_number,
                    e.status, e.enrolled_at, e.confirmed_at, e.confirmed_by,
                    confirmed_user.username AS confirmed_by_username,
                    e.ended_at, e.ended_reason,
                    ended_user.username AS ended_by,
                    a.state_registration_number, a.prn, a.portal_status, a.portal_return_stage,
                    b.id AS batch_id, b.batch_code, acs.session_year AS year_code, t.trade_name, t.duration_months,
                    t.entry_subject_rule, a.admitted_on, u.cts_trade_id, u.unit_number, s.shift_name,
                    f.id AS fee_account_id, COALESCE(f.account_status, 'PENDING_STRUCTURE') AS fee_account_status,
                    COALESCE((SELECT SUM(l.debit_amount) - SUM(l.credit_amount) FROM student_fee_ledger_entries l
                              WHERE l.institute_id = f.institute_id AND l.student_fee_account_id = f.id), 0) AS fee_balance",
            "FROM enrollments e
             JOIN students st ON st.id = e.student_id AND st.institute_id = e.institute_id
             JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
             JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
             JOIN academic_intakes ai ON ai.id = b.academic_intake_id
             JOIN academic_sessions acs ON acs.id = ai.academic_session_id
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             JOIN shifts s ON s.id = g.shift_id
             LEFT JOIN users confirmed_user ON confirmed_user.id = e.confirmed_by
             LEFT JOIN users ended_user ON ended_user.id = e.ended_by
             LEFT JOIN student_fee_accounts f ON f.institute_id = e.institute_id AND f.enrollment_id = e.id",
            'e.institute_id = ?', [$instituteId], 'e.enrolled_at DESC, e.id DESC',
            ['st.full_name', 'st.mobile_number', 'a.state_registration_number', 'a.prn', 'b.batch_code', 't.trade_name', 'e.status', 'CAST(e.id AS CHAR)'],
            ['status' => 'e.status', 'fee_account' => "COALESCE(f.account_status, 'PENDING_STRUCTURE')"],
            null,
            true,
        );
    }

    public function enrollmentStatus(array $session, int $instituteId, int $enrollmentId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.review');
        $body = $this->validatedBody();
        $status = $body['status'] ?? '';
        $reason = trim((string) ($body['ended_reason'] ?? ''));
        if (!in_array($status, ['COMPLETED','WITHDRAWN','CANCELLED'], true)
            || $reason === '' || strlen($reason) > 255) {
            ApiResponse::error('VALIDATION_FAILED', 'Choose a final enrollment status and give a reason.', 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $query = $pdo->prepare(
                "SELECT e.status, e.admission_id, t.duration_months, t.unit_strength AS seat_capacity, a.batch_id, ai.admission_end_date
                 FROM enrollments e
                 JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
                 JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
                 JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
                 JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
                 JOIN cts_trades t ON t.id = u.cts_trade_id
                 JOIN academic_intakes ai ON ai.id = b.academic_intake_id
                 WHERE e.id = ? AND e.institute_id = ? FOR UPDATE"
            );
            $query->execute([$enrollmentId, $instituteId]);
            $enrollment = $query->fetch();
            if (!$enrollment) {
                $pdo->rollBack();
                ApiResponse::error('ENROLLMENT_NOT_FOUND', 'Enrollment was not found in this institute.', 404);
            }
            if (!in_array($enrollment['status'], ['PROVISIONAL', 'ACTIVE'], true)) {
                $pdo->rollBack();
                ApiResponse::error('ENROLLMENT_ALREADY_ENDED', 'Only a provisional or active enrollment can be completed, withdrawn or cancelled.', 409);
            }

            if ($status === 'COMPLETED') {
                if ($enrollment['status'] === 'PROVISIONAL') {
                    $pdo->rollBack();
                    ApiResponse::error('ENROLLMENT_NOT_CONFIRMED',
                        'SIDH verification and the official PRN are required before this provisional enrollment can be completed.', 409);
                }
                $requiredYears = (int) $enrollment['duration_months'] > 12 ? 2 : 1;
                $latest = $pdo->prepare(
                    'SELECT a.course_year, a.result_status
                     FROM student_exam_attempts a
                     WHERE a.institute_id = ? AND a.enrollment_id = ? AND a.course_year <= ?
                       AND a.attempt_number = (
                           SELECT MAX(previous.attempt_number) FROM student_exam_attempts previous
                           WHERE previous.institute_id = a.institute_id
                             AND previous.enrollment_id = a.enrollment_id
                             AND previous.course_year = a.course_year
                       )'
                );
                $latest->execute([$instituteId, $enrollmentId, $requiredYears]);
                $results = $latest->fetchAll();
                $passedYears = array_filter($results, static fn(array $row): bool => $row['result_status'] === 'PASS');
                if (count($results) !== $requiredYears || count($passedYears) !== $requiredYears) {
                    $pdo->rollBack();
                    ApiResponse::error('COURSE_RESULTS_INCOMPLETE', 'Completion requires a passing latest result for every required Course Year.', 409);
                }
            }

            $released = in_array($status, AdmissionChecks::ENDED_WITHOUT_COMPLETION, true) && DateValue::todayIst() <= $enrollment['admission_end_date'];
            $update = $pdo->prepare(
                "UPDATE enrollments SET status = ?, ended_at = UTC_TIMESTAMP(), ended_by = ?, ended_reason = ?, seat_released = ?
                 WHERE id = ? AND institute_id = ? AND status = ?"
            );
            $update->execute([$status, $session['user_id'], $reason, (int) $released, $enrollmentId, $instituteId, $enrollment['status']]);
            if ($update->rowCount() !== 1) {
                $pdo->rollBack();
                ApiResponse::error('ENROLLMENT_TRANSITION_CONFLICT', 'Enrollment changed before this status was saved.', 409);
            }
            if (in_array($status, AdmissionChecks::ENDED_WITHOUT_COMPLETION, true)) {
                // The candidate has left this admission, so a later re-admission may use the same ITICAT roll.
                $pdo->prepare('UPDATE admissions SET iticat_roll_released = TRUE WHERE institute_id = ? AND id = ?')
                    ->execute([$instituteId, (int) $enrollment['admission_id']]);
            }
            if ($status === 'COMPLETED') {
                // Certificate step: a completed enrollment gets its NOT_ISSUED CTS certificate record.
                $pdo->prepare(
                    "INSERT IGNORE INTO student_certificates (institute_id, enrollment_id, issue_status, recorded_by)
                     VALUES (?, ?, 'NOT_ISSUED', ?)"
                )->execute([$instituteId, $enrollmentId, $session['user_id']]);
            }
            $this->audit((int) $session['user_id'], null, $instituteId, 'ENROLLMENT_' . $status, 'SUCCESS');
            $seat = null;
            if (in_array($status, AdmissionChecks::ENDED_WITHOUT_COMPLETION, true)) {
                $this->audit((int) $session['user_id'], null, $instituteId, $released ? 'SEAT_RELEASED' : 'SEAT_KEPT_OCCUPIED', 'SUCCESS');
                $seat = [
                    'released' => $released,
                    'admission_end_date' => $enrollment['admission_end_date'],
                    'vacant' => max(0, (int) $enrollment['seat_capacity'] - $this->checks->occupiedSeatCount($instituteId, (int) $enrollment['batch_id'])),
                    'capacity' => (int) $enrollment['seat_capacity'],
                ];
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        // Ending an enrollment never closes or refunds its fee account; dues and any credit are settled in Fees.
        $account = $pdo->prepare(
            "SELECT f.id, f.account_status,
                    COALESCE((SELECT SUM(l.debit_amount) - SUM(l.credit_amount) FROM student_fee_ledger_entries l
                              WHERE l.institute_id = f.institute_id AND l.student_fee_account_id = f.id), 0) AS balance
             FROM student_fee_accounts f WHERE f.institute_id = ? AND f.enrollment_id = ?"
        );
        $account->execute([$instituteId, $enrollmentId]);
        $fee = $account->fetch() ?: null;
        $message = "Enrollment {$status}.";
        if ($seat !== null) {
            $closing = AdmissionChecks::displayDate($seat['admission_end_date']);
            $message .= $seat['released']
                ? " Seat freed: admissions are open until {$closing}; {$seat['vacant']} of {$seat['capacity']} seats vacant."
                : " Seat stays occupied: admissions closed on {$closing}.";
        }
        if ($fee && $fee['account_status'] === 'OPEN') {
            $message .= " Fee account #{$fee['id']} stays open with balance Rs. {$fee['balance']}; settle dues or refund any credit in Fees.";
        }
        ApiResponse::json(['ok' => true, 'status' => $status, 'fee_account' => $fee ? [
            'id' => (int) $fee['id'], 'account_status' => $fee['account_status'], 'balance' => $fee['balance'],
        ] : null, 'seat' => $seat, 'message' => $message]);
    }

    public function updateAdmissionPortalStatus(array $session, int $instituteId, int $admissionId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.portal');
        $body = $this->validatedBody();
        ApiValidator::requireValid($body, [
            'portal_status' => ['required' => true, 'values' => ['SENT_BACK', 'DET_UPLOADED', 'SIDH_VERIFIED']],
            'portal_reference' => ['required' => true, 'max' => 191],
            'prn' => ['required' => ($body['portal_status'] ?? null) === 'SIDH_VERIFIED', 'max' => 30],
            'state_registration_number' => ['max' => 30],
        ]);
        $status = $body['portal_status'];
        $returnStageValue = $body['portal_return_stage'] ?? null;
        if ($returnStageValue !== null && !in_array($returnStageValue, ['DET', 'SIDH'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Returned records must say whether DET or SIDH sent them back.', 422,
                ['fields' => ['portal_return_stage' => 'Choose DET or SIDH.']]);
        }
        if ($status === 'SENT_BACK' && $returnStageValue === null) {
            ApiResponse::error('RETURN_STAGE_REQUIRED', 'Choose whether DET or SIDH sent the record back.', 422,
                ['fields' => ['portal_return_stage' => 'Choose DET or SIDH.']]);
        }
        $returnStage = $status === 'SENT_BACK' ? $returnStageValue : null;
        $reference = trim($body['portal_reference']);
        $prn = $status === 'SIDH_VERIFIED' ? trim($body['prn']) : null;
        // The state portal issues the State Registration Number when the admission is uploaded (DET_UPLOADED).
        $srnValue = $body['state_registration_number'] ?? null;
        $srn = is_string($srnValue) && trim($srnValue) !== '' ? strtoupper(trim($srnValue)) : null;
        if ($srn !== null && preg_match('/^[A-Z0-9]{1,30}$/D', $srn) !== 1) {
            ApiResponse::error('VALIDATION_FAILED', 'State Registration Number uses only letters and digits, up to 30 characters.', 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare('SELECT a.admission_status, a.portal_status, a.verification_status, a.prn, a.state_registration_number, a.admission_source, a.admission_undertaking, a.anti_ragging_undertaking, a.declaration_accepted, st.email,
                    st.uid_last4, st.aadhaar_not_available, st.nationality, st.state_reservation_category, st.economically_weaker_section, st.bihar_domicile,
                    st.perm_address_line, st.perm_village_city, st.perm_post_office, st.perm_police_station, st.perm_district, st.perm_state, st.perm_pin_code,
                    st.has_disability, st.pwd_category, st.pwd_percentage, st.udid_number,
                    a.bc_ebc_certificate_number, a.bc_ebc_certificate_issue_date, a.caste_certificate_authority,
                    a.ews_certificate_number, a.ews_certificate_issue_date, a.ews_certificate_authority,
                    a.residential_certificate_number, a.residential_certificate_issue_date, a.residential_certificate_authority,
                    a.other_quota, a.other_quota_detail, a.previous_iti_training, a.previous_iti_name, a.previous_iti_trade, a.previous_iti_session,
                    a.previous_iti_enrolment_number, a.iticat_roll_number, a.allotment_letter_number, a.allotment_round,
                    (SELECT e.status FROM enrollments e WHERE e.institute_id = a.institute_id AND e.admission_id = a.id) AS enrollment_status,
                    (SELECT q.result_type FROM student_qualifications q WHERE q.id = a.eligibility_qualification_id) AS eligibility_result_type
                FROM admissions a JOIN students st ON st.id = a.student_id AND st.institute_id = a.institute_id WHERE a.institute_id = ? AND a.id = ? FOR UPDATE');
            $lock->execute([$instituteId, $admissionId]);
            $admission = $lock->fetch();
            if (!$admission) {
                ApiResponse::error('ADMISSION_NOT_FOUND', 'Admission was not found in this institute.', 404);
            }
            $decision = AdmissionPortalPolicy::decide($admission, [
                'portal_status' => $status,
                'prn' => $prn,
                'state_registration_number' => $srn,
                'return_stage' => $returnStage,
            ]);
            if (!$decision['ok']) {
                $pdo->rollBack();
                ApiResponse::error($decision['code'], $decision['message'], $decision['status'],
                    $decision['fields'] === [] ? [] : ['fields' => $decision['fields']]);
            }
            // The application cannot be edited after the DET / SIDH upload, so every awaited detail is completed first.
            if (in_array($status, AdmissionPortalPolicy::REQUIRES_UNDERTAKINGS, true)) {
                $pending = self::pendingDetailLabels($admission);
                if ($pending !== []) {
                    $pdo->rollBack();
                    $text = 'Complete these details (edit the application) before the DET / SIDH upload: ' . implode(', ', $pending) . '.';
                    ApiResponse::error('DETAILS_PENDING', $text, 422, ['fields' => ['portal_status' => $text]]);
                }
            }
            $verification = $decision['verification_status'];
            $prn = $decision['prn'];
            $srn = $decision['state_registration_number'];
            $returnStage = $decision['return_stage'];
            if ($status === 'SIDH_VERIFIED') {
                // The official PRN is the only event that confirms a provisional enrollment. Lock the row
                // so a concurrent withdrawal cannot leave an ended enrollment claiming to be confirmed.
                $enrollment = $pdo->prepare(
                    'SELECT id, status FROM enrollments WHERE institute_id = ? AND admission_id = ? FOR UPDATE'
                );
                $enrollment->execute([$instituteId, $admissionId]);
                $currentEnrollment = $enrollment->fetch();
                if ($currentEnrollment && $currentEnrollment['status'] === 'PROVISIONAL') {
                    $confirm = $pdo->prepare(
                        "UPDATE enrollments SET status = 'ACTIVE', confirmed_at = UTC_TIMESTAMP(), confirmed_by = ?
                         WHERE institute_id = ? AND admission_id = ? AND status = 'PROVISIONAL'"
                    );
                    $confirm->execute([(int) $session['user_id'], $instituteId, $admissionId]);
                }
            }
            $save = $pdo->prepare(
                'UPDATE admissions SET portal_status = ?, portal_reference = ?, portal_updated_at = UTC_TIMESTAMP(),
                        portal_updated_by = ?, portal_return_stage = ?, verification_status = ?, prn = ?, state_registration_number = ?
                 WHERE institute_id = ? AND id = ?'
            );
            $save->execute([$status, $reference, $session['user_id'], $returnStage, $verification, $prn, $srn, $instituteId, $admissionId]);
            $history = $pdo->prepare(
                "INSERT INTO admission_portal_history
                 (institute_id, admission_id, event_type, portal_status, return_stage, portal_reference, prn, recorded_by)
                 VALUES (?, ?, 'OBSERVED', ?, ?, ?, ?, ?)"
            );
            $history->execute([$instituteId, $admissionId, $status, $returnStage, $reference, $prn, $session['user_id']]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'ADMISSION_PORTAL_' . $status, 'SUCCESS');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($error instanceof PDOException && (string) $error->getCode() === '23000' && str_contains($error->getMessage(), 'uq_admission_srn')) {
                ApiResponse::error('SRN_IN_USE', 'This State Registration Number is already recorded on another admission.', 409);
            }
            if ($error instanceof PDOException && (string) $error->getCode() === '23000') {
                ApiResponse::error('PRN_CONFLICT', 'This PRN is already recorded on an admission.', 409);
            }
            throw $error;
        }
        ApiResponse::json(['ok' => true, 'portal_status' => $status, 'portal_return_stage' => $returnStage, 'prn' => $prn]);
    }

    public function admissionDecision(array $session, int $instituteId, int $admissionId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.review');
        $body = $this->validatedBody();
        $decision = $body['decision'] ?? '';
        $noteValue = $body['decision_note'] ?? null;
        if (!is_string($decision) || ($noteValue !== null && !is_string($noteValue))) {
            ApiResponse::error('VALIDATION_FAILED', 'Admission decision details are invalid.', 422);
        }
        $note = $noteValue === null ? null : trim($noteValue);
        if (!in_array($decision, ['CORRECTION_REQUIRED','APPROVED','REJECTED','WITHDRAWN','CANCELLED'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Choose a valid admission decision.', 422,
                ['fields' => ['admission_status' => 'Choose a valid decision.']]);
        }
        $noteLength = Text::length($note ?? '');
        if ($noteLength === false || $noteLength > 500) {
            ApiResponse::error('VALIDATION_FAILED', 'The decision note must be 500 characters or fewer.', 422,
                ['fields' => ['decision_note' => 'Use 500 characters or fewer.']]);
        }
        if ($decision !== 'APPROVED' && ($note === null || $note === '')) {
            ApiResponse::error('VALIDATION_FAILED', 'Give the reason for a correction, rejection, withdrawal or cancellation.', 422,
                ['fields' => ['decision_note' => 'Describe the correction required, or give the reason for this decision.']]);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        $feeAccount = null;
        try {
            $query = $pdo->prepare(
                "SELECT a.admission_status, a.verification_status, a.student_id, a.batch_id, a.admitted_on, a.iticat_roll_number,
                        a.portal_status, a.prn, a.admission_undertaking, a.anti_ragging_undertaking, a.admission_source, a.declaration_accepted, a.medical_fitness_certified, s.date_of_birth, s.state_reservation_category,
                        s.highest_qualification, q.qualification_level, q.subject_basis, q.result_type, q.mathematics_passed, q.science_passed
                 FROM admissions a JOIN students s ON s.id = a.student_id AND s.institute_id = a.institute_id
                 LEFT JOIN student_qualifications q ON q.id = a.eligibility_qualification_id AND q.institute_id = a.institute_id
                 WHERE a.id = ? AND a.institute_id = ? FOR UPDATE"
            );
            $query->execute([$admissionId, $instituteId]);
            $admission = $query->fetch();
            if (!$admission) {
                $pdo->rollBack();
                ApiResponse::error('ADMISSION_NOT_FOUND', 'Admission was not found in this institute.', 404);
            }
            $canDecideFromCurrent = $admission['admission_status'] === 'PENDING'
                || ($admission['admission_status'] === 'CORRECTION_REQUIRED'
                    && (in_array($decision, ['WITHDRAWN','CANCELLED'], true)
                        || ($decision === 'APPROVED' && $admission['portal_status'] === 'SIDH_VERIFIED')));
            if (!$canDecideFromCurrent) {
                $pdo->rollBack();
                ApiResponse::error('INVALID_ADMISSION_TRANSITION', 'This admission cannot receive the requested decision from its current status.', 409);
            }
            if ($decision === 'CORRECTION_REQUIRED'
                && (!empty($admission['prn']) || in_array($admission['portal_status'], ['DET_UPLOADED', 'SIDH_VERIFIED'], true))) {
                $pdo->rollBack();
                ApiResponse::error('OFFICIAL_ADMISSION_LOCKED', 'Resolve corrections in Bihar DET or SIDH before editing the local admission.', 409);
            }
            $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
            if ($decision === 'APPROVED') {
                // Approval checks the admission's legal eligibility (date, age, trade qualification, result,
                // seat and equivalence verification) only. Optional details, certificates, undertakings and the
                // declaration may still be awaited and can be completed until DET upload.
                $batchId = (int) $admission['batch_id'];
                $batch = $this->checks->lockAdmissionBatch($instituteId, $batchId);
                AdmissionEligibility::requireAdmissionDate($batch, $admission['admitted_on'], $today);
                AdmissionEligibility::requireSessionEligibility((int) $batch['dgt_session'], $batch['dgt_session_code'], $admission['date_of_birth'], $batch['training_start_date'], $batch['dgt_session_code']);
                AdmissionEligibility::requireTradeEntry($batch, $admission, $admission['qualification_level'] === null ? null : $admission);
                // "Appearing": the trade needs the examination passed, so its result comes first.
                if ($admission['result_type'] === 'APPEARING') {
                    $pdo->rollBack();
                    ApiResponse::error('RESULT_AWAITED', 'The result of the qualification used for trade eligibility is awaited. Record the result (edit the application) before approving it.', 422);
                }
                // Re-check the counselling roll inside the approval lock; the generated active-roll key
                // also guards concurrent insert/update paths at the database level.
                $this->checks->requireFreeIticatRoll($instituteId, $admission['iticat_roll_number'], $admissionId);
                // The batch lock ensures concurrent approvals share the same seat limit.
                $this->checks->requireVacantSeat($instituteId, $batchId, $batch);
                // A same-sector vocational subject or an equivalent qualification is accepted only after the Principal
                // has checked it against the original certificate (and, for equivalence, the official order).
                $verifyEligibility = AdmissionEligibility::eligibilityNeedsVerification($admission, (string) $batch['entry_subject_rule']);
                if ($verifyEligibility && ($body['eligibility_verified'] ?? null) !== true) {
                    $pdo->rollBack();
                    ApiResponse::error('ELIGIBILITY_VERIFICATION_REQUIRED', 'Confirm that the vocational subject or equivalent qualification was checked against the original certificate.', 422,
                        ['fields' => ['eligibility_verified' => 'Confirm the certificate check before approving.']]);
                }
                $update = $pdo->prepare(
                    "UPDATE admissions SET admission_status = 'APPROVED', decision_on = ?, decision_note = ?,
                        eligibility_verified_by = ?, eligibility_verified_on = ? WHERE id = ? AND institute_id = ?"
                );
                $update->execute([$today, $note, $verifyEligibility ? $session['user_id'] : null, $verifyEligibility ? $today : null, $admissionId, $instituteId]);
                $enrollment = $pdo->prepare(
                    "INSERT INTO enrollments (institute_id, admission_id, student_id, status, enrolled_at, created_by)
                     VALUES (?, ?, ?, 'PROVISIONAL', UTC_TIMESTAMP(), ?)"
                );
                $enrollment->execute([$instituteId, $admissionId, $admission['student_id'], $session['user_id']]);
                $enrollmentId = (int) $pdo->lastInsertId();
                // Fees step: open the trainee's fee account from the trade's active fee structure.
                // Without an active structure the account can still be opened later from Fees.
                $structureId = FeeApi::structureForEnrollment($pdo, $instituteId, $enrollmentId);
                $feeAccount = $structureId === null
                    ? ['status' => 'PENDING_STRUCTURE', 'enrollment_id' => $enrollmentId,
                       'message' => 'Fee account pending: no activated fee structure of this trade was in force on the admission date. Add one effective on or before that date in Fees, then open the account.']
                    : ['status' => 'OPENED', 'enrollment_id' => $enrollmentId,
                       'id' => FeeApi::postFeeAccount($pdo, $instituteId, $enrollmentId, $structureId, (int) $session['user_id'])];
                if ($structureId === null) {
                    $this->audit((int) $session['user_id'], null, $instituteId, 'FEE_ACCOUNT_PENDING_STRUCTURE', 'SUCCESS');
                }
            } else {
                $verificationStatus = $decision === 'REJECTED' ? 'INELIGIBLE' : $admission['verification_status'];
                $update = $pdo->prepare(
                    'UPDATE admissions SET admission_status = ?, verification_status = ?, decision_on = ?, decision_note = ?
                     WHERE id = ? AND institute_id = ?'
                );
                $update->execute([$decision, $verificationStatus, $today, $note, $admissionId, $instituteId]);
            }
            $history = $pdo->prepare(
                'INSERT INTO admission_review_history (admission_id, from_status, to_status, decision_note, actor_user_id)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $history->execute([$admissionId, $admission['admission_status'], $decision, $note, $session['user_id']]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'ADMISSION_' . $decision, 'SUCCESS');
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') {
                if (str_contains($error->getMessage(), 'uq_admission_active_iticat_roll')) {
                    $text = 'This ITICAT roll number is already on another admission of this institute.';
                    ApiResponse::error('ITICAT_ROLL_IN_USE', $text, 409, ['fields' => ['iticat_roll_number' => $text]]);
                }
                if ($decision === 'APPROVED') {
                    ApiResponse::error('ENROLLMENT_EXISTS', 'This student already has an active enrollment or the admission has already been enrolled.', 409);
                }
                ApiResponse::error('ADMISSION_CONFLICT', 'The admission review conflicts with existing data.', 409);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        $message = match ($feeAccount['status'] ?? null) {
            'OPENED' => "Admission approved. Provisional enrollment #{$feeAccount['enrollment_id']} created and fee account #{$feeAccount['id']} opened. SIDH verification and PRN are still required to confirm enrollment.",
            'PENDING_STRUCTURE' => "Admission approved. Provisional enrollment #{$feeAccount['enrollment_id']} created. Fee account pending: fee structure required for this trade. SIDH verification and PRN are still required.",
            default => null,
        };
        ApiResponse::json(['ok' => true, 'admission_status' => $decision]
            + ($feeAccount === null ? [] : ['fee_account' => $feeAccount, 'message' => $message]));
    }

    public function admissionReviewHistory(array $session, int $instituteId, int $admissionId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'admission.view');
        $pdo = $this->db;
        $exists = $pdo->prepare('SELECT id FROM admissions WHERE id = ? AND institute_id = ?');
        $exists->execute([$admissionId, $instituteId]);
        if (!$exists->fetchColumn()) {
            ApiResponse::error('ADMISSION_NOT_FOUND', 'Admission was not found in this institute.', 404);
        }
        $stmt = $pdo->prepare(
            'SELECT h.id, h.from_status, h.to_status, h.decision_note, h.occurred_at,
                    u.username AS actor_name
             FROM admission_review_history h
             JOIN admissions a ON a.id = h.admission_id
             JOIN users u ON u.id = h.actor_user_id
             WHERE h.admission_id = ? AND a.institute_id = ?
             ORDER BY h.occurred_at, h.id'
        );
        $stmt->execute([$admissionId, $instituteId]);
        $portal = $pdo->prepare(
            'SELECT h.id, h.event_type, h.portal_status, h.return_stage, h.portal_reference, h.prn,
                    h.recorded_at, COALESCE(u.username, \'System sync\') AS actor_name
             FROM admission_portal_history h
             JOIN admissions a ON a.id = h.admission_id AND a.institute_id = h.institute_id
             LEFT JOIN users u ON u.id = h.recorded_by
             WHERE h.admission_id = ? AND h.institute_id = ?
             ORDER BY h.recorded_at, h.id'
        );
        $portal->execute([$admissionId, $instituteId]);
        ApiResponse::json(['data' => [
            'review_history' => $stmt->fetchAll(),
            'portal_history' => $portal->fetchAll(),
        ]]);
    }

    public function batchCourseYears(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->prepare(
            "SELECT cy.id, cy.batch_id, b.batch_code, cy.course_year, cy.academic_intake_id,
                    calendar_session.session_year AS training_session_year,
                    calendar_session.session_code AS training_session_code,
                    calendar.training_pattern AS calendar_training_pattern,
                    t.trade_name, t.duration_months, u.unit_number, s.shift_name,
                    acs.session_year AS dgt_session, acs.session_code AS dgt_session_code, ai.training_pattern,
                    CASE ai.training_pattern WHEN 'REGULAR' THEN 'One & Two Year Trades' WHEN 'BATCH_I' THEN 'Six Months — Batch-I' WHEN 'BATCH_II' THEN 'Six Months — Batch-II' END AS training_pattern_label,
                    cy.planning_status,
                    cy.training_start_date, cy.expected_end_date
             FROM batch_course_years cy
             LEFT JOIN academic_intakes calendar ON calendar.id=cy.academic_intake_id
             LEFT JOIN academic_sessions calendar_session ON calendar_session.id=calendar.academic_session_id
             JOIN batches b ON b.id = cy.batch_id AND b.institute_id = cy.institute_id
             JOIN academic_intakes ai ON ai.id = b.academic_intake_id
             JOIN academic_sessions acs ON acs.id = ai.academic_session_id
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             JOIN shifts s ON s.id = g.shift_id
             WHERE cy.institute_id = ? ORDER BY b.batch_code, cy.course_year"
        );
        $stmt->execute([$instituteId]);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function updateBatchCourseYearDates(array $session, int $instituteId, int $courseYearId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'batch.manage');
        $body = $this->validatedBody();
        $start = $body['training_start_date'] ?? null;
        $end = $body['expected_end_date'] ?? null;
        $status = $body['planning_status'] ?? null;
        $reason = trim((string) ($body['change_reason'] ?? ''));
        if (($start !== null && !DateValue::isValid($start)) || ($end !== null && !DateValue::isValid($end))
            || (($start === null) !== ($end === null)) || ($start !== null && $end < $start)
            || ($status !== null && !in_array($status, ['PLANNED','CONFIRMED','COMPLETED'], true))
            || $reason === '' || strlen($reason) > 255) {
            ApiResponse::error('VALIDATION_FAILED', 'New training dates and a change reason are required.', 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $findBatch = $pdo->prepare('SELECT batch_id FROM batch_course_years WHERE id=? AND institute_id=?');
            $findBatch->execute([$courseYearId,$instituteId]);
            $batchId = $findBatch->fetchColumn();
            if ($batchId !== false) {
                $lock = $pdo->prepare('SELECT id FROM batches WHERE id=? AND institute_id=? FOR UPDATE');
                $lock->execute([$batchId,$instituteId]);
            }
            $query = $pdo->prepare(
                'SELECT id, institute_id, batch_id, course_year, academic_intake_id, training_start_date, expected_end_date, planning_status
                 FROM batch_course_years WHERE id = ? AND institute_id = ? FOR UPDATE'
            );
            $query->execute([$courseYearId, $instituteId]);
            $current = $query->fetch();
            if (!$current) {
                $pdo->rollBack();
                ApiResponse::error('COURSE_YEAR_NOT_FOUND', 'Course Year was not found in this institute.', 404);
            }
            $newStatus = $status ?? $current['planning_status'];
            if (array_key_exists('academic_intake_id', $body)
                && (string)$body['academic_intake_id'] !== (string)$current['academic_intake_id']) {
                throw new CourseYearPlanException('COURSE_YEAR_INTAKE_MISMATCH', 'The training calendar is assigned from the original batch and course year; it cannot be replaced in the dates form.');
            }
            $after = array_replace($current, ['training_start_date'=>$start,'expected_end_date'=>$end,'planning_status'=>$newStatus]);
            CourseYearIntake::validateBatch($pdo, $instituteId, (int)$current['batch_id'], $after);
            if ($start === null && $newStatus !== 'PLANNED') {
                $pdo->rollBack();
                ApiResponse::error('COURSE_YEAR_DATES_REQUIRED', 'Confirmed and completed Course Years need training dates.', 422);
            }
            if ($start === $current['training_start_date'] && $end === $current['expected_end_date']
                && $newStatus === $current['planning_status']) {
                $pdo->commit();
                ApiResponse::json(['ok' => true, 'no_change' => true]);
            }
            $datesChanged = $start !== $current['training_start_date'] || $end !== $current['expected_end_date'];
            if ($datesChanged) {
                // Lock enrollments, as exam recording and certificate issue do, before validating history.
                $enrollments = $pdo->prepare('SELECT e.id FROM enrollments e JOIN admissions a ON a.id=e.admission_id AND a.institute_id=e.institute_id WHERE a.batch_id=? AND e.institute_id=? FOR UPDATE');
                $enrollments->execute([$current['batch_id'],$instituteId]);
                $enrollments->fetchAll();
                $issued = $pdo->prepare("SELECT c.id FROM student_certificates c JOIN enrollments e ON e.id=c.enrollment_id AND e.institute_id=c.institute_id JOIN admissions a ON a.id=e.admission_id AND a.institute_id=e.institute_id WHERE a.batch_id=? AND c.institute_id=? AND c.issue_status='ISSUED' LIMIT 1 FOR UPDATE");
                $issued->execute([$current['batch_id'],$instituteId]);
                if ($issued->fetchColumn()) ApiResponse::error('COURSE_YEAR_FINALIZED','Training dates are locked after certificate issue.',409);
                $exams = $pdo->prepare('SELECT x.exam_date FROM student_exam_attempts x JOIN enrollments e ON e.id=x.enrollment_id AND e.institute_id=x.institute_id JOIN admissions a ON a.id=e.admission_id AND a.institute_id=e.institute_id WHERE a.batch_id=? AND x.institute_id=? AND x.course_year=? FOR UPDATE');
                $exams->execute([$current['batch_id'],$instituteId,$current['course_year']]);
                foreach ($exams->fetchAll(PDO::FETCH_COLUMN) as $examDate) {
                    if ($end === null || $examDate <= $end) ApiResponse::error('COURSE_YEAR_EXAM_CONFLICT','Training must end before every recorded exam.',409);
                }
            }
            CourseYearIntake::recordHistory($pdo, $current, $after, 'MANUAL', $reason, (int)$session['user_id']);
            $update = $pdo->prepare(
                'UPDATE batch_course_years SET training_start_date = ?, expected_end_date = ?, planning_status = ?
                 WHERE id = ? AND institute_id = ?'
            );
            $update->execute([$start, $end, $newStatus, $courseYearId, $instituteId]);
            $this->checks->requireFreeItsu($instituteId, (int)$current['batch_id']);
            $pdo->commit();
        } catch (CourseYearPlanException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            ApiResponse::error($error->errorCode, $error->getMessage(), 422);
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['ok' => true]);
    }

    public function batchCourseYearDateHistory(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->prepare(
            'SELECT h.id, b.batch_code, cy.course_year, h.previous_training_start_date,
                    h.previous_expected_end_date, h.new_training_start_date, h.new_expected_end_date,
                    h.previous_planning_status, h.new_planning_status,
                    h.previous_academic_intake_id, h.new_academic_intake_id, h.change_source,
                    CONCAT(previous_session.session_year, CHAR(32), previous_intake.training_pattern) AS previous_training_calendar,
                    CONCAT(new_session.session_year, CHAR(32), new_intake.training_pattern) AS new_training_calendar,
                    h.change_reason, COALESCE(u.username, \'Trusted operator\') AS changed_by, h.changed_at
             FROM batch_course_year_date_history h
             JOIN batch_course_years cy ON cy.id = h.batch_course_year_id AND cy.institute_id = h.institute_id
             JOIN batches b ON b.id = cy.batch_id AND b.institute_id = cy.institute_id
             LEFT JOIN users u ON u.id = h.changed_by
             LEFT JOIN academic_intakes previous_intake ON previous_intake.id=h.previous_academic_intake_id
             LEFT JOIN academic_sessions previous_session ON previous_session.id=previous_intake.academic_session_id
             LEFT JOIN academic_intakes new_intake ON new_intake.id=h.new_academic_intake_id
             LEFT JOIN academic_sessions new_session ON new_session.id=new_intake.academic_session_id
             WHERE h.institute_id = ? ORDER BY h.changed_at DESC, h.id DESC'
        );
        $stmt->execute([$instituteId]);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    /** Adds the trainee's email when the application was saved without it (needed before the DET / SIDH upload). */
    public function recordAdmissionEmail(array $session, int $instituteId, int $admissionId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');
        $value = $this->validatedBody()['email'] ?? null;
        $email = is_string($value) ? strtolower(trim($value)) : '';
        $length = Text::length($email);
        if ($email === '' || $length === false || $length > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            ApiResponse::error('VALIDATION_FAILED', 'Enter a valid email address.', 422, ['fields' => ['email' => 'Enter a valid email address.']]);
        }
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $row = $pdo->prepare('SELECT a.student_id, a.admission_status, st.email FROM admissions a
                JOIN students st ON st.id = a.student_id AND st.institute_id = a.institute_id WHERE a.institute_id = ? AND a.id = ? FOR UPDATE');
            $row->execute([$instituteId, $admissionId]);
            $admission = $row->fetch();
            if (!$admission) {
                $pdo->rollBack();
                ApiResponse::error('ADMISSION_NOT_FOUND', 'Admission was not found in this institute.', 404);
            }
            if ($admission['email'] !== null || !in_array($admission['admission_status'], ['PENDING', 'CORRECTION_REQUIRED', 'APPROVED'], true)) {
                $pdo->rollBack();
                ApiResponse::error('EMAIL_ALREADY_RECORDED', 'An email is already recorded, or this admission has ended. Change a recorded email through Edit application.', 409);
            }
            $pdo->prepare('UPDATE students SET email = ? WHERE id = ? AND institute_id = ?')->execute([$email, $admission['student_id'], $instituteId]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'ADMISSION_EMAIL_RECORDED', 'SUCCESS');
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') AdmissionChecks::duplicateError($error);
            throw $error;
        }
        ApiResponse::json(['ok' => true]);
    }

    /** The full Aadhaar number: Principal only (admission review permission), and every view is audited. */
    public function admissionAadhaar(array $session, int $instituteId, int $admissionId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'admission.review');
        $this->security->requireStepUp($session);
        $row = $this->db->prepare('SELECT st.uid_cipher FROM admissions a
            JOIN students st ON st.id = a.student_id AND st.institute_id = a.institute_id WHERE a.institute_id = ? AND a.id = ?');
        $row->execute([$instituteId, $admissionId]);
        $stored = $row->fetchColumn();
        if ($stored === false) ApiResponse::error('ADMISSION_NOT_FOUND', 'Admission was not found in this institute.', 404);
        if ($stored === null) ApiResponse::error('AADHAAR_NOT_RECORDED', 'No Aadhaar number is recorded for this trainee.', 404);
        $this->audit((int) $session['user_id'], null, $instituteId, 'AADHAAR_VIEWED', 'SUCCESS');
        ApiResponse::json(['data' => ['uid_number' => AadhaarVault::reveal($stored)]]);
    }

    public function academicAdmissionRoutes(string $method, string $path, ?array $session): bool
    {
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/admissions/([1-9][0-9]*)/(email|aadhaar)$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($m[3] === 'email' && $method === 'POST') $this->recordAdmissionEmail($session, (int) $m[1], (int) $m[2]);
            if ($m[3] === 'aadhaar' && $method === 'GET') $this->admissionAadhaar($session, (int) $m[1], (int) $m[2]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/academic-sessions$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->academicSessions($session, (int) $m[1]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/course-years$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->batchCourseYears($session, (int) $m[1]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/course-years/([1-9][0-9]*)/dates$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->updateBatchCourseYearDates($session, (int) $m[1], (int) $m[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/course-year-date-history$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->batchCourseYearDateHistory($session, (int) $m[1]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/academic-intake-date-history$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->academicIntakeDateHistory($session, (int) $m[1]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/enrollments$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->enrollments($session, (int) $m[1]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/batches/([1-9][0-9]*)/status$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'POST') {
                $this->updateBatchStatus($session, (int) $m[1], (int) $m[2]);
            }
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/enrollments/([1-9][0-9]*)/status$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->enrollmentStatus($session, (int) $m[1], (int) $m[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/(academic-intakes|batches|admissions)$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $instituteId = (int) $m[1];
            if ($m[2] === 'academic-intakes') {
                if ($method === 'GET') $this->academicIntakes($session, $instituteId);
            }
            if ($m[2] === 'batches') {
                if ($method === 'GET') $this->batches($session, $instituteId);
                if ($method === 'POST') $this->createBatch($session, $instituteId);
            }
            if ($m[2] === 'admissions') {
                if ($method === 'GET') $this->admissions($session, $instituteId);
                if ($method === 'POST') (new AdmissionApplications($this->db, $this->request))->createAdmission($session, $instituteId);
            }
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/admissions/([1-9][0-9]*)/decision$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->admissionDecision($session, (int) $m[1], (int) $m[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/admissions/([1-9][0-9]*)/portal-status$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'POST') $this->updateAdmissionPortalStatus($session, (int) $m[1], (int) $m[2]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/admissions/([1-9][0-9]*)/resubmit$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            (new AdmissionApplications($this->db, $this->request))->resubmitAdmission($session, (int) $m[1], (int) $m[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/admissions/([1-9][0-9]*)$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->admissionDetail($session, (int) $m[1], (int) $m[2]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/admissions/([1-9][0-9]*)/history$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->admissionReviewHistory($session, (int) $m[1], (int) $m[2]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        return false;
    }
}
