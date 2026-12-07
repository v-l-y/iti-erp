<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';

final class ApaarConsentApi extends ApiModule
{
    public function listConsentForms(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'admission.view');
        $studentId = $this->request->integerQuery('student_id');
        $admissionId = $this->request->integerQuery('admission_id');
        $verified = $this->request->query('verified');
        
        $where = ['cf.institute_id = ?'];
        $params = [$instituteId];
        
        if ($studentId) { $where[] = 'cf.student_id = ?'; $params[] = $studentId; }
        if ($admissionId) { $where[] = 'cf.admission_id = ?'; $params[] = $admissionId; }
        if ($verified !== null && $verified !== '') { 
            $where[] = 'cf.verified = ?'; 
            $params[] = $verified === 'true' ? 1 : 0; 
        }
        
        $sql = "SELECT cf.id, cf.form_type, cf.reference_number, cf.file_path, cf.signed_by_name, cf.signed_by_relation,
                       cf.signed_at, cf.verified, cf.verified_at, v.username AS verified_by_username,
                       s.full_name AS student_name, a.application_number
                FROM apaar_consent_forms cf
                JOIN students s ON s.id = cf.student_id
                LEFT JOIN admissions a ON a.id = cf.admission_id
                LEFT JOIN users v ON v.id = cf.verified_by
                WHERE " . implode(' AND ', $where) . "
                ORDER BY cf.created_at DESC";
        
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function createConsentForm(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.manage');
        
        $body = $this->validatedBody();
        $studentId = filter_var($body['student_id'] ?? null, FILTER_VALIDATE_INT);
        $admissionId = $body['admission_id'] ?? null;
        $admissionId = $admissionId !== '' && $admissionId !== null ? filter_var($admissionId, FILTER_VALIDATE_INT) : null;
        $formType = $body['form_type'] ?? null;
        $referenceNumber = trim((string) ($body['reference_number'] ?? ''));
        $filePath = $body['file_path'] ?? null;
        $filePath = $filePath !== '' ? trim($filePath) : null;
        $signedByName = trim((string) ($body['signed_by_name'] ?? ''));
        $signedByRelation = $body['signed_by_relation'] ?? null;
        $signedAt = $body['signed_at'] ?? null;
        $notes = $body['notes'] ?? null;
        $notes = $notes !== '' ? trim($notes) : null;
        
        if (!$studentId
            || !in_array($formType, ['PARENT_CONSENT','GUARDIAN_CONSENT','SELF_CONSENT'], true)
            || $referenceNumber === '' || strlen($referenceNumber) > 200
            || ($filePath !== null && strlen($filePath) > 500)
            || $signedByName === '' || strlen($signedByName) > 100
            || !in_array($signedByRelation, ['FATHER','MOTHER','GUARDIAN','SELF'], true)
            || !DateValue::isValid($signedAt)) {
            ApiResponse::error('VALIDATION_FAILED', 'APAAR consent form details are invalid.', 422);
        }
        
        // Validate student belongs to institute
        $studentCheck = $this->db->prepare("SELECT id FROM students WHERE id = ? AND institute_id = ?");
        $studentCheck->execute([$studentId, $instituteId]);
        if (!$studentCheck->fetchColumn()) {
            ApiResponse::error('STUDENT_NOT_FOUND', 'Student not found in this institute.', 404);
        }
        
        // Validate admission if provided
        if ($admissionId) {
            $admCheck = $this->db->prepare("SELECT id FROM admissions WHERE id = ? AND institute_id = ? AND student_id = ?");
            $admCheck->execute([$admissionId, $instituteId, $studentId]);
            if (!$admCheck->fetchColumn()) {
                ApiResponse::error('ADMISSION_NOT_FOUND', 'Admission not found for this student.', 404);
            }
        }
        
        // Check if APAAR ID exists for student
        $apaarCheck = $this->db->prepare("SELECT apaar_id FROM students WHERE id = ? AND institute_id = ?");
        $apaarCheck->execute([$studentId, $instituteId]);
        $apaar = $apaarCheck->fetchColumn();
        if (!$apaar) {
            ApiResponse::error('APAAR_ID_REQUIRED', 'Student must have an APAAR ID before consent form can be recorded.', 422);
        }
        
        // Check student age - consent form required for minors
        $dobCheck = $this->db->prepare("SELECT date_of_birth FROM students WHERE id = ? AND institute_id = ?");
        $dobCheck->execute([$studentId, $instituteId]);
        $dob = $dobCheck->fetchColumn();
        $age = 0;
        if ($dob) {
            $birthDate = new DateTime($dob);
            $today = new DateTime();
            $age = $today->diff($birthDate)->y;
        }
        
        // For minors (< 18), consent form is mandatory when APAAR ID exists
        $isMinor = $age < 18;
        
        try {
            $stmt = $this->db->prepare(
                "INSERT INTO apaar_consent_forms 
                 (institute_id, student_id, admission_id, form_type, reference_number, file_path,
                  signed_by_name, signed_by_relation, signed_at, notes, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $instituteId, $studentId, $admissionId, $formType, $referenceNumber, $filePath,
                $signedByName, $signedByRelation, $signedAt, $notes, $session['user_id']
            ]);
            $consentId = (int) $this->db->lastInsertId();
        } catch (PDOException $error) {
            if ((string) $error->getCode() === '23000') {
                ApiResponse::error('CONSENT_EXISTS', 'Consent form of this type already exists for this student/admission.', 409);
            }
            throw $error;
        }
        
        // Update student record
        $this->db->prepare(
            "UPDATE students SET apaar_consent_form_attached = TRUE, apaar_consent_form_reference = ?, 
             apaar_consent_signed_at = ?, apaar_consent_signed_by = ? WHERE id = ? AND institute_id = ?"
        )->execute([$referenceNumber, $signedAt, $formType === 'SELF_CONSENT' ? 'SELF' : ($formType === 'PARENT_CONSENT' ? 'PARENT' : 'GUARDIAN'), $studentId, $instituteId]);
        
        $this->audit((int) $session['user_id'], null, $instituteId, 'APAAR_CONSENT_FORM_CREATED', 'SUCCESS');
        ApiResponse::json(['id' => $consentId, 'is_minor' => $isMinor], 201);
    }

