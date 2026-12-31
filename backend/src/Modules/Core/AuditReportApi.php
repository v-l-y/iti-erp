<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/../../Core/AuditRecords.php';

final class AuditReportApi extends ApiModule
{
    public function getAuditReport(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'users.manage');
        $userId = (int) $session['user_id'];
        $canFees = $this->instituteAuthorizer->allows($userId, $instituteId, 'fees.sensitive');
        $canExams = $this->instituteAuthorizer->allows($userId, $instituteId, 'examination.correct');
        $canCerts = $this->instituteAuthorizer->allows($userId, $instituteId, 'certificate.issue');
        $pdo = $this->db;

        // Keep domain-specific audit rows out of every report section unless the caller holds
        // the corresponding domain permission. Permission changes and login history are covered
        // by the Principal-only users.manage gate above.
        $visibility = [];
        if (!$canFees) {
            $visibility[] = "a.event_code NOT LIKE 'FEE!_%' ESCAPE '!' AND a.event_code NOT IN (
                'DUE_DATE_CHANGED','CASH_DRAWER_OPENED','CASH_DRAWER_CLOSED','CASH_DRAWER_ADJUSTED',
                'BULK_PAYMENT_POSTING_STARTED','BULK_WAIVER_REQUEST_STARTED','BULK_REFUND_REQUEST_STARTED',
                'STUDENT_FEE_ACCOUNT_VIEW','STUDENT_PAYMENT_HISTORY_VIEW'
            )";
        }
        if (!$canExams) {
            $visibility[] = "a.event_code NOT IN (
                'EXAM_ATTEMPT_RECORDED','EXAM_RESULT_CORRECTED','ENROLLMENT_REOPENED_AFTER_RESULT_CORRECTION',
                'STUDENT_EXAM_RESULTS_VIEW'
            )";
        }
        if (!$canCerts) {
            $visibility[] = "a.event_code NOT IN (
                'CERTIFICATE_DRAFT_SAVED','CERTIFICATE_ISSUED','CERTIFICATE_CORRECTED','STUDENT_CERTIFICATE_VIEW'
            )";
        }

        // Build WHERE clause with filters
        $where = array_merge(['a.institute_id = ?'], $visibility);
        $params = [$instituteId];

        $eventCode = $this->request->query('event_code');
        if ($eventCode) { $where[] = 'a.event_code = ?'; $params[] = $eventCode; }

        $outcome = $this->request->query('outcome');
        if ($outcome && in_array($outcome, ['SUCCESS','DENIED','FAILURE'], true)) {
            $where[] = 'a.outcome = ?'; $params[] = $outcome;
        }

        $actorId = $this->request->integerQuery('actor_id');
        if ($actorId) { $where[] = 'a.actor_user_id = ?'; $params[] = $actorId; }

        $targetId = $this->request->integerQuery('target_id');
        if ($targetId) { $where[] = 'a.target_user_id = ?'; $params[] = $targetId; }

        $dateFrom = $this->request->query('date_from');
        if ($dateFrom && DateValue::isValid($dateFrom)) {
            // Report dates are IST calendar dates; occurred_at is stored in UTC, so compare timestamp ranges.
            $fromUtc = (new DateTimeImmutable($dateFrom . ' 00:00:00', new DateTimeZone('Asia/Kolkata')))
                ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $where[] = 'a.occurred_at >= ?'; $params[] = $fromUtc;
        }

        $dateTo = $this->request->query('date_to');
        if ($dateTo && DateValue::isValid($dateTo)) {
            $nextUtc = (new DateTimeImmutable($dateTo . ' 00:00:00', new DateTimeZone('Asia/Kolkata')))
                ->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $where[] = 'a.occurred_at < ?'; $params[] = $nextUtc;
        }

        $whereSql = implode(' AND ', $where);
        $limitParam = $this->request->query('limit', '100');
        $offsetParam = $this->request->query('offset', '0');
        $limit = filter_var($limitParam, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
        $offset = filter_var($offsetParam, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($limit === false || $offset === false) {
            ApiResponse::error('VALIDATION_FAILED', 'Use limit 1-500 and a non-negative offset.', 422);
        }

        // --- Audit Log Entries ---
        $listSql = "SELECT a.id, a.event_code, a.record_type, a.record_id, a.outcome, a.occurred_at, INET6_NTOA(a.ip_address) AS ip_address,
                           actor.username AS actor_username, actor.email AS actor_email,
                           target.username AS target_username, target.email AS target_email
                    FROM auth_audit_logs a
                    LEFT JOIN users actor ON actor.id = a.actor_user_id
                    LEFT JOIN users target ON target.id = a.target_user_id
                    WHERE {$whereSql}
                    ORDER BY a.occurred_at DESC, a.id DESC
                    LIMIT ? OFFSET ?";
        $params[] = $limit; $params[] = $offset;
        $listStmt = $pdo->prepare($listSql);
        $listStmt->execute($params);
        $auditLogs = AuditRecords::withLabels($pdo, $instituteId, $listStmt->fetchAll());

        // Count total
        $countSql = "SELECT COUNT(*) FROM auth_audit_logs a WHERE {$whereSql}";
        $countParams = array_slice($params, 0, -2);
        $countStmt = $pdo->prepare($countSql);
        $countStmt->execute($countParams);
        $totalCount = (int) $countStmt->fetchColumn();

        $visibilitySql = $visibility === [] ? '' : ' AND ' . implode(' AND ', $visibility);

        // --- Principal Actions Summary ---
        // A Principal's membership is revoked when a replacement is accepted, but their historical actions stay
        // attributable. EXISTS includes revoked memberships without duplicating events for users who hold more
        // than one Principal membership in the institute.
        $principalActions = $pdo->prepare(
            "SELECT a.event_code, a.outcome, COUNT(*) AS count
             FROM auth_audit_logs a
             WHERE a.institute_id = ?{$visibilitySql}
               AND EXISTS (
                   SELECT 1 FROM user_institute_roles m
                   JOIN roles r ON r.id = m.role_id AND r.code = 'PRINCIPAL'
                   WHERE m.user_id = a.actor_user_id AND m.institute_id = a.institute_id
               )
             GROUP BY a.event_code, a.outcome
             ORDER BY count DESC"
        );
        $principalActions->execute([$instituteId]);
        $principalData = $principalActions->fetchAll();

        // --- Permission Changes ---
        $permChanges = $pdo->prepare(
            "SELECT a.id, a.event_code, a.outcome, a.occurred_at,
                           actor.username AS actor_username,
                           target.username AS target_username
                    FROM auth_audit_logs a
                    LEFT JOIN users actor ON actor.id = a.actor_user_id
                    LEFT JOIN users target ON target.id = a.target_user_id
                    WHERE a.institute_id = ? AND a.event_code IN (
                        'MEMBERSHIP_PERMISSIONS_UPDATED', 'ADMINISTRATOR_CREATED', 'MEMBERSHIP_REVOKED',
                        'PRINCIPAL_INVITATION_CREATED', 'PRINCIPAL_ASSIGNED', 'PRINCIPAL_REPLACED'
                    )
                    ORDER BY a.occurred_at DESC LIMIT 100"
        );
        $permChanges->execute([$instituteId]);
        $permData = $permChanges->fetchAll();

        // --- Exam Corrections ---
        $examCorrData = null;
        if ($canExams) {
            $examCorrections = $pdo->prepare(
                "SELECT c.id, c.exam_attempt_id, c.reason, c.corrected_at,
                               corrector.username AS corrected_by,
                               ea.course_year, ea.attempt_number, ea.attempt_type,
                               st.full_name AS trainee_name, b.batch_code
                        FROM student_exam_result_corrections c
                        JOIN users corrector ON corrector.id = c.corrected_by
                        JOIN student_exam_attempts ea ON ea.id = c.exam_attempt_id AND ea.institute_id = c.institute_id
                        JOIN enrollments e ON e.id = ea.enrollment_id AND e.institute_id = ea.institute_id
                        JOIN students st ON st.id = e.student_id AND st.institute_id = e.institute_id
                        JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
                        JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
                        WHERE c.institute_id = ?
                        ORDER BY c.corrected_at DESC LIMIT 100"
            );
            $examCorrections->execute([$instituteId]);
            $examCorrData = $examCorrections->fetchAll();
        }

        // --- Certificate Issues ---
        $certData = null;
        if ($canCerts) {
            $certIssues = $pdo->prepare(
                "SELECT c.id, c.certificate_number, c.issued_on, c.issue_status,
                               issuer.username AS issued_by,
                               st.full_name AS trainee_name, b.batch_code
                        FROM student_certificates c
                        LEFT JOIN users issuer ON issuer.id = c.issued_by
                        JOIN enrollments e ON e.id = c.enrollment_id AND e.institute_id = c.institute_id
                        JOIN students st ON st.id = e.student_id AND st.institute_id = e.institute_id
                        JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
                        JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
                        WHERE c.institute_id = ? AND c.issue_status = 'ISSUED'
                        ORDER BY c.issued_on DESC LIMIT 100"
            );
            $certIssues->execute([$instituteId]);
            $certData = $certIssues->fetchAll();
        }

        // --- Fee Sensitive Operations ---
        $feeData = null;
        if ($canFees) {
            $feeSensitive = $pdo->prepare(
                "SELECT a.id, a.event_code, a.record_type, a.record_id, a.outcome, a.occurred_at,
                               actor.username AS actor_username
                        FROM auth_audit_logs a
                        LEFT JOIN users actor ON actor.id = a.actor_user_id
                        WHERE a.institute_id = ? AND a.event_code IN (
                            'FEE_ACCOUNT_OPENED', 'FEE_ACCOUNT_RECOVERY_OPENED', 'EXTRA_FEE_ADDED', 'FEE_MONTH_CLOSED', 'FEE_MONTH_REOPENED', 'FEE_ACCOUNT_CLOSED', 'FEE_ACCOUNT_REOPENED',
                            'FEE_STRUCTURE_ACTIVATED', 'FEE_STRUCTURE_UPDATED', 'FEE_STRUCTURE_DELETED', 'FEE_STRUCTURE_WITHDRAWN',
                            'FEE_HEAD_CREATED', 'FEE_HEAD_UPDATED', 'FEE_CONCESSION_CREATED', 'FEE_CONCESSION_UPDATED',
                            'FEE_PAYMENT_POSTED', 'FEE_PAYMENT_DATE_CORRECTED', 'FEE_WAIVER_APPROVED', 'FEE_REFUND_APPROVED', 'FEE_REFUND_PAID',
                            'FEE_REVERSAL_APPROVED', 'FEE_REVERSAL_EXECUTED', 'FEE_ADJUSTMENT_APPROVED',
                            'FEE_REFUND_CANCELLED', 'FEE_REVERSAL_CANCELLED',
                            'FEE_WAIVER_REJECTED', 'FEE_ADJUSTMENT_REJECTED', 'FEE_REFUND_REJECTED', 'FEE_REVERSAL_REJECTED',
                            'DUE_DATE_CHANGED', 'FEE_REMINDERS_QUEUED', 'INSTITUTE_MAILBOX_SAVED', 'MESSAGE_SENDER_SAVED', 'REMINDER_MESSAGE_SAVED', 'MESSAGE_TYPE_SAVED', 'MESSAGE_TYPE_DELETED', 'MESSAGES_QUEUED', 'CASH_DRAWER_OPENED', 'CASH_DRAWER_CLOSED', 'CASH_DRAWER_ADJUSTED',
                            'BULK_PAYMENT_POSTING_STARTED', 'BULK_WAIVER_REQUEST_STARTED', 'BULK_REFUND_REQUEST_STARTED'
                        )
                        ORDER BY a.occurred_at DESC LIMIT 100"
            );
            $feeSensitive->execute([$instituteId]);
            $feeData = AuditRecords::withLabels($pdo, $instituteId, $feeSensitive->fetchAll());
        }

        // --- Login History ---
        // Login attempts are attributed to an institute only when the resolved account belongs to
        // exactly one active institute at sign-in time. Never infer visibility from a user who may
        // also belong to other institutes: this report returns rows attributed to this institute only.
        $loginStmt = $pdo->prepare(
            "SELECT la.id, la.normalized_identifier_hash, la.outcome, la.attempted_at,
                    INET6_NTOA(la.ip_address) AS ip_address, la.user_agent_summary,
                    u.username, u.email
             FROM auth_login_attempts la
             LEFT JOIN users u ON u.id = la.user_id
             WHERE la.institute_id = ?
             ORDER BY la.attempted_at DESC, la.id DESC
             LIMIT 100"
        );
        $loginStmt->execute([$instituteId]);
        $loginData = $loginStmt->fetchAll();

        // --- Event Code Summary ---
        $eventSummary = $pdo->prepare(
            "SELECT a.event_code, a.outcome, COUNT(*) AS count
             FROM auth_audit_logs a
             WHERE a.institute_id = ?{$visibilitySql}
             GROUP BY a.event_code, a.outcome
             ORDER BY count DESC"
        );
        $eventSummary->execute([$instituteId]);
        $eventData = $eventSummary->fetchAll();

        ApiResponse::json([
            'audit_logs' => $auditLogs,
            'pagination' => ['total' => $totalCount, 'limit' => $limit, 'offset' => $offset],
            'principal_actions' => $principalData,
            'permission_changes' => $permData,
            'exam_corrections' => $examCorrData,
            'certificate_issues' => $certData,
            'fee_sensitive_ops' => $feeData,
            'login_history' => $loginData,
            'event_summary' => $eventData,
        ]);
    }

    public function auditReportRoutes(string $method, string $path, ?array $session): bool
    {
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/audit-report$#', $path, $matches) === 1) {
            if (!$session) {
                ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            }
            if ($method === 'GET') {
                $this->getAuditReport($session, (int) $matches[1]);
            } else {
                ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
            }
            return true;
        }
        return false;
    }
}
