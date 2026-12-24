<?php
declare(strict_types=1);

require_once __DIR__ . '/InstituteOperationsApi.php';
require_once __DIR__ . '/../../Core/EmailService.php';

final class MembershipApi extends ApiModule
{
    public function membershipList(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'users.manage');
        $stmt = $this->db->prepare(
            "SELECT m.id, u.id AS user_id, u.username, u.email, r.code AS role,
                    m.status, m.granted_at
             FROM user_institute_roles m
             JOIN users u ON u.id = m.user_id
             JOIN roles r ON r.id = m.role_id
             WHERE m.institute_id = ? AND m.status = 'ACTIVE'
             ORDER BY r.code, u.username, u.email"
        );
        $stmt->execute([$instituteId]);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function membershipGrant(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $access = $this->authorizeInstitute($session, $instituteId, 'users.manage');
        if ($access['role'] !== 'PRINCIPAL') {
            ApiResponse::error('PRINCIPAL_REQUIRED', 'Only this institute Principal can create an Administrator account.', 403);
        }
        $this->security->requireStepUp($session);
        $body = $this->validatedBody();
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        $username = strtolower(trim((string) ($body['username'] ?? '')));
        $temporaryPassword = $body['temporary_password'] ?? null;
        $permissions = $body['permissions'] ?? null;
        $validPermissionList = is_array($permissions) && $permissions !== []
            && count(array_filter($permissions, static fn(mixed $permission): bool =>
                is_string($permission) && in_array($permission, PermissionPolicy::ADMINISTRATOR, true)
            )) === count($permissions);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 191
            || preg_match('/\A[a-z0-9][a-z0-9_]{2,49}\z/', $username) !== 1
            || !PasswordPolicy::isValid($temporaryPassword)
            || !$validPermissionList
            || count($permissions) !== count(array_unique($permissions))
            || !in_array('institute.view', $permissions, true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Enter a valid email, username, temporary password (at least 12 characters), and permission list including institute.view.', 422);
        }

        $pdo = $this->db;
        $emailSent = false;
        $pdo->beginTransaction();
        try {
            // Serialize Administrator creation per institute so simultaneous requests
            // cannot both pass the one-active-Administrator check.
            $instituteLock = $pdo->prepare("SELECT id FROM institutes WHERE id = ? AND status = 'ACTIVE' FOR UPDATE");
            $instituteLock->execute([$instituteId]);
            if (!$instituteLock->fetchColumn()) {
                ApiResponse::error('INSTITUTE_NOT_FOUND', 'Active institute was not found.', 404);
            }

            $role = $pdo->query("SELECT id FROM roles WHERE code = 'ADMINISTRATOR' AND status = 'ACTIVE' LIMIT 1")->fetchColumn();
            if (!$role) throw new RuntimeException('The ADMINISTRATOR role is not provisioned.');
            $activeAdministrator = $pdo->prepare(
                "SELECT u.username FROM user_institute_roles m
                 JOIN users u ON u.id = m.user_id
                 WHERE m.institute_id = ? AND m.role_id = ? AND m.status = 'ACTIVE'
                 FOR UPDATE"
            );
            $activeAdministrator->execute([$instituteId, $role]);
            $currentAdministrators = $activeAdministrator->fetchAll(PDO::FETCH_COLUMN);
            if ($currentAdministrators !== []) {
                $pdo->rollBack();
                ApiResponse::error(
                    'ADMINISTRATOR_ALREADY_ACTIVE',
                    'Active Administrator account(s) already exist: ' . implode(', ', $currentAdministrators)
                        . '. Deactivate all active Administrator accounts before creating another one.',
                    409
                );
            }

            $existing = $pdo->prepare('SELECT id FROM users WHERE email = ? OR username = ? FOR UPDATE');
            $existing->execute([$email, $username]);
            if ($existing->fetch()) {
                throw new RuntimeException('Email or username is already registered.');
            }
            $insertUser = $pdo->prepare(
                "INSERT INTO users (username, email, password_hash, status, must_change_password, email_verified_at, password_changed_at)
                 VALUES (?, ?, ?, 'ACTIVE', 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
            );
            $insertUser->execute([$username, $email, password_hash($temporaryPassword, PASSWORD_ARGON2ID)]);
            $userId = (int) $pdo->lastInsertId();
            $insert = $pdo->prepare("INSERT INTO user_institute_roles (user_id,institute_id,role_id,status,granted_by,granted_at) VALUES (?,?,?,'ACTIVE',?,UTC_TIMESTAMP(6))");
            $insert->execute([$userId,$instituteId,$role,$session['user_id']]);
            $membershipId = (int)$pdo->lastInsertId();
            $grantPermission = $pdo->prepare(
                'INSERT INTO user_institute_permissions (membership_id, permission_code, granted_by, granted_at)
                 VALUES (?, ?, ?, UTC_TIMESTAMP(6))'
            );
            foreach ($permissions as $permission) {
                $grantPermission->execute([$membershipId, $permission, $session['user_id']]);
            }
            $this->audit((int)$session['user_id'],(int)$userId,$instituteId,'ADMINISTRATOR_CREATED','SUCCESS');
            $pdo->commit();

            // Send invitation email (fire-and-forget). The plain password is never stored or logged.
            try {
                $emailService = EmailService::getInstance();
                if ($emailService->isConfigured()) {
                    $loginUrl = EmailService::appUrl() . '/login';
                    $instituteName = $pdo->prepare('SELECT official_name FROM institutes WHERE id = ?');
                    $instituteName->execute([$instituteId]);
                    $emailSent = $emailService->sendAdministratorInvitation($email, $username, $username, $temporaryPassword, $loginUrl, $instituteName->fetchColumn() ?: null);
                    $this->recordAccountEmail($userId, $email, $username, $emailSent ? null : (string) $emailService->failure()['error'], (int) $session['user_id']);
                }
            } catch (Throwable $error) {
                $emailSent = false;
                error_log('Administrator account email failed: ' . $error->getMessage());
            }
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string)$error->getCode() === '23000') ApiResponse::error('ACCOUNT_CONFLICT','Email or username is already registered.',409);
            throw $error;
        } catch (RuntimeException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($error->getMessage() === 'Email or username is already registered.') {
                ApiResponse::error('ACCOUNT_CONFLICT', $error->getMessage(), 409);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json([
            'id' => $membershipId,
            'user_id' => $userId,
            'role' => 'ADMINISTRATOR',
            'status' => 'ACTIVE',
            'must_change_password' => true,
            'email_sent' => $emailSent,
        ], 201);
    }

    public function createStudentUser(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        // The Principal holds this through the users.manage legacy mapping; an Administrator needs the grant.
        $this->authorizeInstitute($session, $instituteId, 'student.accounts.manage');
        $this->security->requireStepUp($session);
        $body = $this->validatedBody();
        // Email and temporary_password sent by older clients are deliberately ignored. The login email
        // is always the trainee's registered email and no caller-chosen password is ever set.
        $username = strtolower(trim((string) ($body['username'] ?? '')));
        $applicationNumber = strtoupper(trim((string) ($body['application_number'] ?? '')));
        $permissions = $body['permissions'] ?? null;
        $validPermissionList = is_array($permissions) && $permissions !== []
            && count(array_filter($permissions, static fn(mixed $permission): bool =>
                is_string($permission) && in_array($permission, PermissionPolicy::STUDENT, true)
            )) === count($permissions);
        if (preg_match('/\A[a-z0-9][a-z0-9_]{2,49}\z/', $username) !== 1
            || !$validPermissionList
            || count($permissions) !== count(array_unique($permissions))
            || !in_array('student.profile.view', $permissions, true)
            || $applicationNumber === ''
            || strlen($applicationNumber) > 60
            || preg_match('/\A[A-Z0-9\/_-]+\z/', $applicationNumber) !== 1) {
            ApiResponse::error('VALIDATION_FAILED', 'Enter a valid username, the admission application number, and a student permission list including student.profile.view.', 422);
        }

        if (!EmailService::getInstance()->isConfigured()) {
            ApiResponse::error('EMAIL_NOT_SENT', 'Email sending is not set up on the server, so no student login was created.', 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $instituteLock = $pdo->prepare("SELECT id FROM institutes WHERE id = ? AND status = 'ACTIVE' FOR UPDATE");
            $instituteLock->execute([$instituteId]);
            if (!$instituteLock->fetchColumn()) {
                ApiResponse::error('INSTITUTE_NOT_FOUND', 'Active institute was not found.', 404);
            }

            $role = $pdo->query("SELECT id FROM roles WHERE code = 'STUDENT' AND status = 'ACTIVE' LIMIT 1")->fetchColumn();
            if (!$role) throw new RuntimeException('The STUDENT role is not provisioned.');

            // A student login can only be created from the admission application number. Its email is
            // taken from the trainee record, never from the request.
            $findAdmission = $pdo->prepare(
                'SELECT a.student_id, a.admission_status, s.email AS student_email,
                        s.full_name AS student_name, s.user_id AS student_user_id
                 FROM admissions a
                 JOIN students s ON s.id = a.student_id AND s.institute_id = a.institute_id
                 WHERE a.institute_id = ? AND a.application_number = ?
                 ORDER BY a.id LIMIT 1 FOR UPDATE'
            );
            $findAdmission->execute([$instituteId, $applicationNumber]);
            $admission = $findAdmission->fetch();
            if (!$admission) {
                $pdo->rollBack();
                ApiResponse::error(
                    'STUDENT_NOT_FOUND',
                    'No admission in this institute matches that application number.',
                    404
                );
            }
            if ($admission['admission_status'] !== 'APPROVED') {
                $pdo->rollBack();
                ApiResponse::error(
                    'ADMISSION_NOT_APPROVED',
                    'Only an approved admission can be given a student login. Approve the admission first.',
                    422
                );
            }
            $studentId = (int) $admission['student_id'];
            if ($admission['student_user_id'] !== null) {
                $pdo->rollBack();
                ApiResponse::error('ACCOUNT_CONFLICT', 'That trainee already has a login. If it was never activated, send the activation link again.', 409);
            }

            $email = strtolower(trim((string) $admission['student_email']));
            if ($email === '' || strlen($email) > 191 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $pdo->rollBack();
                ApiResponse::error(
                    'TRAINEE_EMAIL_REQUIRED',
                    'The trainee record needs a valid registered email before a student login can be created.',
                    422
                );
            }

            $existing = $pdo->prepare('SELECT id FROM users WHERE email = ? OR username = ? FOR UPDATE');
            $existing->execute([$email, $username]);
            if ($existing->fetch()) {
                throw new RuntimeException('Email or username is already registered.');
            }
            $insertUser = $pdo->prepare(
                "INSERT INTO users (username, email, status, must_change_password, password_changed_at)
                 VALUES (?, ?, 'INVITED', 0, NULL)"
            );
            $insertUser->execute([$username, $email]);
            $userId = (int) $pdo->lastInsertId();
            $insert = $pdo->prepare("INSERT INTO user_institute_roles (user_id,institute_id,role_id,status,granted_by,granted_at) VALUES (?,?,?,'ACTIVE',?,UTC_TIMESTAMP(6))");
            $insert->execute([$userId,$instituteId,$role,$session['user_id']]);
            $membershipId = (int)$pdo->lastInsertId();
            $grantPermission = $pdo->prepare(
                'INSERT INTO user_institute_permissions (membership_id, permission_code, granted_by, granted_at)
                 VALUES (?, ?, ?, UTC_TIMESTAMP(6))'
            );
            foreach ($permissions as $permission) {
                $grantPermission->execute([$membershipId, $permission, $session['user_id']]);
            }

            $linkStudent = $pdo->prepare(
                'UPDATE students SET user_id = ? WHERE id = ? AND institute_id = ? AND user_id IS NULL'
            );
            $linkStudent->execute([$userId, $studentId, $instituteId]);
            if ($linkStudent->rowCount() !== 1) {
                $pdo->rollBack();
                ApiResponse::error('ACCOUNT_CONFLICT', 'That trainee is already linked to another login.', 409);
            }

            $this->queueStudentActivation($instituteId, $userId, $email, (string) (($admission['student_name'] ?? '') ?: $username));
            $this->audit((int)$session['user_id'],(int)$userId,$instituteId,'STUDENT_CREATED','SUCCESS');

            // The account is created together with a queued activation email; synchronous SMTP never
            // runs while this transaction holds the institute and user locks.
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string)$error->getCode() === '23000') ApiResponse::error('ACCOUNT_CONFLICT','Email or username is already registered.',409);
            throw $error;
        } catch (RuntimeException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($error->getMessage() === 'Email or username is already registered.') {
                ApiResponse::error('ACCOUNT_CONFLICT', $error->getMessage(), 409);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json([
            'id' => $membershipId,
            'user_id' => $userId,
            'student_id' => $studentId,
            'role' => 'STUDENT',
            'status' => 'INVITED',
            'email_queued' => true,
        ], 201);
    }

    /**
     * Sends a new activation link for a student login that was created but never activated (link expired, email
     * lost, or the registered email corrected since). The username and permissions stay as they were created.
     */
    public function resendStudentActivation(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $access = $this->authorizeInstitute($session, $instituteId, 'student.accounts.manage');
        $this->security->requireStepUp($session);
        $applicationNumber = strtoupper(trim((string) ($this->validatedBody()['application_number'] ?? '')));
        if ($applicationNumber === '' || strlen($applicationNumber) > 60 || preg_match('/\A[A-Z0-9\/_-]+\z/', $applicationNumber) !== 1) {
            ApiResponse::error('VALIDATION_FAILED', 'Enter the admission application number.', 422);
        }
        if (!EmailService::getInstance()->isConfigured()) {
            ApiResponse::error('EMAIL_NOT_SENT', 'Email sending is not set up on the server, so no activation link was sent.', 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $find = $pdo->prepare(
                "SELECT s.email, s.full_name, s.user_id, a.admission_status
                 FROM admissions a
                 JOIN students s ON s.id = a.student_id AND s.institute_id = a.institute_id
                 WHERE a.institute_id = ? AND a.application_number = ?
                 ORDER BY a.id LIMIT 1 FOR UPDATE"
            );
            $find->execute([$instituteId, $applicationNumber]);
            $trainee = $find->fetch();
            if (!$trainee || $trainee['user_id'] === null) {
                $pdo->rollBack();
                ApiResponse::error('STUDENT_LOGIN_NOT_FOUND', 'No student login has been created for that application number.', 404);
            }
            if ($trainee['admission_status'] !== 'APPROVED') {
                $pdo->rollBack();
                ApiResponse::error('ADMISSION_NOT_APPROVED', 'Only an approved admission can be given a student login.', 422);
            }
            $userId = (int) $trainee['user_id'];
            $userQuery = $pdo->prepare('SELECT username, email, status FROM users WHERE id = ? FOR UPDATE');
            $userQuery->execute([$userId]);
            $user = $userQuery->fetch();
            if (!$user || $user['status'] !== 'INVITED') {
                $pdo->rollBack();
                ApiResponse::error('STUDENT_LOGIN_ALREADY_ACTIVE', 'This student login is already activated. The trainee can use Forgot password on the login page.', 409);
            }
            $email = strtolower(trim((string) $trainee['email']));
            if ($email === '' || strlen($email) > 191 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $pdo->rollBack();
                ApiResponse::error('TRAINEE_EMAIL_REQUIRED', 'The trainee record needs a valid registered email before the activation link can be sent.', 422);
            }

            $membershipQuery = $pdo->prepare(
                "SELECT m.id, m.status, m.role_id FROM user_institute_roles m
                 JOIN roles r ON r.id = m.role_id AND r.code = 'STUDENT' AND r.status = 'ACTIVE'
                 WHERE m.user_id = ? AND m.institute_id = ? ORDER BY m.id DESC LIMIT 1 FOR UPDATE"
            );
            $membershipQuery->execute([$userId, $instituteId]);
            $membership = $membershipQuery->fetch();
            if (!$membership) {
                throw new RuntimeException('The student login has no STUDENT membership in this institute.');
            }
            if ($membership['status'] !== 'ACTIVE') {
                // Revoking access is the Principal's decision, so only the Principal gives it back.
                if ($access['role'] !== 'PRINCIPAL') {
                    $pdo->rollBack();
                    ApiResponse::error('PRINCIPAL_REQUIRED', 'The Principal removed this student access. Only the Principal can give it back.', 403);
                }
                $pdo->prepare(
                    "INSERT INTO user_institute_roles (user_id, institute_id, role_id, status, granted_by, granted_at)
                     VALUES (?, ?, ?, 'ACTIVE', ?, UTC_TIMESTAMP(6))"
                )->execute([$userId, $instituteId, $membership['role_id'], $session['user_id']]);
                $newMembershipId = (int) $pdo->lastInsertId();
                $pdo->prepare(
                    'INSERT INTO user_institute_permissions (membership_id, permission_code, granted_by, granted_at)
                     SELECT ?, permission_code, ?, UTC_TIMESTAMP(6) FROM user_institute_permissions
                     WHERE membership_id = ? AND revoked_at IS NULL'
                )->execute([$newMembershipId, $session['user_id'], $membership['id']]);
            }

            if ($email !== strtolower((string) $user['email'])) {
                $pdo->prepare("UPDATE users SET email = ? WHERE id = ? AND status = 'INVITED'")->execute([$email, $userId]);
            }
            $pdo->prepare(
                "UPDATE password_reset_tokens SET invalidated_at = UTC_TIMESTAMP(6)
                 WHERE user_id = ? AND token_purpose = 'INVITATION' AND consumed_at IS NULL AND invalidated_at IS NULL"
            )->execute([$userId]);
            $pdo->prepare(
                "UPDATE email_outbox SET status = 'CANCELLED', token = NULL, last_error = 'Superseded by a newer activation link'
                 WHERE user_id = ? AND kind = 'STUDENT_ACTIVATION' AND status = 'PENDING'"
            )->execute([$userId]);
            $this->queueStudentActivation($instituteId, $userId, $email, (string) ($trainee['full_name'] ?: $user['username']));
            $this->audit((int) $session['user_id'], $userId, $instituteId, 'STUDENT_ACTIVATION_RESENT', 'SUCCESS');
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') {
                ApiResponse::error('ACCOUNT_CONFLICT', 'The trainee email already belongs to another account. Correct it in the application first.', 409);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['username' => $user['username'], 'email' => $email, 'status' => 'INVITED', 'email_queued' => true]);
    }

    /** Issues an activation token and queues its email. Call inside the transaction that holds the user row. */
    private function queueStudentActivation(int $instituteId, int $userId, string $email, string $recipientName): void
    {
        $pdo = $this->db;
        // Single-use 24-hour activation token. Only its hash is stored; the raw token exists only
        // long enough to be queued for the outbox worker to place in the trainee's activation email.
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $issueToken = $pdo->prepare(
            "INSERT INTO password_reset_tokens (user_id, token_purpose, token_hash, created_at, expires_at)
             VALUES (?, 'INVITATION', UNHEX(?), UTC_TIMESTAMP(6), UTC_TIMESTAMP(6) + INTERVAL 24 HOUR)"
        );
        $issueToken->execute([$userId, hash('sha256', $token)]);

        $instituteNameStmt = $pdo->prepare('SELECT official_name FROM institutes WHERE id = ?');
        $instituteNameStmt->execute([$instituteId]);
        $instituteName = (string) ($instituteNameStmt->fetchColumn() ?: '');
        $queueEmail = $pdo->prepare(
            "INSERT INTO email_outbox (kind, user_id, recipient_email, recipient_name, institute_name, token, expires_at)
             VALUES ('STUDENT_ACTIVATION', ?, ?, ?, ?, ?, UTC_TIMESTAMP(6) + INTERVAL 24 HOUR)"
        );
        $queueEmail->execute([
            $userId,
            $email,
            $recipientName,
            $instituteName !== '' ? $instituteName : null,
            OutboxTokens::encrypt($token),
        ]);
    }

    public function membershipPermissions(array $session, int $instituteId, int $membershipId): never
    {
        $access = $this->authorizeInstitute($session, $instituteId, 'users.manage');
        if ($access['role'] !== 'PRINCIPAL') {
            ApiResponse::error('PRINCIPAL_REQUIRED', 'Only this institute Principal can manage membership permissions.', 403);
        }
        $this->activeManagedMembership($instituteId, $membershipId);
        ApiResponse::json(['permissions' => $this->activePermissions($membershipId)]);
    }

    public function membershipPermissionsUpdate(array $session, int $instituteId, int $membershipId): never
    {
        $this->security->csrfGuard($session);
        $access = $this->authorizeInstitute($session, $instituteId, 'users.manage');
        if ($access['role'] !== 'PRINCIPAL') {
            ApiResponse::error('PRINCIPAL_REQUIRED', 'Only this institute Principal can manage membership permissions.', 403);
        }
        $this->security->requireStepUp($session);

        $target = $this->activeManagedMembership($instituteId, $membershipId);
        $role = $target['role'];
        $body = $this->validatedBody();
        $permissions = $body['permissions'] ?? null;
        $allowed = $role === 'STUDENT' ? PermissionPolicy::STUDENT : PermissionPolicy::ADMINISTRATOR;
        $required = $role === 'STUDENT' ? 'student.profile.view' : 'institute.view';
        $validPermissionList = is_array($permissions) && $permissions !== []
            && count(array_filter($permissions, static fn(mixed $permission): bool =>
                is_string($permission) && in_array($permission, $allowed, true)
            )) === count($permissions);
        if (!$validPermissionList || count($permissions) !== count(array_unique($permissions))
            || !in_array($required, $permissions, true)) {
            ApiResponse::error('VALIDATION_FAILED', $role === 'STUDENT'
                ? 'Select valid student permissions, including student.profile.view.'
                : 'Select valid permissions, including institute.view.', 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $targetStmt = $pdo->prepare(
                "SELECT m.id, m.user_id, r.code AS role
                 FROM user_institute_roles m
                 JOIN roles r ON r.id = m.role_id AND r.code IN ('ADMINISTRATOR', 'STUDENT') AND r.status = 'ACTIVE'
                 WHERE m.id = ? AND m.institute_id = ? AND m.status = 'ACTIVE'
                 FOR UPDATE"
            );
            $targetStmt->execute([$membershipId, $instituteId]);
            $locked = $targetStmt->fetch(PDO::FETCH_ASSOC);
            if (!$locked || $locked['role'] !== $role) {
                $pdo->rollBack();
                ApiResponse::error('MEMBERSHIP_NOT_FOUND', 'Active Administrator or Student membership was not found.', 404);
            }
            $current = $pdo->prepare(
                'SELECT permission_code FROM user_institute_permissions
                 WHERE membership_id = ? AND revoked_at IS NULL FOR UPDATE'
            );
            $current->execute([$membershipId]);
            $currentPermissions = $current->fetchAll(PDO::FETCH_COLUMN);
            $toRevoke = array_values(array_diff($currentPermissions, $permissions));
            if ($toRevoke !== []) {
                $marks = implode(',', array_fill(0, count($toRevoke), '?'));
                $revoke = $pdo->prepare(
                    "UPDATE user_institute_permissions
                     SET revoked_at = UTC_TIMESTAMP(6), revoked_by = ?
                     WHERE membership_id = ? AND revoked_at IS NULL AND permission_code IN ({$marks})"
                );
                $revoke->execute([$session['user_id'], $membershipId, ...$toRevoke]);
            }
            $insert = $pdo->prepare(
                'INSERT INTO user_institute_permissions (membership_id, permission_code, granted_by, granted_at)
                 VALUES (?, ?, ?, UTC_TIMESTAMP(6))'
            );
            foreach (array_diff($permissions, $currentPermissions) as $permission) {
                $insert->execute([$membershipId, $permission, $session['user_id']]);
            }
            $this->audit((int) $session['user_id'], (int) $locked['user_id'], $instituteId, 'MEMBERSHIP_PERMISSIONS_UPDATED', 'SUCCESS');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }

        ApiResponse::json(['ok' => true, 'permissions' => $permissions]);
    }

    /** @return array{id:int, user_id:int, role:string} */
    private function activeManagedMembership(int $instituteId, int $membershipId): array
    {
        $query = $this->db->prepare(
            "SELECT m.id, m.user_id, r.code AS role FROM user_institute_roles m
             JOIN roles r ON r.id = m.role_id AND r.code IN ('ADMINISTRATOR', 'STUDENT') AND r.status = 'ACTIVE'
             WHERE m.id = ? AND m.institute_id = ? AND m.status = 'ACTIVE'"
        );
        $query->execute([$membershipId, $instituteId]);
        $target = $query->fetch();
        if (!$target) {
            ApiResponse::error('MEMBERSHIP_NOT_FOUND', 'Active Administrator or Student membership was not found.', 404);
        }
        return ['id' => (int) $target['id'], 'user_id' => (int) $target['user_id'], 'role' => (string) $target['role']];
    }

    private function activePermissions(int $membershipId): array
    {
        $query = $this->db->prepare(
            'SELECT permission_code FROM user_institute_permissions
             WHERE membership_id = ? AND revoked_at IS NULL ORDER BY permission_code'
        );
        $query->execute([$membershipId]);
        return array_column($query->fetchAll(), 'permission_code');
    }

    public function principalInvitation(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $access = $this->authorizeInstitute($session, $instituteId, 'users.manage');
        if ($access['role'] !== 'PRINCIPAL') {
            ApiResponse::error('ADMINISTRATOR_REQUIRED', 'Only this institute Principal can invite its replacement.', 403);
        }
        $this->security->requireStepUp($session);

        $body = $this->validatedBody();
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        $username = strtolower(trim((string) ($body['username'] ?? '')));
        $permissions = $body['permissions'] ?? null;
        $validPermissionList = is_array($permissions) && $permissions !== []
            && count(array_filter($permissions, static fn(mixed $permission): bool =>
                is_string($permission) && in_array($permission, [...PermissionPolicy::ADMINISTRATOR, ...PermissionPolicy::PRINCIPAL_ONLY], true)
            )) === count($permissions);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 191
            || preg_match('/\A[a-z0-9][a-z0-9_]{2,49}\z/', $username) !== 1
            || !$validPermissionList
            || count($permissions) !== count(array_unique($permissions))
            || !in_array('institute.view', $permissions, true)
            || !in_array('users.manage', $permissions, true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Provide a valid Principal email, username, and permission list including institute.view and users.manage.', 422);
        }

        if (!EmailService::getInstance()->isConfigured()) {
            ApiResponse::error('EMAIL_NOT_SENT', 'Email sending is not set up on the server, so no Principal invitation was created.', 422);
        }

        $pdo = $this->db;
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $pdo->beginTransaction();
        try {
            $instituteLock = $pdo->prepare("SELECT id FROM institutes WHERE id = ? AND status = 'ACTIVE' FOR UPDATE");
            $instituteLock->execute([$instituteId]);
            if (!$instituteLock->fetchColumn()) {
                throw new RuntimeException('Active institute not found.');
            }

            $principalRoleId = $pdo->query("SELECT id FROM roles WHERE code = 'PRINCIPAL' AND status = 'ACTIVE'")->fetchColumn();
            if (!$principalRoleId) {
                throw new RuntimeException('The active PRINCIPAL role is not provisioned.');
            }
            $currentQuery = $pdo->prepare(
                "SELECT id FROM user_institute_roles
                 WHERE institute_id = ? AND role_id = ? AND status = 'ACTIVE' FOR UPDATE"
            );
            $currentQuery->execute([$instituteId, $principalRoleId]);
            $currentRows = $currentQuery->fetchAll(PDO::FETCH_COLUMN);
            if (count($currentRows) > 1) {
                $pdo->rollBack();
                ApiResponse::error('PRINCIPAL_CONFLICT', 'More than one active Principal exists. Resolve institute memberships before inviting a replacement.', 409);
            }

            $userQuery = $pdo->prepare('SELECT id, status, first_institute_setup_authorized_at FROM users WHERE email = ? FOR UPDATE');
            $userQuery->execute([$email]);
            $user = $userQuery->fetch();
            if ($user && $user['status'] !== 'INVITED') {
                $pdo->rollBack();
                ApiResponse::error('ACCOUNT_CONFLICT', 'This email already belongs to a registered account.', 409);
            }
            if ($user) {
                // An email match is not authority over another institute's invitation
                // or a trusted operator's first-institute bootstrap authorization.
                $invitationScopes = $pdo->prepare(
                    "SELECT pc.institute_id FROM password_reset_tokens t
                     LEFT JOIN pending_principal_changes pc ON pc.token_id = t.id
                     WHERE t.user_id = ? AND t.token_purpose = 'INVITATION' FOR UPDATE"
                );
                $invitationScopes->execute([$user['id']]);
                $scopes = $invitationScopes->fetchAll(PDO::FETCH_COLUMN);
                if ($user['first_institute_setup_authorized_at'] !== null || $scopes === []
                    || count(array_filter($scopes, static fn($scope): bool => (int) $scope !== $instituteId)) > 0) {
                    $pdo->rollBack();
                    ApiResponse::error('ACCOUNT_CONFLICT', 'This email is already reserved for another invitation.', 409);
                }
            }

            $usernameQuery = $pdo->prepare('SELECT id FROM users WHERE username = ? FOR UPDATE');
            $usernameQuery->execute([$username]);
            $usernameOwner = $usernameQuery->fetchColumn();
            if ($usernameOwner && (!$user || (int) $usernameOwner !== (int) $user['id'])) {
                $pdo->rollBack();
                ApiResponse::error('ACCOUNT_CONFLICT', 'This username is already in use.', 409);
            }

            if ($user) {
                $newUserId = (int) $user['id'];
                $pdo->prepare(
                    "UPDATE users SET username = ? WHERE id = ? AND status = 'INVITED'"
                )->execute([$username, $newUserId]);
            } else {
                $insertUser = $pdo->prepare("INSERT INTO users (username, email, status) VALUES (?, ?, 'INVITED')");
                $insertUser->execute([$username, $email]);
                $newUserId = (int) $pdo->lastInsertId();
            }

            $pdo->prepare(
                "UPDATE password_reset_tokens SET invalidated_at = UTC_TIMESTAMP(6)
                 WHERE user_id = ? AND token_purpose = 'INVITATION'
                   AND consumed_at IS NULL AND invalidated_at IS NULL"
            )->execute([$newUserId]);
            $issue = $pdo->prepare(
                "INSERT INTO password_reset_tokens (user_id, token_purpose, token_hash, created_at, expires_at)
                 VALUES (?, 'INVITATION', UNHEX(?), UTC_TIMESTAMP(6), UTC_TIMESTAMP(6) + INTERVAL 24 HOUR)"
            );
            $issue->execute([$newUserId, hash('sha256', $token)]);
            $tokenId = (int) $pdo->lastInsertId();
            $change = $pdo->prepare(
                'INSERT INTO pending_principal_changes (token_id, institute_id, current_membership_id, new_user_id)
                 VALUES (?, ?, ?, ?)'
            );
            $change->execute([$tokenId, $instituteId, $currentRows[0] ?? null, $newUserId]);
            $grant = $pdo->prepare(
                'INSERT INTO pending_principal_permissions (token_id, permission_code, granted_by)
                 VALUES (?, ?, ?)'
            );
            foreach ($permissions as $permission) {
                $grant->execute([$tokenId, $permission, $session['user_id']]);
            }

            $instituteNameStmt = $pdo->prepare('SELECT official_name FROM institutes WHERE id = ?');
            $instituteNameStmt->execute([$instituteId]);
            $instituteName = (string) ($instituteNameStmt->fetchColumn() ?: '');
            $pdo->prepare(
                "INSERT INTO email_outbox (kind, user_id, recipient_email, recipient_name, institute_name, token, expires_at)
                 VALUES ('PRINCIPAL_INVITATION', ?, ?, ?, ?, ?, UTC_TIMESTAMP(6) + INTERVAL 24 HOUR)"
            )->execute([
                $newUserId,
                $email,
                $username,
                $instituteName !== '' ? $instituteName : null,
                OutboxTokens::encrypt($token),
            ]);

            $this->audit((int) $session['user_id'], $newUserId, $instituteId, 'PRINCIPAL_INVITATION_CREATED', 'SUCCESS');
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') {
                ApiResponse::error('ACCOUNT_CONFLICT', 'Email or username is already assigned to another account.', 409);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }

        ApiResponse::json([
            'email' => $email,
            'username' => $username,
            'expires_in_hours' => 24,
            'email_queued' => true,
            'message' => 'Invitation created and queued for email to ' . $email . '. The current Principal remains active until the invitation is accepted.',
        ], 201);
    }

    public function membershipRevoke(array $session, int $instituteId, int $membershipId): never
    {
        $this->security->csrfGuard($session);
        $access = $this->authorizeInstitute($session, $instituteId, 'users.manage');
        if ($access['role'] !== 'PRINCIPAL') {
            ApiResponse::error('PRINCIPAL_REQUIRED', 'Only an institute Principal can revoke institute memberships.', 403);
        }
        $this->security->requireStepUp($session);
        $body = $this->validatedBody();
        $reason = trim((string)($body['reason'] ?? ''));
        if ($reason === '' || Text::length($reason) > 100) ApiResponse::error('VALIDATION_FAILED','Enter a reason of 100 characters or fewer.',422);

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $membership = $pdo->prepare(
                "SELECT m.user_id,r.code AS role FROM user_institute_roles m
                 JOIN roles r ON r.id=m.role_id
                 WHERE m.id=? AND m.institute_id=? AND m.status='ACTIVE' FOR UPDATE"
            );
            $membership->execute([$membershipId,$instituteId]);
            $row = $membership->fetch();
            if (!$row) {
                $pdo->rollBack();
                ApiResponse::error('MEMBERSHIP_NOT_FOUND','Active institute membership was not found.',404);
            }
            if ((int)$row['user_id'] === (int)$session['user_id']) {
                $pdo->rollBack();
                ApiResponse::error('SELF_REVOCATION_DENIED','You cannot revoke your own institute membership.',409);
            }
            if (!in_array($row['role'], ['ADMINISTRATOR', 'STUDENT'], true)) {
                $pdo->rollBack();
                ApiResponse::error('PRINCIPAL_REVOCATION_DENIED','Principal access must be changed through the trusted provisioning process.',409);
            }
            $update = $pdo->prepare("UPDATE user_institute_roles SET status='REVOKED',revoked_at=UTC_TIMESTAMP(6),revoked_by=?,revoked_reason=? WHERE id=? AND institute_id=? AND status='ACTIVE'");
            $update->execute([$session['user_id'],$reason,$membershipId,$instituteId]);
            if ($row['role'] === 'STUDENT') {
                // A Student membership revoked before activation must not still be activatable through
                // its pending invitation. The student record stays linked so history and audit remain intact.
                $invalidate = $pdo->prepare(
                    "UPDATE password_reset_tokens t
                     JOIN users u ON u.id = t.user_id AND u.status = 'INVITED'
                     LEFT JOIN pending_principal_changes pc ON pc.token_id = t.id
                     SET t.invalidated_at = UTC_TIMESTAMP(6)
                     WHERE t.user_id = ? AND t.token_purpose = 'INVITATION'
                       AND t.consumed_at IS NULL AND t.invalidated_at IS NULL AND pc.token_id IS NULL"
                );
                $invalidate->execute([(int) $row['user_id']]);
            }
            $this->audit((int)$session['user_id'],(int)$row['user_id'],$instituteId,'MEMBERSHIP_REVOKED','SUCCESS');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['ok'=>true,'status'=>'REVOKED']);
    }

    public function accessRoutes(string $method, string $path, ?array $session): bool
    {
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/principal-invitations$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->principalInvitation($session, (int) $m[1]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/memberships$#',$path,$m)===1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED','Sign in to continue.',401);
            $instituteId=(int)$m[1];
            if ($method==='GET') $this->membershipList($session,$instituteId);
            if ($method==='POST') $this->membershipGrant($session,$instituteId);
            ApiResponse::error('METHOD_NOT_ALLOWED','Method is not allowed for this endpoint.',405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/student-users$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->createStudentUser($session, (int) $m[1]);
            return true;
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/student-users/resend-activation$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->resendStudentActivation($session, (int) $m[1]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/memberships/([1-9][0-9]*)/revoke$#',$path,$m)===1&&$method==='POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED','Sign in to continue.',401);
            $this->membershipRevoke($session,(int)$m[1],(int)$m[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/memberships/([1-9][0-9]*)/permissions$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->membershipPermissions($session, (int) $m[1], (int) $m[2]);
            if ($method === 'POST') $this->membershipPermissionsUpdate($session, (int) $m[1], (int) $m[2]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        return false;
    }

    /** Keeps an email that was sent at once, because its password is never stored, in the message history. */
    private function recordAccountEmail(int $userId, string $email, string $username, ?string $error, int $sentBy): void
    {
        try {
            $this->db->prepare(
                "INSERT INTO email_outbox (kind, user_id, recipient_email, recipient_name, status, attempts, last_error, sent_at, queued_by)
                 VALUES ('ADMINISTRATOR_ACCOUNT', ?, ?, ?, ?, 1, ?, IF(? = 'SENT', UTC_TIMESTAMP(6), NULL), ?)"
            )->execute([$userId, $email, $username, $status = $error === null ? 'SENT' : 'FAILED', $error === null ? null : mb_substr(mb_scrub($error, 'UTF-8'), 0, 500, 'UTF-8'), $status, $sentBy]);
        } catch (Throwable $failure) {
            // The email has gone or failed already; a missing record must not change what the Principal is told.
            error_log('Administrator account email was not recorded: ' . $failure->getMessage());
        }
    }
}
