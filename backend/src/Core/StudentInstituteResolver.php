<?php
declare(strict_types=1);

trait StudentInstituteResolver
{
    protected function requireStudentPermission(PDO $db, int $userId, int $instituteId, string $permission): void
    {
        $stmt = $db->prepare(
            "SELECT 1
             FROM user_institute_roles m
             JOIN roles r ON r.id = m.role_id AND r.code = 'STUDENT' AND r.status = 'ACTIVE'
             JOIN institutes i ON i.id = m.institute_id AND i.status = 'ACTIVE'
             WHERE m.user_id = ? AND m.institute_id = ? AND m.status = 'ACTIVE'
               AND EXISTS (
                   SELECT 1 FROM user_institute_permissions p
                   WHERE p.membership_id = m.id AND p.permission_code = ? AND p.revoked_at IS NULL
               )
             LIMIT 1"
        );
        $stmt->execute([$userId, $instituteId, $permission]);
        if (!$stmt->fetchColumn()) {
            ApiResponse::error('FORBIDDEN', 'You do not have permission for this student action.', 403);
        }
    }

    /**
     * Get the institute ID for the current student session.
     * Assumes the session has an active STUDENT role membership.
     */
    protected function getStudentInstituteId(PDO $db, int $userId): int
    {
        $stmt = $db->prepare("
            SELECT m.institute_id
            FROM user_institute_roles m
            JOIN roles r ON r.id = m.role_id
            WHERE m.user_id = ? AND m.status = 'ACTIVE' AND r.code = 'STUDENT'
            LIMIT 1
        ");
        $stmt->execute([$userId]);
        $instituteId = $stmt->fetchColumn();
        if (!$instituteId) {
            ApiResponse::error('INSTITUTE_NOT_FOUND', 'No active institute membership with STUDENT role found.', 404);
        }
        return $instituteId;
    }

    /**
     * Get the student ID for the currently signed-in student session.
     * The student is always resolved from the session user, never from a request parameter,
     * so a trainee can only ever read their own record.
     */
    protected function getStudentId(PDO $db, int $userId): int
    {
        // Auto-detect from session user
        $stmt = $db->prepare("
            SELECT s.id FROM students s
            WHERE s.user_id = ? AND s.institute_id IN (
                SELECT m.institute_id FROM user_institute_roles m
                JOIN roles r ON r.id = m.role_id
                WHERE m.user_id = ? AND m.status = 'ACTIVE' AND r.code = 'STUDENT'
            )
            LIMIT 1
        ");
        $stmt->execute([$userId, $userId]);
        $studentId = $stmt->fetchColumn();
        if (!$studentId) {
            ApiResponse::error('STUDENT_NOT_FOUND', 'Student profile not found for this user.', 404);
        }
        return $studentId;
    }

    /**
     * Verify student belongs to the institute and get student record.
     */
    protected function verifyStudentInInstitute(PDO $db, int $studentId, int $instituteId): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM students WHERE id = ? AND institute_id = ?");
        $stmt->execute([$studentId, $instituteId]);
        $student = $stmt->fetch();
        if (!$student) {
            ApiResponse::error('STUDENT_NOT_FOUND', 'Student not found in this institute.', 404);
        }
        return $student;
    }
}