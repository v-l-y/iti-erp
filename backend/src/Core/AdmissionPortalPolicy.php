<?php
declare(strict_types=1);

/**
 * Shared SIDH/DET portal observation rules.
 *
 * Both entry points must lock the admission row before calling decide() and hold that lock until
 * the resulting values are written with the admission_portal_history row in the same transaction.
 */
final class AdmissionPortalPolicy
{
    /** Portal statuses staff may record (NOT_TRACKED is the initial local value only). */
    public const ACCEPTED_STATUSES = ['SENT_BACK', 'DET_UPLOADED', 'SIDH_VERIFIED'];
    public const OPEN_ADMISSION_STATUSES = ['PENDING', 'CORRECTION_REQUIRED', 'APPROVED'];
    public const REQUIRES_SRN = ['DET_UPLOADED', 'SIDH_VERIFIED'];
    public const RETURN_REASONS = ['ERROR_LOG', 'SEAT_MATRIX_MISMATCH', 'MOBILE_NUMBER', 'OTHER'];
    public const VERIFICATION_MODES = ['AADHAAR_EKYC', 'NODAL_ITI'];

    /**
     * Resolve an observed portal status against the locked local admission.
     *
     * @param array{admission_status:string,portal_status:string,verification_status?:string,prn?:?string,
     *     state_registration_number?:?string,email?:?string,admission_source?:?string,
     *     enrollment_status?:?string,eligibility_result_type?:?string,
     *     verification_mode?:?string,prn_generated_on?:?string,admitted_on?:?string,
     *     old_record?:int|bool|string} $current
     * @param array{portal_status:string,prn?:?string,state_registration_number?:?string,return_stage?:?string,
     *     return_reason?:mixed,api_fine_per_trainee?:mixed,verification_mode?:?string,prn_generated_on?:?string} $incoming
     * @return array{ok:true,verification_status:string,prn:?string,state_registration_number:?string,return_stage:?string,
     *     return_reason:?string,api_fine_per_trainee:?string,verification_mode:?string,prn_generated_on:?string}
     *     |array{ok:false,code:string,message:string,status:int,fields:array<string,string>}
     */
    public static function decide(array $current, array $incoming): array
    {
        $status = (string) ($incoming['portal_status'] ?? '');
        if (!in_array($status, self::ACCEPTED_STATUSES, true)) {
            return self::error('VALIDATION_FAILED', 'Choose SENT_BACK, DET_UPLOADED or SIDH_VERIFIED.', 422);
        }
        $admissionStatus = (string) ($current['admission_status'] ?? '');
        $portalStatus = (string) ($current['portal_status'] ?? 'NOT_TRACKED');
        // An old admission was registered on DET / SIDH before it was entered here: only its SRN and PRN are needed.
        $oldRecord = (bool) (int) ($current['old_record'] ?? 0);

        // Leaving SIDH_VERIFIED is never allowed; mirrored local decisions keep their own states.
        if (!in_array($admissionStatus, self::OPEN_ADMISSION_STATUSES, true)
            || ($portalStatus === 'SIDH_VERIFIED' && $status !== 'SIDH_VERIFIED')) {
            return self::error('INVALID_PORTAL_TRANSITION', 'This admission cannot receive the selected portal status.', 409);
        }

        if (in_array($current['enrollment_status'] ?? null, ['WITHDRAWN', 'CANCELLED'], true)) {
            return self::error('ENROLLMENT_ENDED', 'The enrollment of this admission is withdrawn or cancelled; no DET / SIDH stage can be recorded.', 409);
        }
        // An awaited result does not yet meet the trade entry rule, so it cannot go to DET / SIDH.
        if (($current['eligibility_result_type'] ?? null) === 'APPEARING' && in_array($status, self::REQUIRES_SRN, true)) {
            return self::error('RESULT_AWAITED', 'The result of the qualification used for trade eligibility is awaited; DET / SIDH upload needs the passed result.', 422,
                ['portal_status' => 'The eligibility qualification result is awaited.']);
        }

        $incomingStage = $incoming['return_stage'] ?? null;
        // The return stage belongs to a SENT_BACK observation only. A caller may pass it with any
        // observation (the SIDH payload is external), so normalise it here rather than rely on every
        // caller: the schema requires the column to be NULL for every other status.
        $returnStage = $status === 'SENT_BACK' && in_array($incomingStage, ['DET', 'SIDH'], true) ? $incomingStage : null;
        if ($status === 'SENT_BACK') {
            if ($returnStage === null) {
                return self::error('RETURN_STAGE_REQUIRED', 'Choose whether DET or SIDH sent the record back.', 422,
                    ['portal_return_stage' => 'Choose DET or SIDH.']);
            }
            if ($admissionStatus !== 'APPROVED') {
                return self::error('PORTAL_APPROVAL_REQUIRED', 'Institute approval is required before recording an official return.', 409);
            }
            if (!in_array($portalStatus, ['DET_UPLOADED', 'SENT_BACK'], true)) {
                return self::error('INVALID_PORTAL_TRANSITION', 'A return can be recorded only after the DET upload.', 409);
            }
        } else {
            if ($admissionStatus !== 'APPROVED') {
                return self::error('PORTAL_APPROVAL_REQUIRED', 'Institute approval is required before uploading or verifying the admission.', 409);
            }
            if ($status === 'DET_UPLOADED' && !in_array($portalStatus, ['NOT_TRACKED', 'SENT_BACK', 'DET_UPLOADED'], true)) {
                return self::error('INVALID_PORTAL_TRANSITION', 'DET upload can follow local approval or a returned record, not SIDH verification.', 409);
            }
            if ($status === 'SIDH_VERIFIED' && !$oldRecord
                && !in_array($portalStatus, ['DET_UPLOADED', 'SENT_BACK', 'SIDH_VERIFIED'], true)) {
                return self::error('INVALID_PORTAL_TRANSITION', 'Record the DET upload and SRN before SIDH verification.', 409);
            }
        }

        // A return reason and the DET API late fee belong to a SENT_BACK observation. They are optional because
        // the official notice does not give a closed list of reasons, and older observations predate the columns.
        $incomingReason = self::nullableText($incoming['return_reason'] ?? null);
        if ($incomingReason !== null && !in_array($incomingReason, self::RETURN_REASONS, true)) {
            return self::error('VALIDATION_FAILED', 'Choose a valid return reason.', 422,
                ['return_reason' => 'Choose ERROR_LOG, SEAT_MATRIX_MISMATCH, MOBILE_NUMBER or OTHER.']);
        }
        $returnReason = $status === 'SENT_BACK' ? $incomingReason : null;

        $fineRaw = $incoming['api_fine_per_trainee'] ?? null;
        if (is_string($fineRaw)) $fineRaw = trim($fineRaw);
        if ($fineRaw === '') $fineRaw = null;
        $apiFine = null;
        if ($fineRaw !== null) {
            if (!is_numeric($fineRaw) || (float) $fineRaw < 0 || (float) $fineRaw > 99999999.99) {
                return self::error('VALIDATION_FAILED', 'Record the DET API late fee per trainee as an amount from 0 to 99999999.99.', 422,
                    ['api_fine_per_trainee' => 'Enter a nonnegative amount, up to 99999999.99.']);
            }
            $apiFine = number_format((float) $fineRaw, 2, '.', '');
        }
        if ($status !== 'SENT_BACK') $apiFine = null;

        // SIDH verifies a trainee through the ITI approver login by Aadhaar eKYC, or a Nodal ITI for a
        // non-Aadhaar trainee. The method and PRN date are observations; older verified rows may have neither.
        $incomingMode = self::nullableText($incoming['verification_mode'] ?? null);
        if ($incomingMode !== null && !in_array($incomingMode, self::VERIFICATION_MODES, true)) {
            return self::error('VALIDATION_FAILED', 'Choose Aadhaar eKYC or Nodal ITI as the verification method.', 422,
                ['verification_mode' => 'Choose AADHAAR_EKYC or NODAL_ITI.']);
        }
        $incomingPrnDate = self::nullableText($incoming['prn_generated_on'] ?? null);
        if ($incomingPrnDate !== null && !DateValue::isValid($incomingPrnDate)) {
            return self::error('VALIDATION_FAILED', 'Enter the PRN generation date as a valid YYYY-MM-DD date.', 422,
                ['prn_generated_on' => 'Enter a valid date.']);
        }
        $currentMode = self::nullableText($current['verification_mode'] ?? null);
        $currentPrnDate = self::nullableText($current['prn_generated_on'] ?? null);
        $resolvedMode = null;
        $resolvedPrnDate = null;
        if ($status === 'SIDH_VERIFIED') {
            if ($currentMode !== null && $incomingMode !== null && $currentMode !== $incomingMode) {
                return self::error('VALIDATION_FAILED', 'The recorded SIDH verification method is retained.', 422,
                    ['verification_mode' => 'The recorded verification method is retained.']);
            }
            if ($currentPrnDate !== null && $incomingPrnDate !== null && $currentPrnDate !== $incomingPrnDate) {
                return self::error('VALIDATION_FAILED', 'The recorded PRN generation date is retained.', 422,
                    ['prn_generated_on' => 'The recorded PRN generation date is retained.']);
            }
            $resolvedMode = $currentMode ?? $incomingMode;
            $resolvedPrnDate = $currentPrnDate ?? $incomingPrnDate;
            if ($resolvedPrnDate !== null) {
                if ($resolvedPrnDate > DateValue::todayIst()) {
                    return self::error('VALIDATION_FAILED', 'The PRN generation date cannot be in the future.', 422,
                        ['prn_generated_on' => 'Enter today or an earlier date.']);
                }
                $admittedOn = self::nullableText($current['admitted_on'] ?? null);
                if ($admittedOn !== null && $resolvedPrnDate < $admittedOn) {
                    return self::error('VALIDATION_FAILED', 'The PRN generation date cannot be before the admission date.', 422,
                        ['prn_generated_on' => 'Enter the admission date or a later date.']);
                }
            }
        }

        $currentPrn = self::nullableText($current['prn'] ?? null);
        $incomingPrn = self::nullableText($incoming['prn'] ?? null);
        $currentSrn = self::nullableText($current['state_registration_number'] ?? null);
        $incomingSrn = self::nullableText($incoming['state_registration_number'] ?? null);

        // An official PRN/SRN once recorded is retained and never changed.
        if ($status === 'SIDH_VERIFIED' && $currentPrn !== null && $incomingPrn !== null && $currentPrn !== $incomingPrn) {
            return self::error('OFFICIAL_PRN_LOCKED', 'The recorded PRN is retained. Resolve discrepancies through the official SIDH process.', 409);
        }
        if ($incomingSrn !== null && $currentSrn !== null && $currentSrn !== $incomingSrn) {
            return self::error('OFFICIAL_SRN_LOCKED', 'The recorded State Registration Number is retained. Resolve discrepancies through the state portal.', 409);
        }
        $resolvedSrn = $currentSrn ?? $incomingSrn;

        $email = $current['email'] ?? null;
        if (($email === null || trim((string) $email) === '') && !$oldRecord && in_array($status, self::REQUIRES_SRN, true)) {
            return self::error(
                'EMAIL_REQUIRED_FOR_PORTAL',
                'Record the trainee email before the DET / SIDH upload: SIDH needs a unique email for the trainee account.',
                422,
                ['portal_status' => 'Record the trainee email before the DET / SIDH upload: SIDH needs a unique email for the trainee account.']
            );
        }
        if ($resolvedSrn === null && in_array($status, self::REQUIRES_SRN, true)) {
            return self::error('SRN_REQUIRED', 'Enter the State Registration Number issued by the state portal.', 422);
        }

        if ($status === 'SIDH_VERIFIED') {
            // The recorded PRN wins; a first verification needs the official number from the observation.
            $resolvedPrn = $currentPrn ?? $incomingPrn;
            if ($resolvedPrn === null) {
                return self::error('PRN_REQUIRED', 'Enter the official PRN for SIDH verification.', 422, ['prn' => 'Enter the official PRN.']);
            }
            $verification = 'VERIFIED';
        } else {
            // Never clear a PRN already recorded. Verification is kept only on a locally approved admission.
            $resolvedPrn = $currentPrn;
            $verification = $admissionStatus === 'APPROVED'
                ? (string) ($current['verification_status'] ?? 'PENDING')
                : 'PENDING';
        }

        // Enforce the schema's verification/prn invariants before any write can reach the database.
        if ($verification === 'VERIFIED' && $resolvedPrn === null) {
            return self::error('PRN_REQUIRED', 'Verification needs the official PRN.', 422, ['prn' => 'Enter the official PRN.']);
        }
        if ($status === 'SIDH_VERIFIED' && $verification !== 'VERIFIED') {
            return self::error('INVALID_PORTAL_TRANSITION', 'SIDH verification requires verified status and a PRN.', 409);
        }

        return [
            'ok' => true,
            'verification_status' => $verification,
            'prn' => $resolvedPrn,
            'state_registration_number' => $resolvedSrn,
            'return_stage' => $returnStage,
            'return_reason' => $returnReason,
            'api_fine_per_trainee' => $apiFine,
            'verification_mode' => $resolvedMode,
            'prn_generated_on' => $resolvedPrnDate,
        ];
    }

