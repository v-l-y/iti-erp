<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';

final class InstituteSetupApi extends ApiModule
{

    public function createInitialInstitute(array $session): never
    {
        $this->security->csrfGuard($session);
        $body = $this->validatedBody();
        ApiValidator::requireValid($body, [
            'official_name' => ['required' => true, 'type' => 'string', 'max' => 200, 'label' => 'Institute name'],
            'mis_code' => ['required' => true, 'type' => 'string', 'max' => 30, 'label' => 'MIS code'],
            'address_line' => ['required' => true, 'type' => 'string', 'max' => 255, 'label' => 'Address'],
            'village_city' => ['required' => true, 'type' => 'string', 'max' => 150, 'label' => 'Village or city'],
            'block_locality' => ['type' => 'string', 'nullable' => true, 'max' => 150, 'label' => 'Block or locality'],
            'district' => ['required' => true, 'type' => 'string', 'max' => 100, 'label' => 'District'],
            'pin_code' => ['required' => true, 'type' => 'string', 'pattern' => '/^[0-9]{6}$/', 'label' => 'PIN code'],
            'contact_number' => ['type' => 'string', 'nullable' => true, 'max' => 15, 'label' => 'Contact number'],
            'email' => ['type' => 'string', 'nullable' => true, 'max' => 191, 'email' => true, 'label' => 'Email'],
        ]);
        $name = trim((string) ($body['official_name'] ?? ''));
        $misCode = strtoupper(trim((string) ($body['mis_code'] ?? '')));
        $address = trim((string) ($body['address_line'] ?? ''));
        $village = trim((string) ($body['village_city'] ?? ''));
        $block = isset($body['block_locality']) ? trim((string) $body['block_locality']) : null;
        $district = trim((string) ($body['district'] ?? ''));
        $pin = trim((string) ($body['pin_code'] ?? ''));
        $phone = isset($body['contact_number']) ? trim((string) $body['contact_number']) : null;
        $email = isset($body['email']) ? strtolower(trim((string) $body['email'])) : null;

        // ITI MIS code: "Only Alphanumeric values (A to Z, 0 to 9) without any special characters" (DGT CTS calendar 2026, Annexure-II row 12).
        if ($misCode !== '' && !preg_match('/^[A-Z0-9]{1,30}$/', $misCode)) {
            ApiResponse::error('VALIDATION_FAILED', 'The ITI MIS code uses only letters A-Z and digits 0-9, up to 30 characters.', 422);
        }
        if ($name === '' || strlen($name) > 200 || $misCode === ''
            || $address === '' || strlen($address) > 255 || $village === '' || strlen($village) > 150
            || ($block !== null && strlen($block) > 150) || $district === '' || strlen($district) > 100
            || !preg_match('/^[0-9]{6}$/', $pin)
            || ($phone !== null && ($phone === '' || strlen($phone) > 15))
            || ($email !== null && ($email === '' || strlen($email) > 191 || !filter_var($email, FILTER_VALIDATE_EMAIL)))) {
            ApiResponse::error('VALIDATION_FAILED', 'Institute details do not match the required schema.', 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $userQuery = $pdo->prepare(
                'SELECT id, first_institute_setup_authorized_at, first_institute_setup_consumed_at
                 FROM users WHERE id = ? AND status = \'ACTIVE\' AND email_verified_at IS NOT NULL FOR UPDATE'
            );
            $userQuery->execute([$session['user_id']]);
            $user = $userQuery->fetch();
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $authorizedAt = $user && $user['first_institute_setup_authorized_at']
                ? new DateTimeImmutable($user['first_institute_setup_authorized_at'], new DateTimeZone('UTC')) : null;
            if (!$user || !$authorizedAt || $authorizedAt > $now
                || $authorizedAt < $now->modify('-24 hours')
                || $user['first_institute_setup_consumed_at'] !== null) {
                $pdo->rollBack();
                ApiResponse::error('BOOTSTRAP_NOT_AUTHORIZED', 'First-institute setup is not available for this account.', 403);
            }

            $principal = $pdo->prepare(
                "SELECT 1 FROM user_institute_roles m JOIN roles r ON r.id = m.role_id
                 WHERE m.user_id = ? AND m.status = 'ACTIVE' AND r.code = 'PRINCIPAL' LIMIT 1"
            );
            $principal->execute([$user['id']]);
            if ($principal->fetchColumn()) {
                $pdo->rollBack();
                ApiResponse::error('BOOTSTRAP_ALREADY_USED', 'This account already has Principal access.', 409);
            }

            $roleQuery = $pdo->prepare("SELECT id FROM roles WHERE code = 'PRINCIPAL' AND status = 'ACTIVE' LIMIT 1");
            $roleQuery->execute();
            $roleId = $roleQuery->fetchColumn();
            if (!$roleId) {
                throw new RuntimeException('The PRINCIPAL role must be provisioned before institute setup.');
            }

            $insertInstitute = $pdo->prepare(
                'INSERT INTO institutes (official_name, mis_code, address_line, village_city, block_locality, district, pin_code, contact_number, email)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insertInstitute->execute([
                $name, $misCode, $address, $village, $block === '' ? null : $block,
                $district, $pin, $phone === '' ? null : $phone, $email === '' ? null : $email,
            ]);
            $instituteId = (int) $pdo->lastInsertId();

            $membership = $pdo->prepare(
                "INSERT INTO user_institute_roles (user_id, institute_id, role_id, status, granted_by, granted_at)
                 VALUES (?, ?, ?, 'ACTIVE', ?, UTC_TIMESTAMP(6))"
            );
            $membership->execute([$user['id'], $instituteId, $roleId, $user['id']]);
            $membershipId = (int) $pdo->lastInsertId();
            $bootstrapPermissions = [
                'institute.view', 'institute.manage', 'masters.manage', 'users.manage',
                'admission.view', 'admission.manage', 'admission.review',
                'examination.view', 'examination.manage', 'certificate.issue',
                'fees.view', 'fees.manage', 'fees.approve',
            ];
            $grantPermission = $pdo->prepare(
                'INSERT INTO user_institute_permissions (membership_id, permission_code, granted_by, granted_at)
                 VALUES (?, ?, ?, UTC_TIMESTAMP(6))'
            );
            foreach ($bootstrapPermissions as $permission) {
                $grantPermission->execute([$membershipId, $permission, $user['id']]);
            }

            $consume = $pdo->prepare(
                'UPDATE users SET first_institute_setup_consumed_at = UTC_TIMESTAMP(6)
                 WHERE id = ? AND first_institute_setup_consumed_at IS NULL'
            );
            $consume->execute([$user['id']]);
            if ($consume->rowCount() !== 1) {
                throw new RuntimeException('First-institute authorization was consumed concurrently.');
            }

            $this->audit((int) $user['id'], (int) $user['id'], $instituteId, 'FIRST_INSTITUTE_CREATED', 'SUCCESS');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($error instanceof PDOException && str_contains($error->getMessage(), 'uq_institute_mis_code')) {
                ApiResponse::error('MIS_CODE_EXISTS', 'An institute with this MIS code already exists.', 409);
            }
            throw $error;
        }

        ApiResponse::json(['institute' => ['id' => $instituteId, 'official_name' => $name, 'mis_code' => $misCode]], 201);
    }

