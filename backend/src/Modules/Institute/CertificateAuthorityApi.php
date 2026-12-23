<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';

final class CertificateAuthorityApi extends ApiModule
{
    private const CATEGORIES = ['BC', 'EBC', 'SC', 'ST', 'EWS'];
    private const DEFAULT_STATE = 'Bihar';
    private const MAX_NOTES_BYTES = 65535;

    public function listAuthorities(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $category = $this->request->query('category');

        $where = ['institute_id = ?'];
        $params = [$instituteId];

        if ($category && in_array($category, self::CATEGORIES, true)) {
            $where[] = 'category = ?';
            $params[] = $category;
        }

        $sql = "SELECT id, category, authority_name, authority_code, designation, district, state, is_active, valid_from, valid_to, notes, created_at
                FROM certificate_issuing_authorities
                WHERE " . implode(' AND ', $where) . "
                ORDER BY category, authority_name";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function createAuthority(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'institute.manage');

        $body = $this->validatedBody();
        $category = $body['category'] ?? null;
        if (!is_string($category) || !in_array($category, self::CATEGORIES, true)) {
            $this->invalid();
        }
        $authorityName = $this->requiredText($body['authority_name'] ?? null, 200);
        $authorityCode = $this->nullableText($body['authority_code'] ?? null, 50);
        $designation = $this->nullableText($body['designation'] ?? null, 100);
        $district = $this->nullableText($body['district'] ?? null, 100);
        $state = array_key_exists('state', $body) ? $this->stateValue($body['state']) : self::DEFAULT_STATE;
        $isActive = array_key_exists('is_active', $body) ? $this->booleanValue($body['is_active']) : true;
        $validFrom = $this->requiredDate($body['valid_from'] ?? null);
        $validTo = $this->nullableDate($body['valid_to'] ?? null);
        $notes = $this->nullableNotes($body['notes'] ?? null);
        $this->assertDateRange($validFrom, $validTo);

        try {
            $stmt = $this->db->prepare(
                "INSERT INTO certificate_issuing_authorities 
                 (institute_id, category, authority_name, authority_code, designation, district, state, is_active, valid_from, valid_to, notes, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $instituteId, $category, $authorityName, $authorityCode, $designation, $district, $state,
                $isActive ? 1 : 0, $validFrom, $validTo, $notes, $session['user_id']
            ]);
        } catch (PDOException $error) {
            if ((string) $error->getCode() === '23000') {
                ApiResponse::error('AUTHORITY_EXISTS', 'This authority already exists for this category.', 409);
            }
            throw $error;
        }

        // Read before the audit entry is written; its own id would replace this one.
        $authorityId = (int) $this->db->lastInsertId();
        $this->audit((int) $session['user_id'], null, $instituteId, 'CERTIFICATE_AUTHORITY_CREATED', 'SUCCESS', 'certificate_authority', $authorityId);
        ApiResponse::json(['id' => $authorityId], 201);
    }

    public function updateAuthority(array $session, int $instituteId, int $authorityId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'institute.manage');

        $body = $this->validatedBody();
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $existingQuery = $pdo->prepare(
                'SELECT category, authority_name, authority_code, designation, district, state, is_active, valid_from, valid_to, notes
                 FROM certificate_issuing_authorities WHERE id = ? AND institute_id = ? FOR UPDATE'
            );
            $existingQuery->execute([$authorityId, $instituteId]);
            $existing = $existingQuery->fetch(PDO::FETCH_ASSOC);
            if (!$existing) {
                $pdo->rollBack();
                ApiResponse::error('AUTHORITY_NOT_FOUND', 'Certificate authority not found.', 404);
            }

            // Category is fixed for an existing authority; only the create payload selects it.
            $updates = [];
            $params = [];

            if (array_key_exists('authority_name', $body)) {
                $updates[] = 'authority_name = ?';
                $params[] = $this->requiredText($body['authority_name'], 200);
            }
            if (array_key_exists('authority_code', $body)) {
                $updates[] = 'authority_code = ?';
                $params[] = $this->nullableText($body['authority_code'], 50);
            }
            if (array_key_exists('designation', $body)) {
                $updates[] = 'designation = ?';
                $params[] = $this->nullableText($body['designation'], 100);
            }
            if (array_key_exists('district', $body)) {
                $updates[] = 'district = ?';
                $params[] = $this->nullableText($body['district'], 100);
            }
            if (array_key_exists('state', $body)) {
                $updates[] = 'state = ?';
                $params[] = $this->stateValue($body['state']);
            }
            if (array_key_exists('is_active', $body)) {
                $updates[] = 'is_active = ?';
                $params[] = $this->booleanValue($body['is_active']) ? 1 : 0;
            }
            if (array_key_exists('valid_from', $body) || array_key_exists('valid_to', $body)) {
                $validFrom = array_key_exists('valid_from', $body)
                    ? $this->requiredDate($body['valid_from'])
                    : (string) $existing['valid_from'];
                $validTo = array_key_exists('valid_to', $body)
                    ? $this->nullableDate($body['valid_to'])
                    : ($existing['valid_to'] === null ? null : (string) $existing['valid_to']);
                $this->assertDateRange($validFrom, $validTo);
                if (array_key_exists('valid_from', $body)) {
                    $updates[] = 'valid_from = ?';
                    $params[] = $validFrom;
                }
                if (array_key_exists('valid_to', $body)) {
                    $updates[] = 'valid_to = ?';
                    $params[] = $validTo;
                }
            }
            if (array_key_exists('notes', $body)) {
                $updates[] = 'notes = ?';
                $params[] = $this->nullableNotes($body['notes']);
            }

