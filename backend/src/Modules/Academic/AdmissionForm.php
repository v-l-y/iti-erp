<?php
declare(strict_types=1);

/** Validates the admission form (trainee, address, certificates, undertakings) before anything is saved. */
final class AdmissionForm
{
    /**
     * Fields a trainee recorded before the final form may still receive: only the columns that are actually
     * empty on the stored row. A group whose trigger column is NULL is not a blank cheque for its other
     * columns; a change to an already-recorded field is a profile change and is locked for shared trainees.
     *
     * @return list<string>
     */
    public static function legacyFillFields(array $stored, array $student): array
    {
        $fields = [];
        foreach ([self::OLD_RECORD_STUDENT_FIELDS, self::AADHAAR_STUDENT_FIELDS, self::BASELINE_STUDENT_FIELDS, self::STATE_STUDENT_FIELDS, self::FORM_V2_STUDENT_FIELDS, self::APAAR_FORM_FIELDS] as $group) {
            foreach ($group as $field) {
                if (array_key_exists($field, $student) && ($stored[$field] ?? null) === null) $fields[] = $field;
            }
        }
        if (array_key_exists('email', $student) && ($stored['email'] ?? null) === null) $fields[] = 'email';
        return array_values(array_unique($fields));
    }

    public static function validateAdmissionPayload(array $body): array
    {
        $student = $body['student'] ?? null;
        if (!is_array($student)) {
            ApiResponse::error('VALIDATION_FAILED', 'Student details are required.', 422);
        }
        $required = ['full_name','mobile_number','gender','date_of_birth','father_guardian_name','mother_name','category','has_disability','economically_weaker_section'];
        foreach ($required as $field) {
            if (!array_key_exists($field, $student)) {
                ApiResponse::error('VALIDATION_FAILED', 'Required student details are missing.', 422);
            }
        }

        $batchId = filter_var($body['batch_id'] ?? null, FILTER_VALIDATE_INT);
        $sessionCodeValue = $body['dgt_session_code'] ?? null;
        $admittedOn = $body['admitted_on'] ?? null;
        $traineeType = $body['trainee_type'] ?? null;
        $dual = $body['is_dual_mode'] ?? null;
        if (!$batchId || !is_string($sessionCodeValue)
            || !is_string($admittedOn) || !is_string($traineeType) || !is_bool($dual)) {
            ApiResponse::error('VALIDATION_FAILED', 'Admission details are invalid.', 422);
        }

        // The State Registration Number is issued when the institute uploads the admission to the state portal,
        // so it is recorded with the portal status (DET_UPLOADED), not on the application.
        $sessionCode = trim($sessionCodeValue);
        $sessionCodeLength = Text::length($sessionCode);
        if ($sessionCode === '' || $sessionCodeLength === false || $sessionCodeLength > 20
            || !DateValue::isValid($admittedOn) || !in_array($traineeType, ['PRIVATE','TRAINEE'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Admission details are invalid.', 422);
        }

        $names = [];
        // SIDH upload checklist (DGT CTS calendar 2026, Annexure-II rows 4, 7, 8): only letters A-Z and the four
        // special characters en dash, hyphen, apostrophe and full stop (spaces separate words).
        $namePattern = "/^[A-Za-z \x{2013}'.-]+$/uD";
        $namePatterns = ['full_name' => $namePattern, 'father_guardian_name' => $namePattern, 'mother_name' => $namePattern];
        foreach (['full_name' => 99, 'father_guardian_name' => 99, 'mother_name' => 99] as $field => $maxLength) {
            $value = $student[$field];
            if (!is_string($value)) {
                ApiResponse::error('VALIDATION_FAILED', 'Student names must be text.', 422);
            }
            $value = trim($value);
            $length = Text::length($value);
            if ($value === '' || $length === false || $length > $maxLength
                || preg_match($namePatterns[$field], $value) !== 1) {
                ApiResponse::error('VALIDATION_FAILED', 'Names must use English letters and DGT-allowed punctuation, within 99 characters.', 422,
                    ['fields' => [$field => 'Names must use English letters and DGT-allowed punctuation, within 99 characters.']]);
            }
            $names[$field] = $value;
        }

        $mobile = is_string($student['mobile_number']) ? trim($student['mobile_number']) : $student['mobile_number'];
        $emailValue = $student['email'] ?? null;
        $dob = $student['date_of_birth'];
        if (!is_string($mobile) || ($emailValue !== null && !is_string($emailValue)) || !is_string($dob)) {
            ApiResponse::error('VALIDATION_FAILED', 'Mobile, email and date of birth must be valid text values.', 422);
        }
        // A new application needs an email (AdmissionApplications::requireSidhDetails); one saved without it stays editable.
        $email = $emailValue === null ? null : strtolower(trim($emailValue));
        if ($email === '') $email = null;
        $emailLength = $email === null ? 0 : Text::length($email);
        $gender = $student['gender'];
        $category = $student['category'];
        // Left blank, the highest of the recorded qualifications is saved; an Other card alone has no level to take.
        $qualification = ($student['highest_qualification'] ?? '') === '' ? null : $student['highest_qualification'];
        $hasDisability = $student['has_disability'];
        $ews = $student['economically_weaker_section'];
        // Annexure-II row 2: 10 digits without the +91 or 0 prefix (Indian mobile numbers begin with 6-9).
        if (!preg_match('/^[6-9][0-9]{9}$/D', $mobile)) {
            ApiResponse::error('VALIDATION_FAILED', 'Mobile number must be 10 digits and start with 6-9.', 422,
                ['fields' => ['mobile_number' => 'Enter a 10-digit Indian mobile number starting with 6-9.']]);
        }
        if ($emailLength === false || $emailLength > 254
            || ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL))
            || !in_array($gender, ['MALE','FEMALE','OTHERS'], true)
            // SIDH upload checklist, DGT CTS calendar 2026 Annexure-II row 10: General, OBC, SC, ST only.
            || !in_array($category, ['GENERAL','OBC','SC','ST'], true)
            || ($qualification !== null && !in_array($qualification, ['8TH','10TH','12TH','DIPLOMA','GRADUATE_AND_ABOVE'], true))
            || !is_bool($hasDisability) || !is_bool($ews) || !DateValue::isValid($dob) || $dob > $admittedOn) {
            ApiResponse::error('VALIDATION_FAILED', 'Student details are invalid.', 422);
        }

        // EWS reservation is only for applicants not covered by SC/ST/OBC reservation (GoI OM 31.01.2019); Annexure-II row 22 records Yes/No.
        if ($ews && $category !== 'GENERAL') {
            ApiResponse::error('VALIDATION_FAILED', 'EWS applies only to the General (unreserved) category.', 422);
        }
        // Bihar reservation category and domicile (owner decision 5 December 2026), beside the SIDH category:
        // BCECEB ITICAT prospectus section 5 lists UR, SC, ST, EBC, BC, RCG (reserved category girls) and EWS.
        // Only the unambiguous links to the SIDH answers are enforced; BC/EBC against OBC follows the trainee's
        // certificates (the State and central backward-class lists differ), so it is not checked here.
        $stateCategory = $student['state_reservation_category'] ?? null;
        $domicile = $student['bihar_domicile'] ?? null;
        if ($stateCategory === '') $stateCategory = null;
        if (($stateCategory === null) !== ($domicile === null)
            || ($stateCategory !== null && !in_array($stateCategory, self::STATE_CATEGORIES, true))
            || ($domicile !== null && !is_bool($domicile))) {
            ApiResponse::error('VALIDATION_FAILED', 'Choose the Bihar reservation category and domicile answer together, or leave both blank for now.', 422,
                ['fields' => ['state_reservation_category' => 'Choose the Bihar reservation category.', 'bihar_domicile' => 'Answer Yes or No.']]);
        }
        $stateError = $stateCategory === null ? null : match (true) {
            $stateCategory === 'RCG' && $gender !== 'FEMALE' => 'RCG (reserved category girls) applies only to female trainees.',
            ($stateCategory === 'SC') !== ($category === 'SC') => 'SC must be chosen in both the SIDH category and the Bihar category.',
            ($stateCategory === 'ST') !== ($category === 'ST') => 'ST must be chosen in both the SIDH category and the Bihar category.',
            $stateCategory === 'EWS' && !($category === 'GENERAL' && $ews) => 'Bihar EWS needs SIDH category General with EWS Yes.',
            default => null,
        };
        if ($stateError !== null) {
            ApiResponse::error('STATE_CATEGORY_MISMATCH', $stateError, 422, ['fields' => ['state_reservation_category' => $stateError]]);
        }
        // Reserved categories record the caste certificate: number, issue date and the issuing authority as printed
        // (owner's field list, 9 December 2026). The authority is recorded as text; no authority master is required.
        // Certificate details may be awaited; record whichever parts are available now and complete them later.
        $certificateNumber = self::optionalText($body['bc_ebc_certificate_number'] ?? null, 100);
        $certificateIssueDate = self::optionalText($body['bc_ebc_certificate_issue_date'] ?? null, 10);
        $certificateAuthority = self::optionalText($body['caste_certificate_authority'] ?? null, 150);
        if ($certificateIssueDate !== null && (!DateValue::isValid($certificateIssueDate) || $certificateIssueDate > $admittedOn)) {
            ApiResponse::error('VALIDATION_FAILED', 'The caste certificate issue date must be a valid date and cannot be after the admission date.', 422,
                ['fields' => ['bc_ebc_certificate_issue_date' => 'Enter the certificate issue date (not after the admission date).']]);
        }
        $casteCertificate = ['bc_ebc_certificate_number' => $certificateNumber, 'bc_ebc_certificate_issue_date' => $certificateIssueDate,
            'caste_certificate_authority' => $certificateAuthority];
        // Quota is not derived from the admission/trainee type (project decision 6 December 2026):
        // private ITIs admit directly, and the field records the Bihar reservation category the trainee applied under.
        $nonDomicileFlag = $domicile === false;
        $quotaTypeApplied = $stateCategory;
        // Aadhaar is optional: SIDH has a non-Aadhaar trainee flow. When given it must be a valid UIDAI number.
        // Leaving uid_number out keeps the Aadhaar already on record (edit or re-admission: the form only sees it masked).
        $uidGiven = array_key_exists('uid_number', $student);
        $uid = $student['uid_number'] ?? null;
        if ($uid !== null && (!is_string($uid) || !preg_match('/^[2-9][0-9]{11}$/D', $uid) || !self::validAadhaar($uid))) {
            ApiResponse::error('VALIDATION_FAILED', 'Aadhaar must be a valid 12-digit UIDAI number (first digit 2-9, Verhoeff check digit).', 422);
        }
        $pwdCategory = $student['pwd_category'] ?? null;
        if (($hasDisability === false && $pwdCategory !== null)
            || ($pwdCategory !== null && !in_array($pwdCategory, ['BLIND','DEAF','MOTOR_DISABILITY','MENTAL_DISABILITY'], true))) {
            ApiResponse::error('VALIDATION_FAILED', 'Disability category does not match the disability answer.', 422);
        }

        $address = self::validateAddress($student);
        $apaar = $student['apaar_id'] ?? null;
        $apaar = is_string($apaar) && trim($apaar) !== '' ? trim($apaar) : null;
        if ($apaar !== null && (!preg_match('/^[0-9]{12}$/D', $apaar) || ($student['apaar_consent'] ?? null) !== true)) {
            ApiResponse::error('VALIDATION_FAILED', 'APAAR ID is 12 digits and needs the trainee\'s separate consent.', 422,
                ['fields' => ['apaar_id' => 'Enter the 12-digit APAAR ID and record the consent.']]);
        }
        // APAAR of a minor: the parent or guardian signs the consent form (18 years on the admission date). An adult's
        // consent needs no form; what is already on record is then left as it is.
        $apaarForm = [];
        if ($apaar === null) {
            $apaarForm = array_fill_keys(self::APAAR_FORM_FIELDS, null);
        } elseif ($dob > (new DateTimeImmutable($admittedOn))->modify('-18 years')->format('Y-m-d')) {
            $reference = self::optionalText($student['apaar_consent_form_reference'] ?? null, 100);
            $signedAt = self::optionalText($student['apaar_consent_signed_at'] ?? null, 10);
            $signedBy = $student['apaar_consent_signed_by'] ?? null;
            $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
            $fields = array_filter([
                'apaar_consent_form_reference' => $reference === null ? 'Consent form reference number is required.' : null,
                'apaar_consent_signed_at' => $signedAt === null || !DateValue::isValid($signedAt) || $signedAt > $today || $signedAt < $dob
                    ? 'Enter the date the consent form was signed (not in the future).' : null,
                'apaar_consent_signed_by' => !in_array($signedBy, ['FATHER', 'MOTHER', 'GUARDIAN'], true) ? 'Choose who signed the consent form.' : null,
            ]);
            if ($fields !== []) {
                ApiResponse::error('APAAR_CONSENT_FORM_REQUIRED', 'A trainee under 18 with an APAAR ID needs the consent form signed by the parent or guardian.', 422, ['fields' => $fields]);
            }
            $apaarForm = ['apaar_consent_form_reference' => $reference, 'apaar_consent_signed_at' => $signedAt, 'apaar_consent_signed_by' => $signedBy];
        }
        [$qualifications, $eligibility, $subjectMarksMissing] = AdmissionQualifications::validateQualifications($body, $qualification, $dob);
        // The qualification cards are the source of truth for the highest qualification. A client may omit
        // the field (it is derived) or send the value shown by the form, but it may not declare a higher
        // qualification than every recorded card. Only an Other card, whose level the ERP does not know, may be higher.
        $recordedHighest = AdmissionQualifications::highestRecordedQualification($qualifications);
        if ($qualification !== null && $qualification !== $recordedHighest
            && !in_array('OTHER', array_column($qualifications, 'qualification_level'), true)) {
            $text = 'The highest qualification must be the highest qualification recorded on the cards.';
            ApiResponse::error('HIGHEST_QUALIFICATION_MISMATCH', $text, 422, ['fields' => ['highest_qualification' => $text]]);
        }
        $qualification ??= $recordedHighest;
        // The undertakings are printed with the saved application, so "not signed yet" (false) saves; approval needs both.
        $admissionUndertaking = $body['admission_undertaking'] ?? false;
        if (!is_bool($admissionUndertaking)) {
            ApiResponse::error('UNDERTAKING_REQUIRED', 'Answer Yes or No when the signed admission undertaking status is provided.', 422,
                ['fields' => ['admission_undertaking' => 'Answer Yes or No when provided.']]);
        }
        $declaration = $body['declaration'] ?? null;
        $acceptedValue = is_array($declaration) ? ($declaration['accepted'] ?? null) : null;
        if ($acceptedValue !== null && !is_bool($acceptedValue)) {
            ApiResponse::error('VALIDATION_FAILED', 'Say whether the declaration is accepted.', 422,
                ['fields' => ['declaration_accepted' => 'Say whether the declaration is accepted.']]);
        }
        $declarationAccepted = $acceptedValue === true;
        $declaredName = is_array($declaration) && is_string($declaration['declared_by_name'] ?? null) ? trim($declaration['declared_by_name']) : '';
        $declaredNameLength = Text::length($declaredName);
        $declaredBy = $declarationAccepted ? ($declaration['declared_by'] ?? null) : null;
        if ($declarationAccepted
            && (!in_array($declaredBy, ['APPLICANT', 'GUARDIAN'], true)
            || $declaredName === '' || $declaredNameLength === false || $declaredNameLength > 99)) {
            ApiResponse::error('DECLARATION_REQUIRED', 'When the declaration is accepted, choose the applicant or guardian and give their name.', 422,
                ['fields' => ['declaration_accepted' => 'Accept the declaration and give the declarant\'s name.']]);
        }

        $form = self::validateFormV2($body, $student, $names, $mobile, $stateCategory, $ews, $domicile, $hasDisability, $admittedOn, $uidGiven, $uid);

        // Quota fields for non-domicile trainees
        $quotaFields = [
            'non_domicile_quota_flag' => $nonDomicileFlag,
            'quota_type_applied' => $quotaTypeApplied,
        ];
        
        $aadhaarFields = !$uidGiven && !$form['no_aadhaar']
            ? []
            : ($uid === null || $form['no_aadhaar']
                ? ['uid_cipher' => null, 'uid_hash' => null, 'uid_last4' => null]
                : AadhaarVault::protect($uid));
        // Duplicate checks compare every configured lookup-hash version, so a trainee stored before the
        // dedicated Aadhaar key was enabled still matches the same number entered after it.
        $uidLookupHashes = $uid !== null && !$form['no_aadhaar'] ? AadhaarVault::lookupCandidates($uid) : [];

        return [
            'batch_id' => (int) $batchId,
            'qualifications' => $qualifications,
            'eligibility_qualification' => $eligibility,
            'subject_marks_missing' => $subjectMarksMissing,
            'declaration' => ['accepted' => $declarationAccepted, 'declared_by' => $declaredBy, 'declared_by_name' => $declarationAccepted ? $declaredName : null],
            'admission_undertaking' => $admissionUndertaking,
            'dgt_session_code' => $sessionCode,
            'admitted_on' => $admittedOn,
            'trainee_type' => $traineeType,
            'is_dual_mode' => $dual,
            'admission_extra' => [...$form['admission'], ...$casteCertificate],
            'aadhaar_lookup_hashes' => $uidLookupHashes,
            'bank_account_kept' => $form['bank_account_kept'],
            'student' => [
                'full_name' => $names['full_name'],
                'mobile_number' => $mobile,
                ...$aadhaarFields,
                'gender' => $gender,
                'date_of_birth' => $dob,
                'father_guardian_name' => $names['father_guardian_name'],
                'mother_name' => $names['mother_name'],
                'email' => $email,
                'category' => $category,
                'highest_qualification' => $qualification,
                'has_disability' => $hasDisability,
                'pwd_category' => $pwdCategory,
                'economically_weaker_section' => $ews,
                'state_reservation_category' => $stateCategory,
                'bihar_domicile' => $domicile,
                ...$address,
                'apaar_id' => $apaar,
                'apaar_consent' => $apaar === null ? null : true,
                ...$apaarForm,
                ...$form['student'],
                ...$quotaFields,
            ],
        ];
    }

