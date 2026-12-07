<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';

final class QuotaConfigApi extends ApiModule
{
    public function listQuotaConfig(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->prepare(
            "SELECT id, quota_type, percentage, is_active, description, created_at, updated_at
             FROM admission_quota_config
             WHERE institute_id = ?
             ORDER BY FIELD(quota_type, 'UR','MANAGEMENT','DISTRICT','STATE'), id"
        );
        $stmt->execute([$instituteId]);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function createQuotaConfig(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'institute.manage');
        
        $body = $this->validatedBody();
        $quotaType = $body['quota_type'] ?? null;
        $percentage = $body['percentage'] ?? null;
        $isActive = $body['is_active'] ?? true;
        $description = $body['description'] ?? null;
        $description = $description !== '' ? trim($description) : null;
        
        if (!in_array($quotaType, ['UR','MANAGEMENT','DISTRICT','STATE'], true)
            || !is_int($percentage) || $percentage < 0 || $percentage > 100) {
            ApiResponse::error('VALIDATION_FAILED', 'Quota type must be UR/MANAGEMENT/DISTRICT/STATE and percentage 0-100.', 422);
        }
        
        // Check total percentage doesn't exceed 100 for active configs
        $total = $this->db->prepare("SELECT COALESCE(SUM(percentage), 0) FROM admission_quota_config WHERE institute_id = ? AND is_active = TRUE");
        $total->execute([$instituteId]);
        $currentTotal = (int) $total->fetchColumn();
        if ($currentTotal + $percentage > 100) {
            ApiResponse::error('QUOTA_EXCEEDS_LIMIT', "Total active quota percentage would exceed 100% (current: {$currentTotal}%).", 422);
        }
        
        try {
            $stmt = $this->db->prepare(
                "INSERT INTO admission_quota_config (institute_id, quota_type, percentage, is_active, description, created_by)
                 VALUES (?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([$instituteId, $quotaType, $percentage, $isActive ? 1 : 0, $description, $session['user_id']]);
        } catch (PDOException $error) {
            if ((string) $error->getCode() === '23000') {
                ApiResponse::error('QUOTA_EXISTS', 'Quota configuration for this type already exists.', 409);
            }
            throw $error;
        }
        
        $this->audit((int) $session['user_id'], null, $instituteId, 'QUOTA_CONFIG_CREATED', 'SUCCESS');
        ApiResponse::json(['id' => (int) $this->db->lastInsertId()], 201);
    }

    public function updateQuotaConfig(array $session, int $instituteId, int $quotaId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'institute.manage');
        
        $body = $this->validatedBody();
        $percentage = $body['percentage'] ?? null;
        $isActive = $body['is_active'] ?? null;
        $description = $body['description'] ?? null;
        $description = $description !== '' ? trim($description) : null;
        
        $updates = [];
        $params = [];
        
        if ($percentage !== null) {
            if (!is_int($percentage) || $percentage < 0 || $percentage > 100) {
                ApiResponse::error('VALIDATION_FAILED', 'Percentage must be 0-100.', 422);
            }
            // Check total percentage
            $total = $this->db->prepare("SELECT COALESCE(SUM(percentage), 0) FROM admission_quota_config WHERE institute_id = ? AND is_active = TRUE AND id != ?");
            $total->execute([$instituteId, $quotaId]);
            $currentTotal = (int) $total->fetchColumn();
            if ($currentTotal + $percentage > 100) {
                ApiResponse::error('QUOTA_EXCEEDS_LIMIT', "Total active quota percentage would exceed 100% (current: {$currentTotal}%).", 422);
            }
            $updates[] = 'percentage = ?';
            $params[] = $percentage;
        }
        if ($isActive !== null) { $updates[] = 'is_active = ?'; $params[] = $isActive ? 1 : 0; }
        if ($description !== null) { $updates[] = 'description = ?'; $params[] = $description; }
        
        if ($updates === []) {
            ApiResponse::error('VALIDATION_FAILED', 'No fields to update.', 422);
        }
        
        $params[] = $quotaId;
        $params[] = $instituteId;
        
        $sql = "UPDATE admission_quota_config SET " . implode(', ', $updates) . " WHERE id = ? AND institute_id = ?";
        
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        if ($stmt->rowCount() === 0) {
            ApiResponse::error('QUOTA_NOT_FOUND', 'Quota configuration not found.', 404);
        }
        
        $this->audit((int) $session['user_id'], null, $instituteId, 'QUOTA_CONFIG_UPDATED', 'SUCCESS');
        ApiResponse::json(['ok' => true]);
    }

    public function deleteQuotaConfig(array $session, int $instituteId, int $quotaId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'institute.manage');
        
        // Check if quota is referenced in admissions
        $check = $this->db->prepare("SELECT 1 FROM admissions WHERE quota_type_applied = (SELECT quota_type FROM admission_quota_config WHERE id = ?) AND institute_id = ? LIMIT 1");
        $check->execute([$quotaId, $instituteId]);
        if ($check->fetchColumn()) {
            ApiResponse::error('QUOTA_IN_USE', 'Cannot delete: quota type is referenced by admissions.', 409);
        }
        
        $stmt = $this->db->prepare("DELETE FROM admission_quota_config WHERE id = ? AND institute_id = ?");
        $stmt->execute([$quotaId, $instituteId]);
        if ($stmt->rowCount() === 0) {
            ApiResponse::error('QUOTA_NOT_FOUND', 'Quota configuration not found.', 404);
        }
        
        $this->audit((int) $session['user_id'], null, $instituteId, 'QUOTA_CONFIG_DELETED', 'SUCCESS');
        ApiResponse::json(['ok' => true]);
    }

    public function quotaConfigRoutes(string $method, string $path, ?array $session): bool
    {
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/quota-config$#', $path, $matches) === 1) {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $instituteId = (int) $matches[1];
            if ($method === 'GET') { $this->listQuotaConfig($session, $instituteId); }
            if ($method === 'POST') { $this->createQuotaConfig($session, $instituteId); }
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/quota-config/([1-9][0-9]*)$#', $path, $matches) === 1) {
            if (!$session) { ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401); }
            $instituteId = (int) $matches[1];
            $quotaId = (int) $matches[2];
            if ($method === 'POST') { $this->updateQuotaConfig($session, $instituteId, $quotaId); }
            if ($method === 'DELETE') { $this->deleteQuotaConfig($session, $instituteId, $quotaId); }
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        
        return false;
    }
}