            if ($updates === []) {
                $pdo->rollBack();
                ApiResponse::error('VALIDATION_FAILED', 'No fields to update.', 422);
            }

            $params[] = $authorityId;
            $params[] = $instituteId;

            $sql = 'UPDATE certificate_issuing_authorities SET ' . implode(', ', $updates) . ' WHERE id = ? AND institute_id = ?';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            // A no-op update reports rowCount() 0 on MySQL; existence was checked above, so do not turn it into a 404.
            $this->audit((int) $session['user_id'], null, $instituteId, 'CERTIFICATE_AUTHORITY_UPDATED', 'SUCCESS', 'certificate_authority', $authorityId);
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') {
                ApiResponse::error('AUTHORITY_EXISTS', 'This authority already exists for this category.', 409);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['ok' => true]);
    }

    public function deleteAuthority(array $session, int $instituteId, int $authorityId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'institute.manage');

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare(
                'SELECT id FROM certificate_issuing_authorities WHERE id = ? AND institute_id = ? FOR UPDATE'
            );
            $lock->execute([$authorityId, $instituteId]);
            if (!$lock->fetchColumn()) {
                $pdo->rollBack();
                ApiResponse::error('AUTHORITY_NOT_FOUND', 'Certificate authority not found.', 404);
            }

            // Check if authority is in use while the authority row is locked.
            $check = $pdo->prepare(
                'SELECT 1 FROM admissions
                 WHERE bc_ebc_certificate_authority_id = ? AND institute_id = ? LIMIT 1 FOR UPDATE'
            );
            $check->execute([$authorityId, $instituteId]);
            if ($check->fetchColumn()) {
                $pdo->rollBack();
                ApiResponse::error('AUTHORITY_IN_USE', 'Cannot delete: authority is referenced by admissions.', 409);
            }

            $stmt = $pdo->prepare("DELETE FROM certificate_issuing_authorities WHERE id = ? AND institute_id = ?");
            $stmt->execute([$authorityId, $instituteId]);
            if ($stmt->rowCount() === 0) {
                $pdo->rollBack();
                ApiResponse::error('AUTHORITY_NOT_FOUND', 'Certificate authority not found.', 404);
            }

            $this->audit((int) $session['user_id'], null, $instituteId, 'CERTIFICATE_AUTHORITY_DELETED', 'SUCCESS', 'certificate_authority', $authorityId);
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['ok' => true]);
    }

    /**
     * Validation shared by create and update. All methods respond with the same generic 422 on invalid input.
     */
    private function invalid(): never
    {
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
        ApiResponse::error('VALIDATION_FAILED', 'Certificate authority details are invalid.', 422);
    }

    private function assertTextLength(string $value, int $max): void
    {
        $length = Text::length($value);
        if ($length === false || $length > $max) {
            $this->invalid();
        }
    }

    private function requiredText(mixed $value, int $max): string
    {
        if (!is_string($value)) {
            $this->invalid();
        }
        $value = trim($value);
        if ($value === '') {
            $this->invalid();
        }
        $this->assertTextLength($value, $max);
        return $value;
    }

    private function nullableText(mixed $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            $this->invalid();
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $this->assertTextLength($value, $max);
        return $value;
    }

    private function nullableNotes(mixed $value): ?string
    {
        $notes = $this->nullableText($value, 50000);
        if ($notes !== null && strlen($notes) > self::MAX_NOTES_BYTES) {
            $this->invalid();
        }
        return $notes;
    }

    private function stateValue(mixed $value): string
    {
        if ($value === null) {
            return self::DEFAULT_STATE;
        }
        if (!is_string($value)) {
            $this->invalid();
        }
        $value = trim($value);
        if ($value === '') {
            return self::DEFAULT_STATE;
        }
        $this->assertTextLength($value, 100);
        return $value;
    }

    private function booleanValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (in_array($value, [0, 1, '0', '1'], true)) {
            return $value === 1 || $value === '1';
        }
        $this->invalid();
    }

    private function requiredDate(mixed $value): string
    {
        if (!is_string($value)) {
            $this->invalid();
        }
        $value = trim($value);
        if (!DateValue::isValid($value)) {
            $this->invalid();
        }
        return $value;
    }

    private function nullableDate(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            $this->invalid();
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (!DateValue::isValid($value)) {
            $this->invalid();
        }
        return $value;
    }

    private function assertDateRange(string $validFrom, ?string $validTo): void
    {
        if ($validTo !== null && $validTo < $validFrom) {
            $this->invalid();
        }
    }

    public function certificateAuthorityRoutes(string $method, string $path, ?array $session): bool
    {
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/certificate-authorities$#', $path, $matches) === 1) {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $instituteId = (int) $matches[1];
            if ($method === 'GET') { $this->listAuthorities($session, $instituteId); }
            if ($method === 'POST') { $this->createAuthority($session, $instituteId); }
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }

        if (preg_match('#^/api/institutes/([1-9][0-9]*)/certificate-authorities/([1-9][0-9]*)$#', $path, $matches) === 1) {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $instituteId = (int) $matches[1];
            $authorityId = (int) $matches[2];
            if ($method === 'POST') { $this->updateAuthority($session, $instituteId, $authorityId); }
            if ($method === 'DELETE') { $this->deleteAuthority($session, $instituteId, $authorityId); }
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }

        return false;
    }
}