    /**
     * The optional admission details still awaited before the file is locked by a DET / SIDH upload.
     * Mirrors AdmissionPortal::pendingDetailsSql(); callers pass the admission and student columns it names.
     *
     * @return list<string>
     */
    public static function pendingDetailLabels(array $row): array
    {
        $oldRecord = (bool) (int) ($row['old_record'] ?? 0);
        if (!in_array($row['admission_status'] ?? null, ['PENDING', 'CORRECTION_REQUIRED', 'APPROVED'], true)
            || (!$oldRecord && (($row['prn'] ?? null) !== null
                || !in_array($row['portal_status'] ?? null, ['NOT_TRACKED', 'SENT_BACK'], true)))
            || in_array($row['enrollment_status'] ?? null, ['WITHDRAWN', 'CANCELLED'], true)) return [];
        $missing = static fn(mixed $value): bool => $value === null || (is_string($value) && trim($value) === '');
        $complete = static fn(mixed ...$values): bool => array_filter($values, $missing) === [];
        $labels = [];
        // Always present on a normal application; an old admission file does not carry them.
        if ($oldRecord) {
            foreach (['date_of_birth' => 'Date of birth', 'gender' => 'Gender', 'mother_name' => 'Mother name', 'category' => 'Category',
                'economically_weaker_section' => 'EWS answer', 'has_disability' => 'Disability answer', 'alternate_mobile' => 'Alternate mobile',
                'eligibility_qualification' => 'Qualification'] as $field => $label) {
                if ($missing($row[$field] ?? null)) $labels[] = $label;
            }
        }
        if ($missing($row['email'] ?? null)) $labels[] = 'Email';
        // Only an Other qualification leaves it blank: its level is chosen by staff.
        if ($missing($row['highest_qualification'] ?? null) && !$missing($row['eligibility_qualification'] ?? null)) $labels[] = 'Highest qualification';
        if (($row['uid_last4'] ?? null) === null && !($row['aadhaar_not_available'] ?? false)) $labels[] = 'Aadhaar';
        if ($missing($row['nationality'] ?? null)) $labels[] = 'Nationality';
        if (($row['admission_source'] ?? null) === null) $labels[] = 'Admission source';
        $state = $row['state_reservation_category'] ?? null;
        if ($state === null) $labels[] = 'Bihar category / domicile';
        if (in_array($state, ['SC', 'ST', 'BC', 'EBC', 'RCG'], true)
            && !$complete($row['bc_ebc_certificate_number'] ?? null, $row['bc_ebc_certificate_issue_date'] ?? null, $row['caste_certificate_authority'] ?? null)) {
            $labels[] = 'Caste certificate details';
        }
        if (((int) ($row['economically_weaker_section'] ?? 0) === 1 || $state === 'EWS')
            && !$complete($row['ews_certificate_number'] ?? null, $row['ews_certificate_issue_date'] ?? null, $row['ews_certificate_authority'] ?? null)) {
            $labels[] = 'EWS certificate details';
        }
        if (($row['bihar_domicile'] ?? false)
            && !$complete($row['residential_certificate_number'] ?? null, $row['residential_certificate_issue_date'] ?? null, $row['residential_certificate_authority'] ?? null)) {
            $labels[] = 'Residential certificate details';
        }
        $addressParts = ['address_line' => 'address line', 'village_city' => 'village / city', 'post_office' => 'post office',
            'police_station' => 'police station', 'district' => 'district', 'state' => 'state', 'pin_code' => 'PIN code'];
        $blankParts = array_filter($addressParts, fn(string $part): bool => $missing($row["perm_{$part}"] ?? null), ARRAY_FILTER_USE_KEY);
        if ($blankParts !== []) {
            // A partly filled address names what is still blank.
            $labels[] = 'Permanent address' . (count($blankParts) < count($addressParts) ? ' (' . implode(', ', $blankParts) . ')' : '');
        }
        if ((int) ($row['has_disability'] ?? 0) === 1
            && !$complete($row['pwd_category'] ?? null, $row['pwd_percentage'] ?? null, $row['udid_number'] ?? null)) {
            $labels[] = 'PwD details';
        }
        $quota = $row['other_quota'] ?? null;
        if ($quota !== null && $quota !== '' && $quota !== 'NONE' && $missing($row['other_quota_detail'] ?? null)) $labels[] = 'Other quota details';
        $previous = $row['previous_iti_training'] ?? null;
        if ($previous === null) $labels[] = 'Previous ITI training answer';
        if ((int) $previous === 1
            && !$complete($row['previous_iti_name'] ?? null, $row['previous_iti_trade'] ?? null, $row['previous_iti_session'] ?? null, $row['previous_iti_enrolment_number'] ?? null)) {
            $labels[] = 'Previous ITI training details';
        }
        if (($row['admission_source'] ?? null) === 'ITICAT_COUNSELLING'
            && !$complete($row['iticat_roll_number'] ?? null, $row['allotment_letter_number'] ?? null, $row['allotment_round'] ?? null)) {
            $labels[] = 'ITICAT details';
        }
        return $labels;
    }

    /** @return array{ok:false,code:string,message:string,status:int,fields:array<string,string>} */
    private static function error(string $code, string $message, int $status, array $fields = []): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message, 'status' => $status, 'fields' => $fields];
    }

    private static function nullableText(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        $value = trim($value);
        return $value === '' ? null : $value;
    }
}
