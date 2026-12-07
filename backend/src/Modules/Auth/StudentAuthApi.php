<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/../../Core/StudentInstituteResolver.php';

final class StudentAuthApi extends ApiModule
{
    use StudentInstituteResolver;
    /**
     * Student login - uses email/mobile as identifier
     */
    public function login(): never
    {
        $this->security->requireOrigin();
        $body = $this->validatedBody();
        $identifier = strtolower(trim((string) ($body['identifier'] ?? '')));
        $password = $body['password'] ?? null;
        
        if (!is_string($identifier) || $identifier === '' || !is_string($password) || $password === '') {
            ApiResponse::error('INVALID_CREDENTIALS', 'Email/mobile and password are required.', 401);
        }

        if (!PasswordPolicy::isValid($password)) {
            ApiResponse::error('PASSWORD_POLICY_FAILED', 'Password must contain at least 12 characters.', 422);
        }

        $hmacKey = ApiConfig::get('AUTH_HMAC_KEY');
        if ($hmacKey === null || strlen($hmacKey) < 32) {
            throw new RuntimeException('AUTH_HMAC_KEY must contain at least 32 characters.');
        }

        $pdo = $this->db;
        $identifierHash = hash_hmac('sha256', $identifier, $hmacKey, true);
        $ip = $this->security->ipBinary();
        
        // Rate limiting (same as regular login)
        $limiter = $pdo->prepare(
            'SELECT COALESCE(SUM(normalized_identifier_hash = ? AND ip_address <=> ?), 0) AS same_place,
                    COALESCE(SUM(normalized_identifier_hash = ?), 0) AS account,
                    COALESCE(SUM(? IS NOT NULL AND ip_address = ?), 0) AS address
             FROM auth_login_attempts
             WHERE attempted_at >= UTC_TIMESTAMP(6) - INTERVAL 15 MINUTE
               AND (normalized_identifier_hash = ? OR (? IS NOT NULL AND ip_address = ?))
               AND outcome IN (\'BAD_CREDENTIALS\', \'ACCOUNT_BLOCKED\')'
        );
        $limiter->execute([$identifierHash, $ip, $identifierHash, $ip, $ip, $identifierHash, $ip, $ip]);
        $failures = $limiter->fetch();
        if ((int) $failures['same_place'] >= 5 || (int) $failures['account'] >= 20 || (int) $failures['address'] >= 30) {
            $record = $pdo->prepare(
                "INSERT INTO auth_login_attempts (normalized_identifier_hash, attempted_at, outcome, ip_address, user_agent_summary)
                 VALUES (?, UTC_TIMESTAMP(6), 'RATE_LIMITED', ?, ?)"
            );
            $record->execute([$identifierHash, $ip, substr((string) $this->request->header('User-Agent', ''), 0, 255)]);
            ApiResponse::error('LOGIN_RATE_LIMITED', 'Too many login attempts. Try again later.', 429);
        }

        // Find student by email or mobile
        $isEmail = filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false;
        $isMobile = preg_match('/^[6-9][0-9]{9}$/D', $identifier) === 1;
        
        if (!$isEmail && !$isMobile) {
            ApiResponse::error('INVALID_CREDENTIALS', 'Invalid email or mobile number format.', 401);
        }

        $column = $isEmail ? 'email' : 'mobile_number';
        $stmt = $pdo->prepare(
            "SELECT s.id, s.institute_id, s.user_id, u.password_hash, u.status, u.email, u.email_verified_at, u.auth_version, u.must_change_password
             FROM students s
             JOIN users u ON u.id = s.user_id
             WHERE s.$column = ? AND s.institute_id IN (SELECT institute_id FROM user_institute_roles WHERE user_id = u.id AND status = 'ACTIVE')
             LIMIT 1"
        );
        $stmt->execute([$identifier]);
        $row = $stmt->fetch();

        $validPassword = $row && is_string($row['password_hash'])
            ? password_verify($password, $row['password_hash'])
            : password_verify($password, password_hash(bin2hex(random_bytes(16)), PASSWORD_ARGON2ID));

        if (!$row || !$validPassword || $row['status'] !== 'ACTIVE' || $row['email_verified_at'] === null) {
            $outcome = $row && $row['status'] !== 'ACTIVE' ? 'ACCOUNT_BLOCKED' : 'BAD_CREDENTIALS';
            $record = $pdo->prepare(
                'INSERT INTO auth_login_attempts (normalized_identifier_hash, user_id, attempted_at, outcome, ip_address, user_agent_summary)
                 VALUES (?, ?, UTC_TIMESTAMP(6), ?, ?, ?)'
            );
            $record->execute([$identifierHash, $row['user_id'] ?? null, $outcome, $ip, substr((string) $this->request->header('User-Agent', ''), 0, 255)]);
            $this->audit(null, $row['user_id'] ?? null, $row['institute_id'] ?? null, 'STUDENT_LOGIN', 'DENIED');
            ApiResponse::error('INVALID_CREDENTIALS', 'Email/mobile or password is incorrect.', 401);
        }

        // Check if user has STUDENT role in the institute
        $roleCheck = $pdo->prepare(
            "SELECT 1 FROM user_institute_roles uir
             JOIN roles r ON r.id = uir.role_id
             WHERE uir.user_id = ? AND uir.institute_id = ? AND uir.status = 'ACTIVE' AND r.code = 'STUDENT'"
        );
        $roleCheck->execute([$row['user_id'], $row['institute_id']]);
        if (!$roleCheck->fetchColumn()) {
            $record = $pdo->prepare(
                "INSERT INTO auth_login_attempts (normalized_identifier_hash, user_id, attempted_at, outcome, ip_address, user_agent_summary)
                 VALUES (?, ?, UTC_TIMESTAMP(6), 'ACCOUNT_BLOCKED', ?, ?)"
            );
            $record->execute([$identifierHash, $row['user_id'], $ip, substr((string) $this->request->header('User-Agent', ''), 0, 255)]);
            ApiResponse::error('STUDENT_ROLE_REQUIRED', 'Student access not configured for this institute.', 403);
        }

        if (password_needs_rehash($row['password_hash'], PASSWORD_ARGON2ID)) {
            $rehash = $pdo->prepare('UPDATE users SET password_hash = ?, password_changed_at = UTC_TIMESTAMP(6) WHERE id = ?');
            $rehash->execute([password_hash($password, PASSWORD_ARGON2ID), $row['user_id']]);
        }

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $idleExpiry = $now->modify('+30 minutes');
        $absoluteExpiry = $now->modify('+12 hours');
        $pdo->beginTransaction();
        try {
            $insert = $pdo->prepare(
                'INSERT INTO auth_sessions (user_id, token_hash, auth_version, created_at, last_seen_at, expires_at, absolute_expires_at, user_agent_summary, ip_address)
                 VALUES (?, UNHEX(?), ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6), ?, ?, ?, ?)'
            );
            $insert->execute([
                $row['user_id'], hash('sha256', $token), $row['auth_version'],
                $idleExpiry->format('Y-m-d H:i:s.u'), $absoluteExpiry->format('Y-m-d H:i:s.u'),
                substr((string) $this->request->header('User-Agent', ''), 0, 255), $ip,
            ]);
            $success = $pdo->prepare(
                "INSERT INTO auth_login_attempts (normalized_identifier_hash, user_id, attempted_at, outcome, ip_address, user_agent_summary)
                 VALUES (?, ?, UTC_TIMESTAMP(6), 'SUCCESS', ?, ?)"
            );
            $success->execute([$identifierHash, $row['user_id'], $ip, substr((string) $this->request->header('User-Agent', ''), 0, 255)]);
            $pdo->prepare('UPDATE users SET last_login_at = UTC_TIMESTAMP(6) WHERE id = ?')->execute([$row['user_id']]);
            $this->audit($row['user_id'], $row['user_id'], $row['institute_id'], 'STUDENT_LOGIN', 'SUCCESS');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }

        $this->security->setSessionCookie($token, $absoluteExpiry->getTimestamp());
        ApiResponse::json(['user' => [
            'id' => (int) $row['user_id'],
            'email' => $row['email'],
            'student_id' => (int) $row['id'],
            'institute_id' => (int) $row['institute_id'],
            'must_change_password' => (bool) $row['must_change_password'],
        ]]);
    }