    public function verifyConsentForm(array $session, int $instituteId, int $consentId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'admission.review');
        
        $body = $this->validatedBody();
        $verified = (bool) ($body['verified'] ?? false);
        
        $stmt = $this->db->prepare(
            "SELECT cf.id, cf.student_id, cf.admission_id FROM apaar_consent_forms cf WHERE cf.id = ? AND cf.institute_id = ? FOR UPDATE"
        );
        $stmt->execute([$consentId, $instituteId]);
        $consent = $stmt->fetch();
        if (!$consent) {
            ApiResponse::error('CONSENT_NOT_FOUND', 'Consent form not found.', 404);
        }
        
        if ($verified) {
            $this->db->prepare(
                "UPDATE apaar_consent_forms SET verified = TRUE, verified_by = ?, verified_at = UTC_TIMESTAMP() WHERE id = ?"
            )->execute([$session['user_id'], $consentId]);
            
            // Update admission record
            if ($consent['admission_id']) {
                $this->db->prepare(
                    "UPDATE admissions SET apaar_consent_form_verified = TRUE, 
                     apaar_consent_form_verified_by = ?, apaar_consent_form_verified_at = UTC_TIMESTAMP() 
                     WHERE id = ? AND institute_id = ?"
                )->execute([$session['user_id'], $consent['admission_id'], $instituteId]);
            }
            
            $this->audit((int) $session['user_id'], null, $instituteId, 'APAAR_CONSENT_FORM_VERIFIED', 'SUCCESS');
        } else {
            // Unverify
            $this->db->prepare(
                "UPDATE apaar_consent_forms SET verified = FALSE, verified_by = NULL, verified_at = NULL WHERE id = ?"
            )->execute([$consentId]);
            
            if ($consent['admission_id']) {
                $this->db->prepare(
                    "UPDATE admissions SET apaar_consent_form_verified = FALSE, 
                     apaar_consent_form_verified_by = NULL, apaar_consent_form_verified_at = NULL 
                     WHERE id = ? AND institute_id = ?"
                )->execute([$consent['admission_id'], $instituteId]);
            }
            
            $this->audit((int) $session['user_id'], null, $instituteId, 'APAAR_CONSENT_FORM_UNVERIFIED', 'SUCCESS');
        }
        
        ApiResponse::json(['ok' => true, 'verified' => $verified]);
    }

    public function apaarConsentRoutes(string $method, string $path, ?array $session): bool
    {
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/apaar-consent-forms$#', $path, $matches) === 1) {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $instituteId = (int) $matches[1];
            if ($method === 'GET') { $this->listConsentForms($session, $instituteId); }
            if ($method === 'POST') { $this->createConsentForm($session, $instituteId); }
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/apaar-consent-forms/([1-9][0-9]*)/verify$#', $path, $matches) === 1 && $method === 'POST') {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $this->verifyConsentForm($session, (int) $matches[1], (int) $matches[2]);
        }
        
        return false;
    }
}