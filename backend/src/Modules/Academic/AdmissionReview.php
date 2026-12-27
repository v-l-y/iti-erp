<?php
declare(strict_types=1);

/** Admission registers, the single record, and the review decision with its history. */
final class AdmissionReview extends ApiModule
{
    private readonly AdmissionChecks $checks;

    public function __construct(PDO $db, ApiRequest $request)
    {
        parent::__construct($db, $request);
        $this->checks = new AdmissionChecks($db);
    }

    // Admission lists carry only what the registers and pickers show; personal details (Aadhaar, date of birth,
    // parents, address, 10th certificate) come from the single-record detail below.
    private const ADMISSION_FROM = "FROM admissions a
             JOIN students st ON st.id = a.student_id AND st.institute_id = a.institute_id
             JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
             JOIN academic_intakes ai ON ai.id = b.academic_intake_id
             JOIN academic_sessions acs ON acs.id = ai.academic_session_id
             LEFT JOIN users portal_user ON portal_user.id = a.portal_updated_by";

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
                    a.verification_status, a.prn, a.old_record, a.decision_on, a.decision_note, st.email IS NOT NULL AS has_email,
                    (st.user_id IS NOT NULL) AS has_user_login,
                    EXISTS (SELECT 1 FROM users login_user WHERE login_user.id = st.user_id AND login_user.status = 'INVITED') AS login_pending,
                    EXISTS (SELECT 1 FROM student_qualifications q
                            JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
                            JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
                            JOIN cts_trades t ON t.id = u.cts_trade_id
                            WHERE q.id = a.eligibility_qualification_id AND (q.qualification_level = 'OTHER'
                              OR q.subject_basis = 'EQUIVALENT'
                              OR (t.entry_subject_rule = 'SCIENCE_MATHEMATICS' AND q.subject_basis = 'VOCATIONAL_SAME_SECTOR'))) AS eligibility_needs_verification, a.admission_undertaking,
                    (SELECT e.status FROM enrollments e WHERE e.institute_id = a.institute_id AND e.admission_id = a.id) AS enrollment_status,
                    (CASE WHEN " . AdmissionPortal::pendingDetailsLiveSql() . "
                          THEN (" . AdmissionPortal::pendingDetailsSql() . ") ELSE 0 END) AS pending_details_count",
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
                    st.bank_account_holder, st.bank_name, st.bank_ifsc, st.bank_account_last4,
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
                    a.verification_status, a.prn, a.old_record, a.decision_on, a.decision_note,
                    a.application_number, a.admission_undertaking, a.declaration_accepted, a.declared_by, a.declared_by_name, a.declared_on,
                    eq.qualification_level AS eligibility_qualification, eq.subject_basis AS eligibility_subject_basis,
                    a.eligibility_verified_on, verifier.username AS eligibility_verified_by,
                    st.perm_address_line, st.perm_village_city, st.perm_block_locality, st.perm_district, st.perm_state, st.perm_pin_code,
                    st.corr_same_as_permanent, st.corr_address_line, st.corr_village_city, st.corr_block_locality, st.corr_district,
                    st.corr_state, st.corr_pin_code, st.apaar_id, st.apaar_consent,
                    st.apaar_consent_form_reference, st.apaar_consent_signed_at, st.apaar_consent_signed_by,
                    i.official_name AS institute_name, i.mis_code, t.trade_name, t.duration_months, t.entry_qualification, t.entry_subjects,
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
        // The bank account number follows the same rule (bank-account endpoint).
        $row['bank_account_masked'] = BankAccountVault::mask($row['bank_account_last4']);
        unset($row['bank_account_last4']);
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
        $row['pending_details'] = AdmissionPortal::pendingDetailLabels($row);
        $row['pending_details_count'] = count($row['pending_details']);
        ApiResponse::json(['data' => $row]);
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
        $batchLookup = $pdo->prepare('SELECT batch_id FROM admissions WHERE id = ? AND institute_id = ?');
        $batchLookup->execute([$admissionId, $instituteId]);
        $decisionBatchId = $batchLookup->fetchColumn();
        $pdo->beginTransaction();
        $feeAccount = null;
        try {
            // Common first lock for admission writes. Review, resubmission, portal confirmation and re-admission
            // must all serialize on the batch row before touching admission/student/enrollment rows.
            if ($decisionBatchId !== false) $this->checks->lockAdmissionBatchRow($instituteId, (int) $decisionBatchId);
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
                // Approval checks the admission's legal eligibility (date, age, trade qualification, result, seat and
                // equivalence verification) and the signed admission undertaking. Optional details, certificates, the
                // anti-ragging undertaking and the declaration may still be awaited until DET upload.
                $batchId = (int) $admission['batch_id'];
                $batch = $this->checks->lockAdmissionBatch($instituteId, $batchId);
                AdmissionEligibility::requireAdmissionDate($batch, $admission['admitted_on'], $today);
                AdmissionEligibility::requireSessionAge((int) $batch['dgt_session'], $admission['date_of_birth']);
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
                // DGT CTS calendar 2026, para 6.2(b): the ITI obtains the undertaking "at the time of admission". The
                // application is printed for it after saving, so it is recorded on the form or here, with the approval.
                if (!(int) $admission['admission_undertaking'] && ($body['admission_undertaking'] ?? null) !== true) {
                    $pdo->rollBack();
                    ApiResponse::error('UNDERTAKING_REQUIRED', 'Approve after the trainee has signed the admission undertaking (no active admission in another CTS course).', 422,
                        ['fields' => ['admission_undertaking' => 'Get the undertaking signed, then choose Yes.']]);
                }
                $update = $pdo->prepare(
                    "UPDATE admissions SET admission_status = 'APPROVED', admission_undertaking = 1, decision_on = ?, decision_note = ?,
                        eligibility_verified_by = ?, eligibility_verified_on = ? WHERE id = ? AND institute_id = ?"
                );
                $update->execute([$today, $note, $verifyEligibility ? $session['user_id'] : null, $verifyEligibility ? $today : null, $admissionId, $instituteId]);
                $enrollment = $pdo->prepare(
                    "INSERT INTO enrollments (institute_id, admission_id, student_id, status, enrolled_at, created_by)
                     VALUES (?, ?, ?, 'PROVISIONAL', UTC_TIMESTAMP(), ?)"
                );
                $enrollment->execute([$instituteId, $admissionId, $admission['student_id'], $session['user_id']]);
                $enrollmentId = (int) $pdo->lastInsertId();
                // Fees step: open the trainee's fee account from the structure of its trade and session.
                // Without an active structure the account can still be opened later from Fees.
                $structureId = FeeApi::structureForEnrollment($pdo, $instituteId, $enrollmentId);
                $feeAccount = $structureId === null
                    ? ['status' => 'PENDING_STRUCTURE', 'enrollment_id' => $enrollmentId,
                       'message' => 'Fee account pending: no activated fee structure for this trade and session. Add it in Fees, then open the account.']
                    : ['status' => 'OPENED', 'enrollment_id' => $enrollmentId,
                       'id' => FeeApi::postFeeAccount($pdo, $instituteId, $enrollmentId, $structureId, (int) $session['user_id'])];
                if ($structureId === null) {
                    $this->audit((int) $session['user_id'], null, $instituteId, 'FEE_ACCOUNT_PENDING_STRUCTURE', 'SUCCESS', 'enrollment', $enrollmentId);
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
            $this->audit((int) $session['user_id'], null, $instituteId, 'ADMISSION_' . $decision, 'SUCCESS', 'admission', $admissionId);
            $pdo->commit();
        } catch (FeePostingException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            ApiResponse::error($error->errorCode, $error->getMessage(), $error->status);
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
            'OPENED' => 'Admission approved. Provisional enrollment created and fee account opened. SIDH verification and PRN are still required to confirm enrollment.',
            'PENDING_STRUCTURE' => 'Admission approved. Provisional enrollment created. Fee account pending: fee structure required for this trade and session. SIDH verification and PRN are still required.',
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
        $batchLookup = $pdo->prepare('SELECT batch_id FROM admissions WHERE id = ? AND institute_id = ?');
        $batchLookup->execute([$admissionId, $instituteId]);
        $emailBatchId = $batchLookup->fetchColumn();
        $pdo->beginTransaction();
        try {
            if ($emailBatchId !== false) $this->checks->lockAdmissionBatchRow($instituteId, (int) $emailBatchId);
            $row = $pdo->prepare('SELECT a.student_id, a.admission_status, a.portal_status, a.prn, a.old_record, st.email FROM admissions a
                JOIN students st ON st.id = a.student_id AND st.institute_id = a.institute_id WHERE a.institute_id = ? AND a.id = ? FOR UPDATE');
            $row->execute([$instituteId, $admissionId]);
            $admission = $row->fetch();
            if (!$admission) {
                $pdo->rollBack();
                ApiResponse::error('ADMISSION_NOT_FOUND', 'Admission was not found in this institute.', 404);
            }
            // The email is an upload field: it can be added only before the first DET upload / PRN lock.
            // An old admission was uploaded before it was entered here, so its email may come later.
            if (!(int) $admission['old_record'] && ($admission['prn'] !== null || !in_array($admission['portal_status'], ['NOT_TRACKED', 'SENT_BACK'], true))) {
                $pdo->rollBack();
                ApiResponse::error('OFFICIAL_ADMISSION_LOCKED', 'An email can be added only before the DET upload. Resolve it through Bihar DET or SIDH.', 409);
            }
            if ($admission['email'] !== null || !in_array($admission['admission_status'], ['PENDING', 'CORRECTION_REQUIRED', 'APPROVED'], true)) {
                $pdo->rollBack();
                ApiResponse::error('EMAIL_ALREADY_RECORDED', 'An email is already recorded, or this admission has ended. Change a recorded email through Edit application.', 409);
            }
            $pdo->prepare('UPDATE students SET email = ? WHERE id = ? AND institute_id = ?')->execute([$email, $admission['student_id'], $instituteId]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'ADMISSION_EMAIL_RECORDED', 'SUCCESS', 'admission', $admissionId);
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
        $this->audit((int) $session['user_id'], null, $instituteId, 'AADHAAR_VIEWED', 'SUCCESS', 'admission', $admissionId);
        ApiResponse::json(['data' => ['uid_number' => AadhaarVault::reveal($stored)]]);
    }

    /** The full bank account number for scholarship / DBT: Principal only, and every view is audited. */
    public function admissionBankAccount(array $session, int $instituteId, int $admissionId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'admission.review');
        $this->security->requireStepUp($session);
        $row = $this->db->prepare('SELECT st.bank_account_cipher FROM admissions a
            JOIN students st ON st.id = a.student_id AND st.institute_id = a.institute_id WHERE a.institute_id = ? AND a.id = ?');
        $row->execute([$instituteId, $admissionId]);
        $stored = $row->fetchColumn();
        if ($stored === false) ApiResponse::error('ADMISSION_NOT_FOUND', 'Admission was not found in this institute.', 404);
        if ($stored === null) ApiResponse::error('BANK_ACCOUNT_NOT_RECORDED', 'No bank account is recorded for this trainee.', 404);
        $this->audit((int) $session['user_id'], null, $instituteId, 'BANK_ACCOUNT_VIEWED', 'SUCCESS', 'admission', $admissionId);
        ApiResponse::json(['data' => ['bank_account_number' => BankAccountVault::reveal($stored)]]);
    }
}
