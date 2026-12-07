<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';

final class CertificateAuthorityApi extends ApiModule
{
    public function listAuthorities(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $category = $this->request->query('category');
        
        $where = ['institute_id = ?'];
        $params = [$instituteId];
        
        if ($category && in_array($category, ['BC','EBC','SC','ST','EWS'], true)) {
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
        $authorityName = trim((string) ($body['authority_name'] ?? ''));
        $authorityCode = $body['authority_code'] ?? null;
        $authorityCode = $authorityCode !== '' ? trim($authorityCode) : null;
        $designation = $body['designation'] ?? null;
        $designation = $designation !== '' ? trim($designation) : null;
        $district = $body['district'] ?? null;
        $district = $district !== '' ? trim($district) : null;
        $state = $body['state'] ?? 'Bihar';
        $state = $state !== '' ? trim($state) : 'Bihar';
        $isActive = $body['is_active'] ?? true;
        $validFrom = $body['valid_from'] ?? null;
        $validTo = $body['valid_to'] ?? null;
        $notes = $body['notes'] ?? null;
        $notes = $notes !== '' ? trim($notes) : null;
        
        if (!in_array($category, ['BC','EBC','SC','ST','EWS'], true)
            || $authorityName === '' || strlen($authorityName) > 200
            || ($authorityCode !== null && strlen($authorityCode) > 50)
            || ($designation !== null && strlen($designation) > 100)
            || ($district !== null && strlen($district) > 100)
            || !$validFrom || !DateValue::isValid($validFrom)
            || ($validTo !== null && !DateValue::isValid($validTo))
            || ($validTo !== null && $validTo < $validFrom)) {
            ApiResponse::error('VALIDATION_FAILED', 'Certificate authority details are invalid.', 422);
        }
        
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
        
        $this->audit((int) $session['user_id'], null, $instituteId, 'CERTIFICATE_AUTHORITY_CREATED', 'SUCCESS');
        ApiResponse::json(['id' => (int) $this->db->lastInsertId()], 201);
    }

    public function updateAuthority(array $session, int $instituteId, int $authorityId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'institute.manage');
        
        $body = $this->validatedBody();
        $authorityName = trim((string) ($body['authority_name'] ?? ''));
        $authorityCode = $body['authority_code'] ?? null;
        $authorityCode = $authorityCode !== '' ? trim($authorityCode) : null;
        $designation = $body['designation'] ?? null;
        $designation = $designation !== '' ? trim($designation) : null;
        $district = $body['district'] ?? null;
        $district = $district !== '' ? trim($district) : null;
        $state = $body['state'] ?? 'Bihar';
        $state = $state !== '' ? trim($state) : 'Bihar';
        $isActive = $body['is_active'] ?? null;
        $validFrom = $body['valid_from'] ?? null;
        $validTo = $body['valid_to'] ?? null;
        $notes = $body['notes'] ?? null;
        $notes = $notes !== '' ? trim($notes) : null;
        
        $updates = [];
        $params = [];
        
        if ($authorityName !== '') { $updates[] = 'authority_name = ?'; $params[] = $authorityName; }
        if ($authorityCode !== null) { $updates[] = 'authority_code = ?'; $params[] = $authorityCode; }
        if ($designation !== null) { $updates[] = 'designation = ?'; $params[] = $designation; }
        if ($district !== null) { $updates[] = 'district = ?'; $params[] = $district; }
        if ($state !== 'Bihar' || $state !== '') { $updates[] = 'state = ?'; $params[] = $state; }
        if ($isActive !== null) { $updates[] = 'is_active = ?'; $params[] = $isActive ? 1 : 0; }
        if ($validFrom !== null) { $updates[] = 'valid_from = ?'; $params[] = $validFrom; }
        if ($validTo !== null) { $updates[] = 'valid_to = ?'; $params[] = $validTo; }
        if ($notes !== null) { $updates[] = 'notes = ?'; $params[] = $notes; }
        
        if ($updates === []) {
            ApiResponse::error('VALIDATION_FAILED', 'No fields to update.', 422);
        }
        
        $params[] = $authorityId;
        $params[] = $instituteId;
        
        $sql = "UPDATE certificate_issuing_authorities SET " . implode(', ', $updates) . " WHERE id = ? AND institute_id = ?";
        
        try {
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
            if ($stmt->rowCount() === 0) {
                ApiResponse::error('AUTHORITY_NOT_FOUND', 'Certificate authority not found.', 404);
            }
        } catch (PDOException $error) {
            if ((string) $error->getCode() === '23000') {
                ApiResponse::error('AUTHORITY_EXISTS', 'This authority already exists for this category.', 409);
            }
            throw $error;
        }
        
        $this->audit((int) $session['user_id'], null, $instituteId, 'CERTIFICATE_AUTHORITY_UPDATED', 'SUCCESS');
        ApiResponse::json(['ok' => true]);
    }

    public function deleteAuthority(array $session, int $instituteId, int $authorityId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'institute.manage');
        
        // Check if authority is in use
        $check = $this->db->prepare("SELECT 1 FROM admissions WHERE bc_ebc_certificate_authority_id = ? AND institute_id = ? LIMIT 1");
        $check->execute([$authorityId, $instituteId]);
        if ($check->fetchColumn()) {
            ApiResponse::error('AUTHORITY_IN_USE', 'Cannot delete: authority is referenced by admissions.', 409);
        }
        
        $stmt = $this->db->prepare("DELETE FROM certificate_issuing_authorities WHERE id = ? AND institute_id = ?");
        $stmt->execute([$authorityId, $instituteId]);
        if ($stmt->rowCount() === 0) {
            ApiResponse::error('AUTHORITY_NOT_FOUND', 'Certificate authority not found.', 404);
        }
        
        $this->audit((int) $session['user_id'], null, $instituteId, 'CERTIFICATE_AUTHORITY_DELETED', 'SUCCESS');
        ApiResponse::json(['ok' => true]);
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