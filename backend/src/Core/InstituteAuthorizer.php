<?php
declare(strict_types=1);

final class InstituteAuthorizer
{
    public function __construct(
        private readonly PDO $db,
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function authorize(array $session, int $instituteId, string $permission): array
    {
        if ($instituteId < 1) {
            ApiResponse::error('INSTITUTE_REQUIRED', 'Select an institute.', 400);
        }

        $access = $this->access((int) $session['user_id'], $instituteId, $permission);
        if (!$access) {
            $this->auditLogger->record((int) $session['user_id'], (int) $session['user_id'], $instituteId, 'INSTITUTE_ACCESS', 'DENIED');
            ApiResponse::error('FORBIDDEN', 'You do not have permission for this institute action.', 403);
        }
        return $access;
    }

    /**
     * Authorizes when the user holds at least one of the given permissions. Used by shared registers that several
     * screens need (the enrollment list feeds Admissions, Exams and Fees), so access follows the screen's permission.
     *
     * @param non-empty-list<string> $permissions
     */
    public function authorizeAny(array $session, int $instituteId, array $permissions): array
    {
        if ($instituteId < 1) {
            ApiResponse::error('INSTITUTE_REQUIRED', 'Select an institute.', 400);
        }
        foreach ($permissions as $permission) {
            $access = $this->access((int) $session['user_id'], $instituteId, $permission);
            if ($access) return $access;
        }
        $this->auditLogger->record((int) $session['user_id'], (int) $session['user_id'], $instituteId, 'INSTITUTE_ACCESS', 'DENIED');
        ApiResponse::error('FORBIDDEN', 'You do not have permission for this institute action.', 403);
    }

    /** Whether the user holds an effective institute permission, without responding or auditing. */
    public function allows(int $userId, int $instituteId, string $permission): bool
    {
        return $instituteId > 0 && $this->access($userId, $instituteId, $permission) !== null;
    }

    private function access(int $userId, int $instituteId, string $permission): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT i.id, i.official_name, i.mis_code, r.code AS role
             FROM user_institute_roles m
             JOIN institutes i ON i.id = m.institute_id AND i.status = 'ACTIVE'
             JOIN roles r ON r.id = m.role_id AND r.status = 'ACTIVE'
             WHERE m.user_id = ? AND m.institute_id = ? AND m.status = 'ACTIVE'
               AND EXISTS (
                   SELECT 1 FROM user_institute_permissions up
                   WHERE up.membership_id = m.id AND (up.permission_code = ? OR (r.code = 'PRINCIPAL' AND up.permission_code = ?)) AND up.revoked_at IS NULL
               )
             LIMIT 1"
        );
        $stmt->execute([$userId, $instituteId, $permission, PermissionPolicy::LEGACY[$permission] ?? $permission]);
        $access = $stmt->fetch();
        if (!$access || !in_array($access['role'], ['PRINCIPAL', 'ADMINISTRATOR'], true) || ($access['role'] !== 'PRINCIPAL' && !in_array($permission, PermissionPolicy::ADMINISTRATOR, true))
            || str_contains($permission, 'delete')) {
            return null;
        }
        return $access;
    }
}
