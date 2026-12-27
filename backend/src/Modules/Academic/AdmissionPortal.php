<?php
declare(strict_types=1);

/** Official portal stage of an approved admission (DET upload, SIDH verification, sent back) and its awaited details. */
final class AdmissionPortal extends ApiModule
{
    /** SQL condition: the application can still be edited (an old admission: also after verification), so its missing details are actionable. */
    public static function pendingDetailsLiveSql(): string
    {
        return "(a.old_record = 1 OR (a.prn IS NULL AND a.portal_status IN ('NOT_TRACKED','SENT_BACK')))
            AND a.admission_status IN ('PENDING','CORRECTION_REQUIRED','APPROVED')
            AND NOT EXISTS (SELECT 1 FROM enrollments live_e WHERE live_e.institute_id = a.institute_id
                            AND live_e.admission_id = a.id AND live_e.status IN ('WITHDRAWN','CANCELLED'))";
    }

    /**
     * SQL expression counting the groups of optional admission details still awaited, for the list aliases
     * a (admissions) and st (students). Keep in sync with pendingDetailLabels() used by the detail endpoint.
     */
    public static function pendingDetailsSql(): string
    {
        $part = static fn(string $condition): string => "(CASE WHEN {$condition} THEN 1 ELSE 0 END)";
        $old = static fn(string $column): string => $part("a.old_record = 1 AND {$column} IS NULL");
        return implode(' + ', [
            ...array_map($old, ['st.date_of_birth', 'st.gender', 'st.mother_name', 'st.category', 'st.economically_weaker_section',
                'st.has_disability', 'st.alternate_mobile', 'a.eligibility_qualification_id']),
            $part("st.email IS NULL OR TRIM(st.email) = ''"),
            $part('st.highest_qualification IS NULL AND a.eligibility_qualification_id IS NOT NULL'),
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
    public static function pendingDetailLabels(array $row): array
    {
        return AdmissionPortalPolicy::pendingDetailLabels($row);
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
        $batchLookup = $pdo->prepare('SELECT batch_id FROM admissions WHERE id = ? AND institute_id = ?');
        $batchLookup->execute([$admissionId, $instituteId]);
        $portalBatchId = $batchLookup->fetchColumn();
        $pdo->beginTransaction();
        try {
            // Batch is the common first lock for admission writes, matching capture, review, resubmission and
            // batch date edits. Admission/student are locked next and enrollment last.
            if ($portalBatchId !== false) {
                $batchLock = $pdo->prepare(
                    'SELECT b.id FROM batches b JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
                     WHERE b.id = ? AND b.institute_id = ? FOR UPDATE'
                );
                $batchLock->execute([(int) $portalBatchId, $instituteId]);
                $batchLock->fetchColumn();
            }
            $lock = $pdo->prepare('SELECT a.admission_status, a.portal_status, a.verification_status, a.prn, a.state_registration_number, a.admission_source, a.admission_undertaking, a.anti_ragging_undertaking, a.declaration_accepted, a.old_record, st.email,
                    st.highest_qualification, a.eligibility_qualification_id AS eligibility_qualification,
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
            // An old admission stays open for its details, so they do not hold back its official numbers.
            if (!(int) $admission['old_record'] && in_array($status, AdmissionPortalPolicy::REQUIRES_UNDERTAKINGS, true)) {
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
                // The policy check above may have read the enrollment before a concurrent withdrawal committed.
                // Re-check after taking the enrollment lock so an ended record is never marked verified.
                if ($currentEnrollment && in_array($currentEnrollment['status'], ['WITHDRAWN', 'CANCELLED'], true)) {
                    $pdo->rollBack();
                    ApiResponse::error('ENROLLMENT_ENDED', 'The enrollment of this admission is withdrawn or cancelled; no DET / SIDH stage can be recorded.', 409);
                }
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
            $this->audit((int) $session['user_id'], null, $instituteId, 'ADMISSION_PORTAL_' . $status, 'SUCCESS', 'admission', $admissionId);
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
}
