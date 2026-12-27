<?php
declare(strict_types=1);

/** Saves new, edited and resubmitted applications. The admission form and the admission file use the same code. */
final class AdmissionApplications extends ApiModule
{
    private readonly AdmissionChecks $checks;
    private readonly AdmissionQualifications $qualificationRecords;

    public function __construct(PDO $db, ApiRequest $request)
    {
        parent::__construct($db, $request);
        $this->checks = new AdmissionChecks($db);
        $this->qualificationRecords = new AdmissionQualifications($db);
    }

    public function createAdmission(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');
        ApiResponse::json($this->saveNewAdmission($instituteId, (int) $session['user_id'], $this->validatedBody()), 201);
    }

    /**
     * Validates and saves one new application (PENDING). The admission form and the admission file both use it, so every
     * rule is the same. The caller has checked the institute and the admission.manage permission.
     *
     * @return array{id: int, application_number: string, student_id: int, admission_status: string}
     */
    public function saveNewAdmission(int $instituteId, int $actorId, array $body, ?callable $afterInsert = null): array
    {
        $admission = AdmissionForm::validateAdmissionPayload($body);
        $batchId = $admission['batch_id'];
        $sessionCode = $admission['dgt_session_code'];
        $admittedOn = $admission['admitted_on'];
        $traineeType = $admission['trainee_type'];
        $dual = $admission['is_dual_mode'];
        $student = $admission['student'];
        // Explicit reuse prevents treating a returning trainee as a new identity.
        // Never infer identity solely from shared mobile numbers, email or names.
        $reuseId = $body['reuse_student_id'] ?? null;
        if ($reuseId !== null) {
            $reuseId = filter_var($reuseId, FILTER_VALIDATE_INT);
            if ($reuseId === false || $reuseId < 1) {
                ApiResponse::error('VALIDATION_FAILED', 'Existing trainee ID must be a positive integer.', 422);
            }
        }

        $pdo = $this->db;
        // An admission file saves many applications in one transaction of its own; it then commits or rolls back.
        // An error answer ends the request and rolls an open transaction back (ApiResponse::json).
        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) $pdo->beginTransaction();
        try {
            $batchRow = $this->checks->lockAdmissionBatch($instituteId, $batchId);
            $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
            // New admissions close with the intake's last admission date; an extension amends the intake dates.
            if ($today > $batchRow['admission_end_date']) {
                ApiResponse::error('ADMISSION_CLOSED', 'Admissions for this batch closed on ' . $batchRow['admission_end_date'] . '.', 409);
            }
            AdmissionEligibility::requireAdmissionDate($batchRow, $admittedOn, $today);
            $this->checks->requireVacantSeat($instituteId, $batchId, $batchRow);
            AdmissionEligibility::requireSessionCode($sessionCode, $batchRow['dgt_session_code']);
            AdmissionEligibility::requireSessionAge((int) $batchRow['dgt_session'], $student['date_of_birth']);
            AdmissionEligibility::requireTradeEntry($batchRow, $student, AdmissionEligibility::eligibilityRecord($admission), true, $admission['subject_marks_missing']);
            $courseYearPlan = $pdo->prepare(
                'SELECT id FROM batch_course_years WHERE institute_id = ? AND batch_id = ?
                 AND course_year = 1'
            );
            $courseYearPlan->execute([$instituteId, $batchId]);
            if (!$courseYearPlan->fetchColumn()) {
                ApiResponse::error('COURSE_YEAR_PLAN_REQUIRED', 'Create the batch Course Year 1 plan before recording an admission.', 422);
            }
            if ((int) $dual !== (int) $batchRow['is_dst_affiliated']) {
                ApiResponse::error('DUAL_MODE_MISMATCH', 'Dual Mode must match the ITSU DST affiliation.', 422);
            }

            if ($reuseId !== null) {
                $findStudent = $pdo->prepare(
                    'SELECT * FROM students WHERE id = ? AND institute_id = ? FOR UPDATE'
                );
                $findStudent->execute([$reuseId, $instituteId]);
                $existing = $findStudent->fetch();
                if (!$existing) {
                    ApiResponse::error('STUDENT_NOT_FOUND', 'Existing trainee does not belong to this institute.', 404);
                }
                // A trainee recorded before the final admission form gets the details that are still empty
                // (address, APAAR) filled in; every detail already on record must match. Only individual NULL
                // columns are fillable, never the other columns of a group whose trigger column is NULL.
                $fillIn = AdmissionForm::legacyFillFields($existing, $student);
                $storedQualifications = $this->qualificationRecords->storedQualifications($instituteId, (int) $reuseId);
                $different = AdmissionChecks::differentTraineeDetails(array_diff_key($student, array_flip($fillIn)), $existing, $admission['aadhaar_lookup_hashes'] ?? []);
                if ($storedQualifications !== [] && !AdmissionQualifications::qualificationsMatch($admission['qualifications'], $storedQualifications)) $different[] = 'qualification';
                if ($different !== []) {
                    $names = array_map(static fn(string $field): string => ['uid_hash' => 'Aadhaar number', 'uid_last_four' => 'Aadhaar number', 'bank_account_cipher' => 'bank account',
                        'father_guardian_name' => "father's / guardian's name", 'has_disability' => 'PwD', 'economically_weaker_section' => 'EWS'][$field] ?? str_replace('_', ' ', $field), $different);
                    ApiResponse::error('STUDENT_DETAILS_MISMATCH', "These details differ from this trainee's earlier record: " . implode(', ', array_unique($names))
                        . '. Enter them as recorded; they can be corrected later with Edit.', 409);
                }
                $open = $pdo->prepare(
                    "SELECT 1 FROM admissions a
                     LEFT JOIN enrollments e ON e.institute_id = a.institute_id
                       AND e.admission_id = a.id AND e.status IN ('PROVISIONAL','ACTIVE')
                     WHERE a.institute_id = ? AND a.student_id = ?
                       AND (a.admission_status IN ('PENDING','CORRECTION_REQUIRED')
                            OR (a.admission_status = 'APPROVED' AND e.id IS NOT NULL))
                     LIMIT 1 FOR UPDATE"
                );
                $open->execute([$instituteId, $reuseId]);
                if ($open->fetchColumn()) {
                    ApiResponse::error('STUDENT_ADMISSION_EXISTS', 'Trainee already has an active or pending admission.', 409);
                }
                $studentId = (int) $reuseId;
                $this->requireAadhaarOnRecord($student, $existing);
                $this->requireSidhDetails($student, $existing, false);
                $this->requireBankAccountOnRecord($admission, $existing);
                if ($fillIn !== []) {
                    // Quota fields belong in admissions table, not students table.
                    $studentForUpdate = array_intersect_key($student, array_flip($fillIn));
                    unset($studentForUpdate['non_domicile_quota_flag'], $studentForUpdate['quota_type_applied']);
                    if ($studentForUpdate !== []) $this->updateStudent($instituteId, $studentId, $studentForUpdate);
                }
            } else {
                $this->requireSidhDetails($student, null, false);
                $this->requireBankAccountOnRecord($admission, null);
                // UID is an identity signal. An explicit reuse is required when it already exists.
                $this->requireUniqueUid($instituteId, $admission['aadhaar_lookup_hashes'] ?? [], null);
                // The number is taken before the first insert: an insert shares the institute row, and asking for the
                // number's exclusive lock on it afterwards deadlocks with a payment that is already waiting for it.
                $applicationNumber = $this->nextApplicationNumber($instituteId, (int) $batchRow['dgt_session']);
                // Column names come from validateAdmissionPayload's fixed keys, never from the request.
                // Quota fields belong in admissions table, not students table.
                $studentForInsert = $student;
                unset($studentForInsert['non_domicile_quota_flag'], $studentForInsert['quota_type_applied']);
                $insertStudent = $pdo->prepare(
                    'INSERT INTO students (institute_id, ' . implode(', ', array_keys($studentForInsert)) . ')
                     VALUES (?' . str_repeat(', ?', count($studentForInsert)) . ')'
                );
                $insertStudent->execute([$instituteId, ...array_map(static fn($v) => is_bool($v) ? (int) $v : $v, array_values($studentForInsert))]);
                $studentId = (int) $pdo->lastInsertId();
            }
            $applicationNumber ??= $this->nextApplicationNumber($instituteId, (int) $batchRow['dgt_session']);
            $qualificationIds = $this->qualificationRecords->saveQualifications($instituteId, $studentId, $admission['qualifications'], $actorId, null);
            $this->checks->requireFreeIticatRoll($instituteId, $admission['admission_extra']['iticat_roll_number'], null);
            $extra = $admission['admission_extra'];
            // Column names come from validateFormV2's fixed keys, never from the request.
            $insertAdmission = $pdo->prepare(
                "INSERT INTO admissions (institute_id, student_id, batch_id, application_number,
                 admitted_on, trainee_type, is_dual_mode, eligibility_qualification_id, admission_undertaking,
                 declaration_accepted, declared_by, declared_by_name, declared_on,
                 quota_type_applied, non_domicile_quota_flag, created_by, " . implode(', ', array_keys($extra)) . ")
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?" . str_repeat(', ?', count($extra)) . ")"
            );
            $insertAdmission->execute([
                $instituteId, $studentId, $batchId, $applicationNumber, $admittedOn,
                $traineeType, (int) $dual, $qualificationIds[$admission['eligibility_qualification']], (int) $admission['admission_undertaking'],
                (int) $admission['declaration']['accepted'], $admission['declaration']['declared_by'], $admission['declaration']['declared_by_name'],
                $admission['declaration']['accepted'] ? $today : null,
                $student['quota_type_applied'] ?? null, (int) ($student['non_domicile_quota_flag'] ?? false), $actorId,
                ...array_map(static fn($v) => is_bool($v) ? (int) $v : $v, array_values($extra)),
            ]);
            $admissionId = (int) $pdo->lastInsertId();
            $history = $pdo->prepare(
                "INSERT INTO admission_review_history (admission_id, from_status, to_status, actor_user_id)
                 VALUES (?, NULL, 'PENDING', ?)"
            );
            $history->execute([$admissionId, $actorId]);
            // The bulk importer uses this hook to mark its item in the same transaction as the admission,
            // so an interrupted import can recognise the admission it already created.
            if ($afterInsert !== null) $afterInsert($admissionId, $studentId, $applicationNumber);
            if ($ownTransaction) $pdo->commit();
        } catch (PDOException $error) {
            if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') {
                AdmissionChecks::duplicateError($error);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        return ['id' => $admissionId, 'application_number' => $applicationNumber, 'student_id' => $studentId, 'admission_status' => 'PENDING'];
    }

    /**
     * A number already recorded is identity evidence and cannot be
     * erased by omitting a new number or switching to the non-Aadhaar route. A supplied, different valid number is
     * still allowed (the Edit action's explicit replacement flow).
     */
    private function requireAadhaarOnRecord(array $student, ?array $stored): void
    {
        if ($stored === null || ($stored['uid_hash'] ?? null) === null) return;
        if (array_key_exists('uid_hash', $student) && $student['uid_hash'] === null) {
            $text = 'Aadhaar is already on record and cannot be cleared or changed to the no-Aadhaar route. Enter a new Aadhaar number to replace it.';
            ApiResponse::error('AADHAAR_ON_RECORD', $text, 409,
                ['fields' => ['aadhaar_not_available' => $text]]);
        }
    }

    /**
     * SIDH refuses a trainee without these (DGT CTS calendar 2026, Annexure-II: every field but the Aadhaar number is
     * mandatory; rows 3, 9, 11 and 20), so a new application needs them. An application saved before this rule, or an old
     * admission, can still be edited while the same detail stays blank, but a detail on record cannot be removed.
     */
    private function requireSidhDetails(array $student, ?array $stored, bool $edit): void
    {
        $missing = static fn(array $row): array => array_filter([
            'email' => trim((string) ($row['email'] ?? '')) === '',
            'uid_number' => empty($row['aadhaar_not_available']) && ($row['uid_hash'] ?? null) === null,
            'pwd_category' => !empty($row['has_disability']) && ($row['pwd_category'] ?? null) === null,
            'highest_qualification' => ($row['highest_qualification'] ?? null) === null,
        ]);
        // Leaving the Aadhaar number out keeps the one on record.
        $gaps = $missing([...$student, 'uid_hash' => $student['uid_hash'] ?? $stored['uid_hash'] ?? null]);
        if ($edit) $gaps = array_diff_key($gaps, $missing($stored));
        if ($gaps === []) return;
        $fields = array_intersect_key([
            'email' => 'Email is required: SIDH needs a separate email for every trainee.',
            'uid_number' => 'Enter the Aadhaar number, or choose No Aadhaar if the trainee has none.',
            'pwd_category' => 'Choose the PwD category: SIDH needs it when Person With Disability is Yes.',
            'highest_qualification' => 'Choose the highest qualification: SIDH does not accept Other.',
        ], $gaps);
        ApiResponse::error('VALIDATION_FAILED', implode(' ', $fields), 422, ['fields' => $fields]);
    }

    /** An application that leaves the account number out keeps the one on record, so there must be one. */
    private function requireBankAccountOnRecord(array $admission, ?array $stored): void
    {
        if (!$admission['bank_account_kept'] || ($stored['bank_account_cipher'] ?? null) !== null) return;
        $text = 'Give all four bank details (holder, bank, IFSC, account number) or leave them all blank.';
        ApiResponse::error('VALIDATION_FAILED', $text, 422, ['fields' => ['bank_account_number' => $text]]);
    }

    /**
     * Refuse an Aadhaar number already held by another trainee of this institute. Every lookup-hash version
     * is checked, so a record saved before the dedicated Aadhaar key was enabled is still found.
     *
     * @param list<string> $lookupHashes hashes for the submitted number; empty when no number is submitted
     */
    private function requireUniqueUid(int $instituteId, array $lookupHashes, ?int $exceptStudentId): void
    {
        if ($lookupHashes === []) return;
        $marks = implode(',', array_fill(0, count($lookupHashes), '?'));
        $params = [$instituteId, ...$lookupHashes];
        $exclude = '';
        if ($exceptStudentId !== null) {
            $exclude = ' AND id <> ?';
            $params[] = $exceptStudentId;
        }
        $duplicate = $this->db->prepare(
            "SELECT id FROM students WHERE institute_id = ? AND uid_hash IN ({$marks}){$exclude} LIMIT 1"
        );
        $duplicate->execute($params);
        if ($duplicate->fetchColumn()) {
            ApiResponse::error(
                'STUDENT_REUSE_REQUIRED',
                'This UID already belongs to an institute trainee. Select the existing trainee record.',
                409
            );
        }
    }

    /** @param array<string, mixed> $fields validated student fields (fixed keys) */
    private function updateStudent(int $instituteId, int $studentId, array $fields): void
    {
        $update = $this->db->prepare('UPDATE students SET ' . implode(', ', array_map(static fn($c) => "{$c} = ?", array_keys($fields)))
            . ' WHERE id = ? AND institute_id = ?');
        $update->execute([...array_map(static fn($v) => is_bool($v) ? (int) $v : $v, array_values($fields)), $studentId, $instituteId]);
    }

    /** Application numbers are issued by the shared DocumentNumber helper; see there for the format. */
    private function nextApplicationNumber(int $instituteId, int $sessionYear): string
    {
        return DocumentNumber::nextApplicationNumber($this->db, $instituteId, $sessionYear);
    }

    public function resubmitAdmission(array $session, int $instituteId, int $admissionId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');
        $body = $this->validatedBody();
        $admission = AdmissionForm::validateAdmissionPayload($body);
        $noteValue = $body['resubmission_note'] ?? null;
        if ($noteValue !== null && !is_string($noteValue)) {
            ApiResponse::error('VALIDATION_FAILED', 'Resubmission note must be text.', 422);
        }
        $note = $noteValue === null ? null : trim($noteValue);
        $noteLength = $note === null ? 0 : Text::length($note);
        if ($noteLength === false || $noteLength > 500) {
            ApiResponse::error('VALIDATION_FAILED', 'Resubmission note must be 500 characters or fewer.', 422,
                ['fields' => ['resubmission_note' => 'Use 500 characters or fewer.']]);
        }

        $pdo = $this->db;
        $batchLookup = $pdo->prepare('SELECT batch_id FROM admissions WHERE id = ? AND institute_id = ?');
        $batchLookup->execute([$admissionId, $instituteId]);
        $resubmitBatchId = $batchLookup->fetchColumn();
        $pdo->beginTransaction();
        try {
            // Same first lock as admission capture/review and course-year date edits. This keeps a resubmission
            // from holding admission/student/enrollment rows while a batch-level flow waits for its batch row.
            if ($resubmitBatchId !== false) $this->checks->lockAdmissionBatchRow($instituteId, (int) $resubmitBatchId);
            $query = $pdo->prepare(
                'SELECT a.admission_status, a.application_number, a.student_id, a.batch_id, a.admitted_on, a.portal_status, a.prn, a.old_record, g.is_dst_affiliated,
                        a.eligibility_qualification_id, a.eligibility_verified_by, a.eligibility_verified_on,
                        a.declaration_accepted, a.declared_by, a.declared_by_name, a.declared_place, a.declared_on,
                        (SELECT e.status FROM enrollments e WHERE e.institute_id = a.institute_id AND e.admission_id = a.id) AS enrollment_status,
                        acs.session_year AS dgt_session, acs.session_code AS dgt_session_code, ai.admission_start_date, ai.admission_end_date, ai.training_start_date,
                        t.trade_name, t.entry_qualification, t.entry_subjects, t.minimum_age_years, t.maximum_age_years, t.entry_qualification_level, t.entry_subject_rule
                 FROM admissions a
                 JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
                 JOIN academic_intakes ai ON ai.id = b.academic_intake_id
                 JOIN academic_sessions acs ON acs.id = ai.academic_session_id
                 JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
                 JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
                 JOIN cts_trades t ON t.id = u.cts_trade_id
                 WHERE a.id = ? AND a.institute_id = ? FOR UPDATE'
            );
            $query->execute([$admissionId, $instituteId]);
            $current = $query->fetch();
            if (!$current) {
                $pdo->rollBack();
                ApiResponse::error('ADMISSION_NOT_FOUND', 'Admission was not found in this institute.', 404);
            }
            // An approved admission stays editable until the DET upload starts the official record. Before that
            // (NOT_TRACKED) missing / corrected details can be completed; an official SENT_BACK reopens the local
            // correction path until the corrected record is uploaded again. After DET / SIDH verification only the
            // official process applies.
            $isApprovedEdit = $current['admission_status'] === 'APPROVED';
            if (!$isApprovedEdit && !in_array($current['admission_status'], ['PENDING', 'CORRECTION_REQUIRED'], true)) {
                $pdo->rollBack();
                ApiResponse::error('INVALID_ADMISSION_TRANSITION', 'Only a pending, returned or approved-before-DET-upload admission can be edited.', 409);
            }
            if (in_array($current['enrollment_status'], AdmissionChecks::ENDED_WITHOUT_COMPLETION, true)) {
                $pdo->rollBack();
                ApiResponse::error('ENROLLMENT_ENDED', 'The enrollment of this admission is withdrawn or cancelled; its admission can no longer be edited.', 409);
            }
            // An old admission stays open, also after SIDH verification, until its awaited details are complete.
            $detailsAwaited = (int) $current['old_record'] === 1 && $this->detailsAwaited($instituteId, $admissionId);
            if (!$detailsAwaited && ($current['prn'] !== null
                || !in_array($current['portal_status'], ['NOT_TRACKED', 'SENT_BACK'], true))) {
                $pdo->rollBack();
                ApiResponse::error('OFFICIAL_ADMISSION_LOCKED', 'This admission is locked after the DET upload. Resolve corrections through Bihar DET or SIDH; only an official SENT_BACK reopens local editing.', 409);
            }
            if ((int) $current['batch_id'] !== $admission['batch_id']) {
                $pdo->rollBack();
                ApiResponse::error('ADMISSION_BATCH_IMMUTABLE', 'The original admission batch cannot be changed.', 409);
            }
            $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
            AdmissionEligibility::requireAdmissionDate($current, $admission['admitted_on'], $today);
            AdmissionEligibility::requireSessionCode($admission['dgt_session_code'], $current['dgt_session_code']);
            AdmissionEligibility::requireSessionAge((int) $current['dgt_session'], $admission['student']['date_of_birth']);
            $eligibilityNow = AdmissionEligibility::eligibilityRecord($admission);
            AdmissionEligibility::requireTradeEntry($current, $admission['student'], $eligibilityNow, true, $admission['subject_marks_missing']);
            if ($isApprovedEdit && $eligibilityNow['result_type'] === 'APPEARING') {
                $pdo->rollBack();
                ApiResponse::error('RESULT_AWAITED', 'The result of the eligibility qualification is awaited. Record the passed result before saving an approved admission.', 422,
                    ['fields' => ['qualifications' => 'Record the passed result of the eligibility qualification.']]);
            }
            if ((int) $current['is_dst_affiliated'] !== (int) $admission['is_dual_mode']) {
                $pdo->rollBack();
                ApiResponse::error('DUAL_MODE_MISMATCH', 'Dual Mode must match the ITSU DST affiliation.', 422);
            }
            if ($isApprovedEdit) {
                $this->requireSameFeeStructure($instituteId, $admissionId, $current['admitted_on'], $admission['admitted_on']);
            }
            // Approval requires the Principal's certificate check for an equivalent qualification, an Other
            // qualification or a same-sector vocational subject (admissionDecision). That check belongs to the
            // eligibility basis that was verified: an approved edit which changes those facts needs the Principal
            // to confirm them again, and a basis that no longer needs a check loses the old verification.
            $eligibilityVerifiedBy = null;
            $eligibilityVerifiedOn = null;
            if ($isApprovedEdit) {
                $needsVerification = AdmissionEligibility::eligibilityNeedsVerification($eligibilityNow, (string) $current['entry_subject_rule']);
                if ($needsVerification) {
                    $previousLookup = $pdo->prepare(
                        'SELECT qualification_level, qualification_name, subject_basis, equivalence_basis, vocational_subject,
                                vocational_sector, board_university, institution_name, passing_year, roll_code, roll_number, certificate_number
                         FROM student_qualifications WHERE id = ? AND institute_id = ? AND student_id = ?'
                    );
                    $previousLookup->execute([(int) $current['eligibility_qualification_id'], $instituteId, (int) $current['student_id']]);
                    $previousEligibility = $previousLookup->fetch();
                    $verifiedBasisUnchanged = is_array($previousEligibility)
                        && $current['eligibility_verified_by'] !== null && $current['eligibility_verified_on'] !== null
                        && AdmissionEligibility::eligibilityVerificationSignature($previousEligibility) === AdmissionEligibility::eligibilityVerificationSignature($eligibilityNow);
                    if ($verifiedBasisUnchanged) {
                        $eligibilityVerifiedBy = (int) $current['eligibility_verified_by'];
                        $eligibilityVerifiedOn = $current['eligibility_verified_on'];
                    } else {
                        if (!$this->instituteAuthorizer->allows((int) $session['user_id'], $instituteId, 'admission.review')) {
                            $pdo->rollBack();
                            ApiResponse::error('ELIGIBILITY_VERIFICATION_REQUIRED',
                                'Only the Principal can confirm a changed vocational, equivalent or Other qualification against the original certificate.', 403,
                                ['fields' => ['eligibility_verified' => 'The Principal must confirm this eligibility change.']]);
                        }
                        if (($body['eligibility_verified'] ?? null) !== true) {
                            $pdo->rollBack();
                            ApiResponse::error('ELIGIBILITY_VERIFICATION_REQUIRED',
                                'Confirm that the vocational subject or equivalent qualification was checked against the original certificate before saving this eligibility change.', 422,
                                ['fields' => ['eligibility_verified' => 'Confirm the certificate check before saving.']]);
                        }
                        $eligibilityVerifiedBy = (int) $session['user_id'];
                        $eligibilityVerifiedOn = $today;
                    }
                }
            }

            $student = $admission['student'];
            $storedStudent = $pdo->prepare('SELECT * FROM students WHERE id = ? AND institute_id = ? FOR UPDATE');
            $storedStudent->execute([$current['student_id'], $instituteId]);
            $storedRow = $storedStudent->fetch();
            // A trainee recorded before the later admission-form fields gets the columns that are still NULL
            // filled in; that is not a profile change. A non-NULL column stays part of the profile comparison
            // even when another column of the same group is still NULL, so the shared-trainee lock cannot be
            // bypassed by filling a group through an empty trigger column.
            $stateFillKeys = AdmissionForm::legacyFillFields($storedRow, $student);
            $stateFill = array_intersect_key($student, array_flip($stateFillKeys));
            $this->requireAadhaarOnRecord($student, $storedRow);
            $this->requireSidhDetails($student, $storedRow, true);
            $this->requireBankAccountOnRecord($admission, $storedRow);
            $this->checks->requireFreeIticatRoll($instituteId, $admission['admission_extra']['iticat_roll_number'], $admissionId);
            $hasProfileChanges = !AdmissionChecks::traineeDetailsMatch(array_diff_key($student, $stateFill), $storedRow, $admission['aadhaar_lookup_hashes'] ?? [])
                || !AdmissionQualifications::qualificationsMatch($admission['qualifications'], $this->qualificationRecords->storedQualifications($instituteId, (int) $current['student_id']));
            if ($hasProfileChanges) {
                // A replacement Aadhaar must not already belong to another trainee in this institute,
                // including a hash written under an older key version.
                if (($student['uid_hash'] ?? null) !== ($storedRow['uid_hash'] ?? null)) {
                    $this->requireUniqueUid($instituteId, $admission['aadhaar_lookup_hashes'] ?? [], (int) $current['student_id']);
                }
                $otherAdmission = $pdo->prepare(
                    'SELECT 1 FROM admissions WHERE institute_id = ? AND student_id = ? AND id <> ? LIMIT 1'
                );
                $otherAdmission->execute([$instituteId, $current['student_id'], $admissionId]);
                if ($otherAdmission->fetchColumn()) {
                    $pdo->rollBack();
                    ApiResponse::error('SHARED_TRAINEE_PROFILE_LOCKED', 'This trainee profile is linked to another admission. Keep its saved details and resolve profile discrepancies through the official process.', 409);
                }
            }
            // With other profile changes the full update below writes them together (the database check compares them).
            if ($stateFill !== [] && !$hasProfileChanges) $this->updateStudent($instituteId, (int) $current['student_id'], $stateFill);
            if ($hasProfileChanges) {
                // Quota fields belong in admissions table, not students table.
                $studentForUpdate = $student;
                unset($studentForUpdate['non_domicile_quota_flag'], $studentForUpdate['quota_type_applied']);
                $this->updateStudent($instituteId, (int) $current['student_id'], $studentForUpdate);
                // The admission's eligibility link is released first so a level removed in the correction can go.
                $pdo->prepare('UPDATE admissions SET eligibility_qualification_id = NULL WHERE id = ? AND institute_id = ?')
                    ->execute([$admissionId, $instituteId]);
            }
            $qualificationIds = $this->qualificationRecords->saveQualifications($instituteId, (int) $current['student_id'], $admission['qualifications'], (int) $session['user_id'], $admissionId);

            // An approved admission keeps its decision, provisional enrollment and fee account when its details
            // are completed before DET upload. Pending / returned applications go back to Principal review.
            $statusSet = $isApprovedEdit
                ? "admission_status = 'APPROVED'"
                : "admission_status = 'PENDING', verification_status = 'PENDING', decision_on = NULL, decision_note = NULL";
            $verificationSet = $isApprovedEdit ? ', eligibility_verified_by = ?, eligibility_verified_on = ?' : '';
            $updateAdmission = $pdo->prepare(
                "UPDATE admissions SET admitted_on = ?,
                        trainee_type = ?, is_dual_mode = ?, eligibility_qualification_id = ?,
                        admission_undertaking = ?, declaration_accepted = ?, declared_by = ?, declared_by_name = ?, declared_on = ?,
                        application_number = COALESCE(application_number, ?),
                        quota_type_applied = ?, non_domicile_quota_flag = ?,
                        " . implode(', ', array_map(static fn($c) => "{$c} = ?", array_keys($admission['admission_extra']))) . ",
                        {$statusSet}{$verificationSet}
                 WHERE id = ? AND institute_id = ?"
            );
            $updateAdmission->execute([
                $admission['admitted_on'],
                $admission['trainee_type'], (int) $admission['is_dual_mode'], $qualificationIds[$admission['eligibility_qualification']], (int) $admission['admission_undertaking'],
                (int) $admission['declaration']['accepted'], $admission['declaration']['declared_by'], $admission['declaration']['declared_by_name'],
                $this->declarationDate($current, $admission, $today),
                // Only an older application without a number gets one; the institute lock is not needed otherwise.
                $current['application_number'] ?? $this->nextApplicationNumber($instituteId, (int) $current['dgt_session']),
                $student['quota_type_applied'] ?? null, (int) ($student['non_domicile_quota_flag'] ?? false),
                ...array_map(static fn($v) => is_bool($v) ? (int) $v : $v, array_values($admission['admission_extra'])),
                ...($isApprovedEdit ? [$eligibilityVerifiedBy, $eligibilityVerifiedOn] : []),
                $admissionId, $instituteId,
            ]);
            if ($isApprovedEdit) {
                $this->audit((int) $session['user_id'], null, $instituteId, 'ADMISSION_UPDATED_AFTER_APPROVAL', 'SUCCESS', 'admission', $admissionId);
            } else {
                $history = $pdo->prepare(
                    "INSERT INTO admission_review_history (admission_id, from_status, to_status, decision_note, actor_user_id)
                     VALUES (?, ?, 'PENDING', ?, ?)"
                );
                $history->execute([$admissionId, $current['admission_status'], $note, $session['user_id']]);
                $this->audit((int) $session['user_id'], null, $instituteId, 'ADMISSION_RESUBMITTED', 'SUCCESS', 'admission', $admissionId);
            }
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') {
                AdmissionChecks::duplicateError($error);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }

        ApiResponse::json(['ok' => true, 'admission_status' => $isApprovedEdit ? 'APPROVED' : 'PENDING']);
    }

    private function detailsAwaited(int $instituteId, int $admissionId): bool
    {
        $query = $this->db->prepare('SELECT ' . AdmissionPortal::pendingDetailsSql() . ' FROM admissions a
             JOIN students st ON st.id = a.student_id AND st.institute_id = a.institute_id WHERE a.id = ? AND a.institute_id = ?');
        $query->execute([$admissionId, $instituteId]);
        return (int) $query->fetchColumn() > 0;
    }

    /** The declaration keeps its date while the answer, declarant and place stay the same. */
    private function declarationDate(array $current, array $admission, string $today): ?string
    {
        if (!$admission['declaration']['accepted']) return null;
        $same = (int) $current['declaration_accepted'] === 1
            && $current['declared_by'] === $admission['declaration']['declared_by']
            && $current['declared_by_name'] === $admission['declaration']['declared_by_name']
            && $current['declared_place'] === $admission['admission_extra']['declared_place'];
        return $same && $current['declared_on'] !== null ? $current['declared_on'] : $today;
    }

    /**
     * The fee account was posted from the structure that applied at admission. A date that would change the structure is
     * refused, naming both, so posted (perhaps paid) charges are neither rewritten nor silently left wrong.
     */
    private function requireSameFeeStructure(int $instituteId, int $admissionId, string $currentDate, string $newDate): void
    {
        if ($currentDate === $newDate) return;
        $query = $this->db->prepare(
            'SELECT f.id AS fee_account_id, f.enrollment_id, f.fee_structure_id, f.next_due_date, f.created_at FROM student_fee_accounts f
             JOIN enrollments e ON e.id = f.enrollment_id AND e.institute_id = f.institute_id
             WHERE f.institute_id = ? AND e.admission_id = ? FOR UPDATE'
        );
        $query->execute([$instituteId, $admissionId]);
        $account = $query->fetch();
        if (!$account) return;
        // A later admission date can raise the earliest allowed fee date (min(openedOn, admittedOn)). Recorded
        // payments and the current due date must not be left earlier than a date the normal posting validators reject.
        $openedOn = (new DateTimeImmutable((string) $account['created_at'], new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('Y-m-d');
        $minDate = min($newDate, $openedOn);
        if ($account['next_due_date'] !== null && $account['next_due_date'] < $minDate) {
            ApiResponse::error(
                'ADMISSION_DATE_FEE_DATES_MISMATCH',
                "The new admission date would leave the recorded next due date {$account['next_due_date']} earlier than the earliest allowed fee date {$minDate}.",
                409,
                ['fields' => ['admitted_on' => 'Keep an admission date that does not invalidate the recorded next due date.']]
            );
        }
        $payments = $this->db->prepare(
            "SELECT payment_number, DATE(CONVERT_TZ(payment_date, '+00:00', '+05:30')) AS payment_date
             FROM fee_payments
             WHERE institute_id = ? AND student_fee_account_id = ?
               AND DATE(CONVERT_TZ(payment_date, '+00:00', '+05:30')) < ?
             ORDER BY payment_date, id LIMIT 1"
        );
        $payments->execute([$instituteId, (int) $account['fee_account_id'], $minDate]);
        $earlyPayment = $payments->fetch();
        if ($earlyPayment) {
            ApiResponse::error(
                'ADMISSION_DATE_FEE_DATES_MISMATCH',
                "The new admission date would leave recorded payment {$earlyPayment['payment_number']} dated {$earlyPayment['payment_date']} earlier than the earliest allowed fee date {$minDate}.",
                409,
                ['fields' => ['admitted_on' => 'Keep an admission date that does not invalidate recorded fee payments.']]
            );
        }
        $applicable = FeeApi::structureForEnrollment($this->db, $instituteId, (int) $account['enrollment_id'], $newDate);
        // The date also decides nothing when the same structure applies on both dates (a session's structure covers all of it).
        if ($applicable === (int) $account['fee_structure_id']
            || $applicable === FeeApi::structureForEnrollment($this->db, $instituteId, (int) $account['enrollment_id'], $currentDate)) return;
        $describe = function (int $structureId) use ($instituteId): string {
            $structure = $this->db->prepare(
                'SELECT s.structure_code, COALESCE(SUM(i.amount), 0) AS total FROM fee_structures s
                 LEFT JOIN fee_structure_items i ON i.fee_structure_id = s.id AND i.institute_id = s.institute_id
                 WHERE s.id = ? AND s.institute_id = ? GROUP BY s.id, s.structure_code'
            );
            $structure->execute([$structureId, $instituteId]);
            $row = $structure->fetch();
            return "{$row['structure_code']} (" . Money::display(Money::parseCents((string) $row['total'])) . ')';
        };
        $text = 'Admission date cannot be changed to ' . DateValue::display($newDate) . ': the fee account uses structure '
            . $describe((int) $account['fee_structure_id']) . ', but on that date '
            . ($applicable === null ? 'no fee structure was in force.' : 'structure ' . $describe($applicable) . ' applies.');
        $this->db->rollBack();
        ApiResponse::error('ADMISSION_DATE_FEE_STRUCTURE_MISMATCH', $text, 409, ['fields' => ['admitted_on' => $text]]);
    }
}
