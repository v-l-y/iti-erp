<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';

final class AdmissionReportApi extends ApiModule
{
    public function getAdmissionReport(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'admission.view');
        $pdo = $this->db;

        // --- Overall Funnel Summary ---
        $funnel = $pdo->prepare(
            "SELECT
                COUNT(*) AS total_applications,
                SUM(CASE WHEN a.admission_status = 'PENDING' THEN 1 ELSE 0 END) AS pending,
                SUM(CASE WHEN a.admission_status = 'CORRECTION_REQUIRED' THEN 1 ELSE 0 END) AS correction_required,
                SUM(CASE WHEN a.admission_status = 'APPROVED' THEN 1 ELSE 0 END) AS approved,
                SUM(CASE WHEN a.admission_status = 'REJECTED' THEN 1 ELSE 0 END) AS rejected,
                SUM(CASE WHEN a.admission_status = 'WITHDRAWN' OR e.status = 'WITHDRAWN' THEN 1 ELSE 0 END) AS withdrawn,
                SUM(CASE WHEN a.admission_status = 'CANCELLED' OR e.status = 'CANCELLED' THEN 1 ELSE 0 END) AS cancelled,
                SUM(CASE WHEN a.portal_status = 'NOT_TRACKED' THEN 1 ELSE 0 END) AS portal_not_tracked,
                SUM(CASE WHEN a.portal_status = 'SENT_BACK' THEN 1 ELSE 0 END) AS portal_sent_back,
                SUM(CASE WHEN a.portal_status = 'DET_UPLOADED' THEN 1 ELSE 0 END) AS portal_det_uploaded,
                SUM(CASE WHEN a.portal_status = 'SIDH_VERIFIED' THEN 1 ELSE 0 END) AS portal_verified,
                SUM(CASE WHEN a.prn IS NOT NULL AND a.prn <> '' THEN 1 ELSE 0 END) AS with_prn,
                SUM(CASE WHEN a.admission_status = 'APPROVED' AND e.status = 'PROVISIONAL' THEN 1 ELSE 0 END) AS provisional,
                SUM(CASE WHEN a.admission_status = 'APPROVED' AND e.status = 'ACTIVE' THEN 1 ELSE 0 END) AS enrolled,
                SUM(CASE WHEN a.admission_status = 'APPROVED' AND f.id IS NOT NULL THEN 1 ELSE 0 END) AS fee_account_opened
             FROM admissions a
             LEFT JOIN enrollments e ON e.admission_id = a.id AND e.institute_id = a.institute_id
             LEFT JOIN student_fee_accounts f ON f.enrollment_id = e.id AND f.institute_id = e.institute_id
             WHERE a.institute_id = ?"
        );
        $funnel->execute([$instituteId]);
        $funnelData = $funnel->fetch(PDO::FETCH_ASSOC);

        // --- Funnel by Batch ---
        $byBatch = $pdo->prepare(
            "SELECT
                b.id AS batch_id, b.batch_code, b.status AS batch_status,
                t.trade_name, t.dgt_trade_code, u.unit_number, s.shift_name,
                ai.training_pattern, acs.session_year, acs.session_code,
                COUNT(a.id) AS total_applications,
                SUM(CASE WHEN a.admission_status = 'PENDING' THEN 1 ELSE 0 END) AS pending,
                SUM(CASE WHEN a.admission_status = 'CORRECTION_REQUIRED' THEN 1 ELSE 0 END) AS correction_required,
                SUM(CASE WHEN a.admission_status = 'APPROVED' THEN 1 ELSE 0 END) AS approved,
                SUM(CASE WHEN a.admission_status = 'REJECTED' THEN 1 ELSE 0 END) AS rejected,
                SUM(CASE WHEN a.admission_status = 'WITHDRAWN' OR e.status = 'WITHDRAWN' THEN 1 ELSE 0 END) AS withdrawn,
                SUM(CASE WHEN a.admission_status = 'CANCELLED' OR e.status = 'CANCELLED' THEN 1 ELSE 0 END) AS cancelled,
                SUM(CASE WHEN a.portal_status = 'NOT_TRACKED' THEN 1 ELSE 0 END) AS portal_not_tracked,
                SUM(CASE WHEN a.portal_status = 'SENT_BACK' THEN 1 ELSE 0 END) AS portal_sent_back,
                SUM(CASE WHEN a.portal_status = 'DET_UPLOADED' THEN 1 ELSE 0 END) AS portal_det_uploaded,
                SUM(CASE WHEN a.portal_status = 'SIDH_VERIFIED' THEN 1 ELSE 0 END) AS portal_verified,
                SUM(CASE WHEN a.prn IS NOT NULL AND a.prn <> '' THEN 1 ELSE 0 END) AS with_prn,
                SUM(CASE WHEN a.admission_status = 'APPROVED' AND e.status = 'PROVISIONAL' THEN 1 ELSE 0 END) AS provisional,
                SUM(CASE WHEN a.admission_status = 'APPROVED' AND e.status = 'ACTIVE' THEN 1 ELSE 0 END) AS enrolled,
                SUM(CASE WHEN a.admission_status = 'APPROVED' AND f.id IS NOT NULL THEN 1 ELSE 0 END) AS fee_account_opened,
                SUM(CASE WHEN " . SeatRule::occupiedSql('a') . " THEN 1 ELSE 0 END) AS occupied_seats,
                t.unit_strength AS seat_capacity
             FROM batches b
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             JOIN shifts s ON s.id = g.shift_id
             JOIN academic_intakes ai ON ai.id = b.academic_intake_id
             JOIN academic_sessions acs ON acs.id = ai.academic_session_id
             LEFT JOIN admissions a ON a.batch_id = b.id AND a.institute_id = b.institute_id
             LEFT JOIN enrollments e ON e.admission_id = a.id AND e.institute_id = a.institute_id
             LEFT JOIN student_fee_accounts f ON f.enrollment_id = e.id AND f.institute_id = e.institute_id
             WHERE b.institute_id = ?
             GROUP BY b.id
             ORDER BY acs.session_year DESC, t.trade_name, b.batch_code"
        );
        $byBatch->execute([$instituteId]);
        $batchData = $byBatch->fetchAll(PDO::FETCH_ASSOC);

