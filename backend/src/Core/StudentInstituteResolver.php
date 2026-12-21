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
     * Resolve the current student's institute and student record in one query.
     * The student is always resolved from the session user, never from a request parameter,
     * so a trainee can only ever read their own record.
     *
     * @return array{institute_id:int, student_id:int}
     */
    protected function getStudentContext(PDO $db, int $userId): array
    {
        $stmt = $db->prepare("
            SELECT m.institute_id, s.id AS student_id
            FROM user_institute_roles m
            JOIN roles r ON r.id = m.role_id AND r.status = 'ACTIVE'
            JOIN institutes i ON i.id = m.institute_id AND i.status = 'ACTIVE'
            LEFT JOIN students s ON s.user_id = m.user_id AND s.institute_id = m.institute_id
            WHERE m.user_id = ? AND m.status = 'ACTIVE' AND r.code = 'STUDENT'
            ORDER BY (s.id IS NULL), i.official_name, i.id, m.id
            LIMIT 1
        ");
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (!$row) {
            ApiResponse::error('INSTITUTE_NOT_FOUND', 'No active institute membership with STUDENT role found.', 404);
        }
        if ($row['student_id'] === null) {
            ApiResponse::error('STUDENT_NOT_FOUND', 'Student profile not found for this user.', 404);
        }
        return ['institute_id' => (int) $row['institute_id'], 'student_id' => (int) $row['student_id']];
    }

    /**
     * Verify student belongs to the institute and get student record.
     */
    protected function verifyStudentInInstitute(PDO $db, int $studentId, int $instituteId): ?array
    {
        $stmt = $db->prepare("SELECT * FROM students WHERE id = ? AND institute_id = ?");
        $stmt->execute([$studentId, $instituteId]);
        $student = $stmt->fetch();
        if (!$student) {
            ApiResponse::error('STUDENT_NOT_FOUND', 'Student not found in this institute.', 404);
        }
        return $student;
    }
}