    public function getStudentProfile(array $session): never
    {
        $studentId = $this->request->integerQuery('student_id');
        $instituteId = $this->getStudentInstituteId($this->db, $session['user_id']);
        $studentId = $this->getStudentId($this->db, $session['user_id'], $studentId);
        $this->verifyStudentInInstitute($this->db, $studentId, $instituteId);

        $this->audit($session['user_id'], null, $instituteId, 'STUDENT_PROFILE_VIEW', 'SUCCESS');
        
        // Get student details with related data
        $stmt = $this->db->prepare("
            SELECT s.*, i.official_name as institute_name, i.mis_code,
                   e.id as enrollment_id, e.status as enrollment_status,
                   a.admission_status, a.application_number, a.portal_status, a.prn,
                   b.batch_code, b.status as batch_status,
                   t.trade_name, t.duration_months
            FROM students s
            JOIN institutes i ON i.id = s.institute_id
            LEFT JOIN enrollments e ON e.student_id = s.id AND e.institute_id = s.institute_id AND e.status = 'ACTIVE'
            LEFT JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
            LEFT JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
            LEFT JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
            LEFT JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
            LEFT JOIN cts_trades t ON t.id = u.cts_trade_id
            WHERE s.id = ? AND s.institute_id = ?
        ");
        $stmt->execute([$studentId, $instituteId]);
        $student = $stmt->fetch();
        if (!$student) {
            ApiResponse::error('STUDENT_NOT_FOUND', 'Student not found.', 404);
        }

        // Mask Aadhaar
        $student['uid_masked'] = $student['uid_last4'] ? 'XXXX XXXX ' . $student['uid_last4'] : 'Not given';
        
        ApiResponse::json(['data' => $student]);
    }
}