        // --- Funnel by Month (application created_at) ---
        $byMonth = $pdo->prepare(
            "SELECT DATE_FORMAT(CONVERT_TZ(a.created_at, '+00:00', '+05:30'), '%Y-%m') AS month,
                    COUNT(*) AS total,
                    SUM(CASE WHEN a.admission_status = 'PENDING' THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN a.admission_status = 'APPROVED' THEN 1 ELSE 0 END) AS approved,
                    SUM(CASE WHEN a.admission_status = 'REJECTED' THEN 1 ELSE 0 END) AS rejected
             FROM admissions a
             WHERE a.institute_id = ? AND a.created_at >= UTC_TIMESTAMP() - INTERVAL 12 MONTH
             GROUP BY month ORDER BY month"
        );
        $byMonth->execute([$instituteId]);
        $monthlyData = $byMonth->fetchAll();

        // --- Detailed Applications (with filters) ---
        // Support query params: batch_id, status, portal_status, date_from, date_to, search
        $where = ['a.institute_id = ?'];
        $params = [$instituteId];

        $batchId = $this->request->integerQuery('batch_id');
        if ($batchId) { $where[] = 'a.batch_id = ?'; $params[] = $batchId; }

        $status = $this->request->query('status');
        if ($status && in_array($status, ['PENDING','CORRECTION_REQUIRED','APPROVED','REJECTED','WITHDRAWN','CANCELLED'], true)) {
            $where[] = 'a.admission_status = ?'; $params[] = $status;
        }

        $portalStatus = $this->request->query('portal_status');
        if ($portalStatus && in_array($portalStatus, ['NOT_TRACKED','SENT_BACK','DET_UPLOADED','SIDH_VERIFIED'], true)) {
            $where[] = 'a.portal_status = ?'; $params[] = $portalStatus;
        }

        $dateFrom = $this->request->query('date_from');
        if ($dateFrom && DateValue::isValid($dateFrom)) {
            // Dates are the IST calendar dates shown in the report; stored timestamps are UTC.
            $where[] = "DATE(CONVERT_TZ(a.created_at, '+00:00', '+05:30')) >= ?"; $params[] = $dateFrom;
        }

        $dateTo = $this->request->query('date_to');
        if ($dateTo && DateValue::isValid($dateTo)) {
            $where[] = "DATE(CONVERT_TZ(a.created_at, '+00:00', '+05:30')) <= ?"; $params[] = $dateTo;
        }

        $search = $this->request->query('q');
        if ($search && strlen($search) >= 2) {
            $where[] = '(a.application_number LIKE ? OR st.full_name LIKE ? OR st.mobile_number LIKE ? OR a.state_registration_number LIKE ?)';
            $like = '%' . $search . '%';
            $params[] = $like; $params[] = $like; $params[] = $like; $params[] = $like;
        }

        $whereSql = implode(' AND ', $where);
        $limit = (int) ($this->request->query('limit') ?? '50');
        $offset = (int) ($this->request->query('offset') ?? '0');
        // Lazy tables sort on the server. Only these columns may appear in ORDER BY; everything else
        // (including unknown or missing parameters) keeps the newest-applications-first default.
        $sortFields = [
            'application_number' => 'a.application_number', 'full_name' => 'st.full_name',
            'mobile_number' => 'st.mobile_number', 'email' => 'st.email', 'batch_code' => 'b.batch_code',
            'trade_name' => 't.trade_name', 'admission_status' => 'a.admission_status',
            'portal_status' => 'a.portal_status', 'prn' => 'a.prn',
            'state_registration_number' => 'a.state_registration_number', 'admitted_on' => 'a.admitted_on',
            'created_at' => 'a.created_at', 'enrollment_status' => 'e.status', 'fee_account_status' => 'f.account_status',
        ];
        $sortField = $this->request->query('sort_field');
        $sortOrder = strtolower((string) ($this->request->query('sort_order') ?? 'desc'));
        $direction = $sortOrder === 'asc' ? 'ASC' : 'DESC';
        $orderBy = is_string($sortField) && isset($sortFields[$sortField])
            ? "{$sortFields[$sortField]} {$direction}, a.id {$direction}"
            : 'a.created_at DESC, a.id DESC';