    private static function optionalText(mixed $value, int $max): ?string
    {
        if ($value === null) return null;
        if (!is_string($value) && !is_int($value)) ApiResponse::error('VALIDATION_FAILED', 'A text field has an invalid value.', 422);
        $value = trim((string) $value);
        if ($value === '') return null;
        $length = Text::length($value);
        if ($length === false || $length > $max) ApiResponse::error('VALIDATION_FAILED', "A text field is longer than {$max} characters.", 422);
        return $value;
    }

    /**
     * Fields added by the admission form update (owner's field list, 9 December 2026). Every new or edited application
     * carries them; records saved earlier keep NULL until they are edited.
     *
     * @return array{student: array<string, mixed>, admission: array<string, mixed>, no_aadhaar: bool}
     */
    private static function validateFormV2(array $body, array $student, array $names, string $mobile, ?string $stateCategory, bool $ews,
        ?bool $domicile, bool $hasDisability, string $admittedOn, bool $uidGiven, ?string $uid): array
    {
        $fail = static fn(string $field, string $text, string $code = 'VALIDATION_FAILED') => ApiResponse::error($code, $text, 422, ['fields' => [$field => $text]]);
        $choice = static fn(mixed $value, array $allowed): bool => is_string($value) && in_array($value, $allowed, true);

        // 1. Admission source and the BCECEB ITICAT counselling details.
        $source = $body['admission_source'] ?? null;
        if ($source === '') $source = null;
        // The source can be left blank until it is known. Choosing ITICAT counselling still needs its roll,
        // allotment letter and round; choose another source or leave it blank instead of guessing.
        if ($source !== null && !$choice($source, ['ITICAT_COUNSELLING', 'SPOT_MOPUP', 'MANAGEMENT'])) {
            $fail('admission_source', 'Choose how the seat was obtained: ITICAT counselling, spot / mop-up, or management seat.');
        }
        $roll = self::optionalText($body['iticat_roll_number'] ?? null, 30);
        $registration = self::optionalText($body['iticat_registration_number'] ?? null, 30);
        $letter = self::optionalText($body['allotment_letter_number'] ?? null, 50);
        $round = $body['allotment_round'] ?? null;
        $round = $round === '' ? null : $round;
        $rank = $body['iticat_rank'] ?? null;
        $rank = $rank === '' || $rank === null ? null : filter_var($rank, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 4294967295]]);
        foreach (['iticat_roll_number' => $roll, 'iticat_registration_number' => $registration] as $field => $value) {
            if ($value !== null && !preg_match('/^[A-Za-z0-9\/-]+$/D', $value)) $fail($field, 'Use letters, digits, / and - only, as printed on the ITICAT admit card.');
        }
        if ($rank === false) $fail('iticat_rank', 'ITICAT rank is a whole number.');
        if ($round !== null && !$choice($round, ['ROUND_1', 'ROUND_2', 'ROUND_3', 'MOP_UP', 'SPOT'])) $fail('allotment_round', 'Choose the counselling round.');
        if ($source === 'ITICAT_COUNSELLING') {
            if ($roll === null) $fail('iticat_roll_number', 'ITICAT roll number is required for an ITICAT counselling admission.');
            if ($letter === null) $fail('allotment_letter_number', 'Allotment letter number is required for an ITICAT counselling admission.');
            if ($round === null) $fail('allotment_round', 'Choose the counselling round of the allotment.');
        }

        // 3. Personal details.
        $guardian = self::optionalText($student['guardian_name'] ?? null, 99);
        if ($guardian !== null && !preg_match("/^[A-Za-z \x{2013}'.-]+$/uD", $guardian)) {
            $fail('guardian_name', 'Guardian name uses English letters and DGT-allowed punctuation.');
        }
        $marital = $student['marital_status'] ?? null;
        $blood = $student['blood_group'] ?? null;
        $religion = $student['religion'] ?? null;
        foreach ([['marital_status', $marital, ['UNMARRIED', 'MARRIED', 'WIDOWED', 'DIVORCED']],
                  ['blood_group', $blood, ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-']],
                  ['religion', $religion, ['HINDU', 'MUSLIM', 'CHRISTIAN', 'SIKH', 'BUDDHIST', 'JAIN', 'OTHER']]] as [$field, $value, $allowed]) {
            if ($value !== null && $value !== '' && !$choice($value, $allowed)) $fail($field, 'Choose a value from the list.');
        }
        $nationality = self::optionalText($student['nationality'] ?? null, 50);
        if ($nationality !== null && !preg_match('/^[A-Za-z ]+$/D', $nationality)) $fail('nationality', 'Enter the nationality (for example Indian).');

        // A new application needs the number or the non-Aadhaar route (AdmissionApplications::requireSidhDetails).
        $noAadhaar = $student['aadhaar_not_available'] ?? null;
        if ($noAadhaar !== null && !is_bool($noAadhaar)) $fail('aadhaar_not_available', 'Say whether the trainee has an Aadhaar number.');
        if ($noAadhaar === true && $uid !== null) $fail('uid_number', 'Leave Aadhaar blank when the trainee has no Aadhaar.');
        if ($noAadhaar === false && $uidGiven && $uid === null) $fail('uid_number', 'Enter the 12-digit Aadhaar number, or mark that the trainee has no Aadhaar.', 'AADHAAR_REQUIRED');

        $alternate = self::optionalText($student['alternate_mobile'] ?? null, 10);
        if ($alternate !== null && (!preg_match('/^[6-9][0-9]{9}$/D', $alternate) || $alternate === $mobile)) {
            $fail('alternate_mobile', 'Alternate mobile is 10 digits (6-9 first) and different from the main mobile.');
        }

        // 4. Certificates beside the reservation answers.
        $ewsNumber = self::optionalText($body['ews_certificate_number'] ?? null, 50);
        $residential = self::optionalText($body['residential_certificate_number'] ?? null, 50);
        // The residential certificate number may be added later through Edit; a Bihar resident without it is still a resident.
        $percentage = $student['pwd_percentage'] ?? null;
        $percentage = $percentage === '' || $percentage === null ? null : filter_var($percentage, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        $udid = self::optionalText($student['udid_number'] ?? null, 30);
        if (!$hasDisability && ($percentage !== null || $udid !== null)) {
            $fail('pwd_percentage', 'Disability percentage and UDID are recorded only for a person with disability.');
        } elseif ($hasDisability && $percentage === false) {
            $fail('pwd_percentage', 'Enter a disability percentage from 1 to 100.');
        }
        $quota = $body['other_quota'] ?? 'NONE';
        $quota = $quota === '' || $quota === null ? 'NONE' : $quota;
        if (!$choice($quota, ['NONE', 'EX_SERVICEMAN_WARD', 'FREEDOM_FIGHTER_WARD', 'SPORTS', 'OTHER'])) $fail('other_quota', 'Choose the other quota, or None.');
        $quotaDetail = self::optionalText($body['other_quota_detail'] ?? null, 150);

        // 7. Bank account for scholarship / DBT: optional, but all four together. IFSC: 4 letters, 0, then 6 letters or digits.
        // Leaving bank_account_number out beside the other three keeps the number on record (the form only sees it masked).
        $bank = [];
        foreach (['bank_account_holder' => 99, 'bank_name' => 100, 'bank_ifsc' => 11, 'bank_account_number' => 18] as $field => $max) {
            $bank[$field] = self::optionalText($student[$field] ?? null, $max);
        }
        if ($bank['bank_ifsc'] !== null) $bank['bank_ifsc'] = strtoupper($bank['bank_ifsc']);
        $given = array_filter($bank, static fn($v) => $v !== null);
        $bankKept = !array_key_exists('bank_account_number', $student) && count($given) === 3;
        if ($given !== [] && count($given) < 4 && !$bankKept) $fail('bank_account_number', 'Give all four bank details (holder, bank, IFSC, account number) or leave them all blank.');
        if ($bank['bank_ifsc'] !== null && !preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/D', $bank['bank_ifsc'])) $fail('bank_ifsc', 'IFSC is 11 characters: 4 letters, 0, then 6 letters or digits.');
        if ($bank['bank_account_number'] !== null && !preg_match('/^[0-9]{9,18}$/D', $bank['bank_account_number'])) $fail('bank_account_number', 'Bank account number is 9 to 18 digits.');
        $bankNumber = $bank['bank_account_number'];
        unset($bank['bank_account_number']);
        if (!$bankKept) $bank += BankAccountVault::protect($bankNumber);

        // 8-9. Medical fitness, hostel, anti-ragging undertaking and place of declaration.
        $medical = $body['medical_fitness_certified'] ?? false;
        if (!is_bool($medical)) $fail('medical_fitness_certified', 'Answer Yes or No when the medical fitness status is provided.');
        $hostel = $body['hostel_required'] ?? null;
        if ($hostel !== null && !is_bool($hostel)) $fail('hostel_required', 'Answer Yes or No.');
        $antiRaggingUndertaking = $body['anti_ragging_undertaking'] ?? false;
        if (!is_bool($antiRaggingUndertaking)) {
            $fail('anti_ragging_undertaking', 'Answer Yes or No when the signed anti-ragging undertaking status is provided.', 'UNDERTAKING_REQUIRED');
        }
        $place = self::optionalText(is_array($body['declaration'] ?? null) ? ($body['declaration']['place'] ?? null) : null, 100);
        $declarationAccepted = is_array($body['declaration'] ?? null) && ($body['declaration']['accepted'] ?? null) === true;
        if ($declarationAccepted && $place === null) $fail('declared_place', 'Enter the place where the declaration is signed.', 'DECLARATION_REQUIRED');

        // Certificate details and previous ITI / CTS training history (owner's instruction, 17 December 2026).
        // They are optional: a missing certificate number, date or issuer never blocks saving or approval.
        $issueDate = static function (string $field, string $label) use ($body, $admittedOn, $fail): ?string {
            $value = self::optionalText($body[$field] ?? null, 10);
            if ($value === null) return null;
            if (!DateValue::isValid($value) || $value > $admittedOn) {
                $fail($field, "{$label} must be a valid date and cannot be after the admission date.");
            }
            return $value;
        };
        $ewsDetailsApply = $ews || $stateCategory === 'EWS';
        $ewsIssueDate = $issueDate('ews_certificate_issue_date', 'EWS certificate issue date');
        $ewsAuthority = self::optionalText($body['ews_certificate_authority'] ?? null, 150);
        $residentialIssueDate = $issueDate('residential_certificate_issue_date', 'Residential certificate issue date');
        $residentialAuthority = self::optionalText($body['residential_certificate_authority'] ?? null, 150);
        $medicalNumber = self::optionalText($body['medical_certificate_number'] ?? null, 50);
        $medicalIssueDate = $issueDate('medical_certificate_issue_date', 'Medical certificate issue date');
        $medicalIssuer = self::optionalText($body['medical_certificate_issuer'] ?? null, 150);
        $tcNumber = self::optionalText($body['tc_certificate_number'] ?? null, 50);
        $tcIssueDate = $issueDate('tc_certificate_issue_date', 'TC / character certificate issue date');
        $tcSchool = self::optionalText($body['tc_certificate_issuing_school'] ?? null, 150);
        $previousTraining = $body['previous_iti_training'] ?? null;
        if ($previousTraining !== null && !is_bool($previousTraining)) {
            $fail('previous_iti_training', 'Answer Yes or No for previous ITI / CTS training.');
        }
        $previousName = self::optionalText($body['previous_iti_name'] ?? null, 200);
        $previousTrade = self::optionalText($body['previous_iti_trade'] ?? null, 150);
        $previousSession = self::optionalText($body['previous_iti_session'] ?? null, 50);
        $previousEnrolment = self::optionalText($body['previous_iti_enrolment_number'] ?? null, 50);

        return [
            'no_aadhaar' => $noAadhaar,
            'bank_account_kept' => $bankKept,
            'student' => [
                'guardian_name' => $guardian, 'marital_status' => $marital ?: null, 'blood_group' => $blood ?: null,
                'nationality' => $nationality, 'religion' => $religion ?: null, 'aadhaar_not_available' => $noAadhaar, 'alternate_mobile' => $alternate,
                'pwd_percentage' => $hasDisability ? $percentage : null, 'udid_number' => $hasDisability ? $udid : null, ...$bank,
            ],
            'admission' => [
                'admission_source' => $source, 'iticat_roll_number' => $roll, 'iticat_rank' => $rank, 'iticat_registration_number' => $registration,
                'allotment_letter_number' => $letter, 'allotment_round' => $round,
                'bc_ebc_certificate_number' => null, 'bc_ebc_certificate_issue_date' => null, 'caste_certificate_authority' => null,
                'ews_certificate_number' => $ews || $stateCategory === 'EWS' ? $ewsNumber : null,
                'ews_certificate_issue_date' => $ewsDetailsApply ? $ewsIssueDate : null,
                'ews_certificate_authority' => $ewsDetailsApply ? $ewsAuthority : null,
                'residential_certificate_number' => $domicile ? $residential : null,
                'residential_certificate_issue_date' => $domicile ? $residentialIssueDate : null,
                'residential_certificate_authority' => $domicile ? $residentialAuthority : null,
                'other_quota' => $quota, 'other_quota_detail' => $quota === 'NONE' ? null : $quotaDetail,
                'medical_fitness_certified' => $medical,
                'medical_certificate_number' => $medical ? $medicalNumber : null,
                'medical_certificate_issue_date' => $medical ? $medicalIssueDate : null,
                'medical_certificate_issuer' => $medical ? $medicalIssuer : null,
                'tc_certificate_number' => $tcNumber,
                'tc_certificate_issue_date' => $tcIssueDate,
                'tc_certificate_issuing_school' => $tcSchool,
                'previous_iti_training' => $previousTraining,
                'previous_iti_name' => $previousTraining === true ? $previousName : null,
                'previous_iti_trade' => $previousTraining === true ? $previousTrade : null,
                'previous_iti_session' => $previousTraining === true ? $previousSession : null,
                'previous_iti_enrolment_number' => $previousTraining === true ? $previousEnrolment : null,
                'hostel_required' => $hostel,
                'anti_ragging_undertaking' => $antiRaggingUndertaking, 'declared_place' => $declarationAccepted ? $place : null,
            ],
        ];
    }

    private const ADDRESS_PARTS = ['address_line' => 255, 'village_city' => 150, 'post_office' => 100, 'police_station' => 100, 'block_locality' => 150, 'district' => 100, 'state' => 100, 'pin_code' => 6];

    /** Permanent address, and the correspondence address unless it is the same. */
    private static function validateAddress(array $student): array
    {
        $read = function (string $prefix, string $label) use ($student): array {
            $out = [];
            foreach (self::ADDRESS_PARTS as $part => $max) {
                $value = $student["{$prefix}_{$part}"] ?? null;
                $value = is_string($value) ? trim($value) : null;
                $value = $value === '' ? null : $value;
                $length = $value === null ? 0 : Text::length($value);
                if ($length === false || $length > $max
                    || ($part === 'pin_code' && $value !== null && !preg_match('/^[1-9][0-9]{5}$/D', $value))) {
                    ApiResponse::error('VALIDATION_FAILED', "{$label} address has an invalid value (check its length; the PIN code must be 6 digits).", 422,
                        ['fields' => ["{$prefix}_{$part}" => $part === 'pin_code' ? 'Enter a 6-digit PIN code.' : 'This address field is invalid.']]);
                }
                $out["{$prefix}_{$part}"] = $value;
            }
            return $out;
        };
        $permanent = $read('perm', 'Permanent');
        $same = $student['corr_same_as_permanent'] ?? null;
        if ($same !== null && !is_bool($same)) ApiResponse::error('VALIDATION_FAILED', 'Say whether the correspondence address is the same as the permanent address.', 422);
        $correspondence = $same === null ? array_fill_keys(array_map(static fn($p) => "corr_{$p}", array_keys(self::ADDRESS_PARTS)), null)
            : ($same ? array_fill_keys(array_map(static fn($p) => "corr_{$p}", array_keys(self::ADDRESS_PARTS)), null) : $read('corr', 'Correspondence'));
        return [...$permanent, 'corr_same_as_permanent' => $same, ...$correspondence];
    }

    /** UIDAI Aadhaar numbers end in a Verhoeff check digit. */
    public static function validAadhaar(string $number): bool
    {
        static $d = [[0,1,2,3,4,5,6,7,8,9],[1,2,3,4,0,6,7,8,9,5],[2,3,4,0,1,7,8,9,5,6],[3,4,0,1,2,8,9,5,6,7],
            [4,0,1,2,3,9,5,6,7,8],[5,9,8,7,6,0,4,3,2,1],[6,5,9,8,7,1,0,4,3,2],[7,6,5,9,8,2,1,0,4,3],
            [8,7,6,5,9,3,2,1,0,4],[9,8,7,6,5,4,3,2,1,0]];
        static $p = [[0,1,2,3,4,5,6,7,8,9],[1,5,7,6,2,8,3,0,9,4],[5,8,0,3,7,9,6,1,4,2],[8,9,1,6,0,4,3,5,2,7],
            [9,4,5,3,1,2,6,8,7,0],[4,2,8,6,5,7,3,9,0,1],[2,7,9,3,8,0,6,4,1,5],[7,0,4,6,9,1,3,2,5,8]];
        $check = 0;
        foreach (array_reverse(str_split($number)) as $i => $digit) {
            $check = $d[$check][$p[$i % 8][(int) $digit]];
        }
        return $check === 0;
    }

    private const STATE_CATEGORIES = ['UR', 'EWS', 'BC', 'EBC', 'RCG', 'SC', 'ST'];

    /** Details an old admission upload leaves empty (24 December 2026); every form application has them. */
    private const OLD_RECORD_STUDENT_FIELDS = ['gender', 'date_of_birth', 'mother_name', 'category', 'highest_qualification', 'has_disability', 'economically_weaker_section'];

    /** Bihar reservation fields (5 December 2026); a trainee recorded earlier has them empty and gets them filled in. */
    private const STATE_STUDENT_FIELDS = ['state_reservation_category', 'bihar_domicile'];

    /** Stored Aadhaar tokens may be filled into an existing trainee record when no Aadhaar was recorded before. */
    private const AADHAAR_STUDENT_FIELDS = ['uid_cipher', 'uid_hash', 'uid_last4'];

    /** Student columns added by the final admission form; a trainee recorded earlier has them empty. */
    private const BASELINE_STUDENT_FIELDS = ['perm_address_line', 'perm_village_city', 'perm_block_locality', 'perm_district', 'perm_state', 'perm_pin_code',
        'corr_same_as_permanent', 'corr_address_line', 'corr_village_city', 'corr_block_locality', 'corr_district', 'corr_state', 'corr_pin_code',
        'apaar_id', 'apaar_consent'];

    /** The signed consent form for a minor's APAAR ID (11 December 2026); empty for an adult and for older records. */
    private const APAAR_FORM_FIELDS = ['apaar_consent_form_reference', 'apaar_consent_signed_at', 'apaar_consent_signed_by'];

    /** Student columns added by the admission form update (9 December 2026); a trainee recorded earlier has them empty. */
    private const FORM_V2_STUDENT_FIELDS = ['guardian_name', 'marital_status', 'blood_group', 'nationality', 'religion',
        'aadhaar_not_available', 'alternate_mobile', 'perm_post_office', 'perm_police_station', 'corr_post_office', 'corr_police_station',
        'pwd_category', 'pwd_percentage', 'udid_number', 'bank_account_holder', 'bank_name', 'bank_ifsc', 'bank_account_cipher', 'bank_account_last4'];
}