    private const PROFILE_COLUMNS = 'id, official_name, mis_code, address_line, village_city, block_locality, district, pin_code, contact_number, email, status, updated_at';

    public function institute(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->prepare('SELECT ' . self::PROFILE_COLUMNS . ' FROM institutes WHERE id = ?');
        $stmt->execute([$instituteId]);
        ApiResponse::json(['data' => $stmt->fetch()]);
    }

    /** Updates the institute profile. The ITI MIS code is the official identity and stays read-only. */
    public function updateInstitute(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'institute.manage');
        $body = $this->validatedBody();
        if (array_key_exists('mis_code', $body)) {
            ApiResponse::error('MIS_CODE_READ_ONLY', 'The ITI MIS code cannot be changed.', 422);
        }
        ApiValidator::requireValid($body, [
            'official_name' => ['required' => true, 'type' => 'string', 'max' => 200, 'label' => 'Institute name'],
            'address_line' => ['required' => true, 'type' => 'string', 'max' => 255, 'label' => 'Address'],
            'village_city' => ['required' => true, 'type' => 'string', 'max' => 150, 'label' => 'Village or city'],
            'block_locality' => ['type' => 'string', 'nullable' => true, 'max' => 150, 'label' => 'Block or locality'],
            'district' => ['required' => true, 'type' => 'string', 'max' => 100, 'label' => 'District'],
            'pin_code' => ['required' => true, 'type' => 'string', 'pattern' => '/^[0-9]{6}$/', 'label' => 'PIN code'],
            'contact_number' => ['type' => 'string', 'nullable' => true, 'max' => 15, 'label' => 'Contact number'],
            'email' => ['type' => 'string', 'nullable' => true, 'max' => 191, 'email' => true, 'label' => 'Email'],
        ]);
        $value = static function (string $key) use ($body): ?string {
            if (!isset($body[$key])) return null;
            $text = trim((string) $body[$key]);
            return $text === '' ? null : $text;
        };
        $values = [
            $value('official_name'), $value('address_line'), $value('village_city'), $value('block_locality'),
            $value('district'), $value('pin_code'), $value('contact_number'),
            $value('email') === null ? null : strtolower($value('email')),
        ];
        if ($values[0] === null || $values[1] === null || $values[2] === null || $values[4] === null || $values[5] === null) {
            ApiResponse::error('VALIDATION_FAILED', 'Institute name, address, village/city, district and PIN code are required.', 422);
        }
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $update = $pdo->prepare(
                'UPDATE institutes SET official_name = ?, address_line = ?, village_city = ?, block_locality = ?,
                        district = ?, pin_code = ?, contact_number = ?, email = ? WHERE id = ?'
            );
            $update->execute([...$values, $instituteId]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'INSTITUTE_UPDATED', 'SUCCESS');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        $stmt = $this->db->prepare('SELECT ' . self::PROFILE_COLUMNS . ' FROM institutes WHERE id = ?');
        $stmt->execute([$instituteId]);
        ApiResponse::json(['data' => $stmt->fetch(), 'status' => 'UPDATED']);
    }

    public function setupRoutes(string $method, string $path, ?array $session): bool
    {
        if ($method === 'POST' && $path === '/api/institutes/initial') {
            if (!$session) {
                ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            }
            $this->createInitialInstitute($session);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)$#', $path, $matches) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->institute($session, (int) $matches[1]);
            if ($method === 'POST') $this->updateInstitute($session, (int) $matches[1]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        return false;
    }
}