        $listSql = "SELECT a.id, a.application_number, a.admission_status, a.portal_status, a.portal_return_stage, a.prn,
                           a.state_registration_number, a.admitted_on, a.created_at,
                           st.full_name, st.mobile_number, st.email,
                           b.batch_code, t.trade_name, u.unit_number, s.shift_name,
                           e.id AS enrollment_id, e.status AS enrollment_status,
                           f.id AS fee_account_id, f.account_status AS fee_account_status
                    FROM admissions a
                    JOIN students st ON st.id = a.student_id AND st.institute_id = a.institute_id
                    JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
                    JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
                    JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
                    JOIN cts_trades t ON t.id = u.cts_trade_id
                    JOIN shifts s ON s.id = g.shift_id
                    LEFT JOIN enrollments e ON e.admission_id = a.id AND e.institute_id = a.institute_id
                    LEFT JOIN student_fee_accounts f ON f.enrollment_id = e.id AND f.institute_id = e.institute_id
                    WHERE {$whereSql}
                    ORDER BY {$orderBy} LIMIT ? OFFSET ?";

        $params[] = $limit; $params[] = $offset;
        $listStmt = $pdo->prepare($listSql);
        $listStmt->execute($params);
        $applications = $listStmt->fetchAll();

        // Count total for pagination
        $countSql = "SELECT COUNT(*) FROM admissions a
                     JOIN students st ON st.id = a.student_id AND st.institute_id = a.institute_id
                     JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
                     WHERE {$whereSql}";
        $countStmt = $pdo->prepare($countSql);
        array_pop($params); array_pop($params); // remove limit, offset
        $countStmt->execute($params);
        $totalCount = (int) $countStmt->fetchColumn();

        // --- Category/Disability Breakdown ---
        $categoryBreakdown = $pdo->prepare(
            "SELECT
                st.category,
                st.state_reservation_category,
                st.has_disability,
                COUNT(*) AS count
             FROM admissions a
             JOIN students st ON st.id = a.student_id AND st.institute_id = a.institute_id
             WHERE a.institute_id = ?
             GROUP BY st.category, st.state_reservation_category, st.has_disability"
        );
        $categoryBreakdown->execute([$instituteId]);
        $categoryData = $categoryBreakdown->fetchAll();

        // --- Gender Breakdown ---
        $genderBreakdown = $pdo->prepare(
            "SELECT st.gender, COUNT(*) AS count
             FROM admissions a JOIN students st ON st.id = a.student_id AND st.institute_id = a.institute_id
             WHERE a.institute_id = ?
             GROUP BY st.gender"
        );
        $genderBreakdown->execute([$instituteId]);
        $genderData = $genderBreakdown->fetchAll();

        // --- Age Distribution ---
        $ageDist = $pdo->prepare(
            "SELECT
                CASE
                    WHEN TIMESTAMPDIFF(YEAR, st.date_of_birth, a.admitted_on) < 16 THEN '<16'
                    WHEN TIMESTAMPDIFF(YEAR, st.date_of_birth, a.admitted_on) BETWEEN 16 AND 18 THEN '16-18'
                    WHEN TIMESTAMPDIFF(YEAR, st.date_of_birth, a.admitted_on) BETWEEN 19 AND 21 THEN '19-21'
                    WHEN TIMESTAMPDIFF(YEAR, st.date_of_birth, a.admitted_on) BETWEEN 22 AND 25 THEN '22-25'
                    ELSE '>25'
                END AS age_group,
                COUNT(*) AS count
             FROM admissions a JOIN students st ON st.id = a.student_id AND st.institute_id = a.institute_id
             WHERE a.institute_id = ?
             GROUP BY age_group ORDER BY age_group"
        );
        $ageDist->execute([$instituteId]);
        $ageData = $ageDist->fetchAll();

        ApiResponse::json([
            'funnel' => $funnelData,
            'by_batch' => $batchData,
            'monthly' => $monthlyData,
            'applications' => $applications,
            'pagination' => ['total' => $totalCount, 'limit' => $limit, 'offset' => $offset],
            'category_breakdown' => $categoryData,
            'gender_breakdown' => $genderData,
            'age_distribution' => $ageData,
        ]);
    }

    public function admissionReportRoutes(string $method, string $path, ?array $session): bool
    {
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/admission-report$#', $path, $matches) === 1) {
            if (!$session) {
                ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            }
            if ($method === 'GET') {
                $this->getAdmissionReport($session, (int) $matches[1]);
            } else {
                ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
            }
            return true;
        }
        return false;
    }
}
