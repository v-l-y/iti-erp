<?php
declare(strict_types=1);

trait StudentInstituteResolver
{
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
     * Get the student ID for the current session.
     * Optionally accepts a student_id query parameter for admins viewing other students.
     */
    protected function getStudentId(PDO $db, int $userId, ?int $requestedStudentId = null): int
    {
        if ($requestedStudentId !== null) {
            // Verify student belongs to user's institute
            $stmt = $this->db->prepare("
                SELECT s.id FROM students s
                WHERE s.id = ? AND s.institute_id IN (
                    SELECT m.institute_id FROM user_institute_roles m
                    JOIN roles r ON r.id = m.role_id
                    WHERE m.user_id = ? AND m.status = 'ACTIVE' AND r.code = 'STUDENT'
                )
            ");
            $stmt->execute([$requestedStudentId, $userId]);
            $studentId = $stmt->fetchColumn();
            if (!$studentId) {
                ApiResponse::error('STUDENT_NOT_FOUND', 'Student not found in your institute.', 404);
            }
            return $studentId;
        }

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