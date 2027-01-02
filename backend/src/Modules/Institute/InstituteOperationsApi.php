<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/../Academic/AdmissionChecks.php';

final class InstituteOperationsApi extends ApiModule
{

    /**
     * Accept a JSON integer or a digit-only string. FILTER_VALIDATE_INT also accepts booleans and
     * floats, which would silently turn true into ID 1.
     */
    private static function integerValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (!is_string($value) || preg_match('/\A[0-9]+\z/', $value) !== 1) {
            return null;
        }
        $digits = ltrim($value, '0');
        if ($digits === '') {
            return 0;
        }
        $integer = (int) $digits;
        return (string) $integer === $digits ? $integer : null;
    }


    public function listGlobalMasters(array $session, string $kind): never
    {
        $instituteId = $this->request->integerQuery('institute_id') ?? 0;
        $this->authorizeInstitute($session, $instituteId, 'institute.view');

        $statusFilter = $this->request->query('include_inactive', '') === '1' ? '' : " WHERE status = 'ACTIVE'";
        if ($kind === 'cts-trades' && $this->request->query('scope', '') === 'institute') {
            // Only the trades this institute runs: those with an active, affiliated ITSU.
            $stmt = $this->db->prepare(
                "SELECT DISTINCT t.id, t.trade_name, t.dgt_trade_code, t.trade_code, t.duration_months, t.unit_strength, t.trade_category, t.status
                 FROM cts_trades t
                 JOIN trade_units u ON u.cts_trade_id = t.id
                 JOIN itsu_register g ON g.trade_unit_id = u.id AND g.institute_id = u.institute_id
                 WHERE u.institute_id = ? AND g.status = 'ACTIVE' AND g.affiliation_status = 'AFFILIATED'
                   AND t.status = 'ACTIVE'
                 ORDER BY t.trade_name, t.id"
            );
            $stmt->execute([$instituteId]);
        } elseif ($kind === 'cts-trades') {
            $stmt = $this->db->query(
                "SELECT id, trade_name, dgt_trade_code, trade_code, duration_months, unit_strength, trade_category, status
                 FROM cts_trades{$statusFilter} ORDER BY trade_name, id"
            );
        } else {
            $stmt = $this->db->query(
                "SELECT id, shift_number, shift_name, status
                 FROM shifts{$statusFilter} ORDER BY shift_number, id"
            );
        }
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    /** One row for each trade, with its units by shift as a DGT order writes them: "4 (2+2)". */
    public function listTradeUnits(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        // Shifts 6 to 8 are the same units in six-month session II, so they are not counted again.
        $stmt = $this->db->prepare(
            "SELECT t.id, t.trade_name, t.dgt_trade_code, t.trade_code, t.duration_months, t.unit_strength,
                    SUM(s.shift_number = 1 AND g.affiliation_status = 'AFFILIATED') AS shift_1_units,
                    SUM(s.shift_number = 2 AND g.affiliation_status = 'AFFILIATED') AS shift_2_units,
                    SUM(s.shift_number = 3 AND g.affiliation_status = 'AFFILIATED') AS shift_3_units,
                    SUM(s.shift_number <= 3 AND g.affiliation_status = 'AFFILIATED') AS total_units,
                    SUM(s.shift_number <= 3 AND g.affiliation_status <> 'AFFILIATED') AS not_affiliated_units
             FROM itsu_register g
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             JOIN shifts s ON s.id = g.shift_id
             WHERE g.institute_id = ?
             GROUP BY t.id
             ORDER BY t.trade_name, t.id"
        );
        $stmt->execute([$instituteId]);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    /** @return array{number: string, date: ?string, session_year: ?int} the order as the official letter gives it */
    private function affiliationOrder(array $body): array
    {
        $number = $body['affiliation_order_number'] ?? null;
        $date = $body['affiliation_order_date'] ?? null;
        $year = $body['affiliation_session_year'] ?? null;
        $fields = [];
        if (!is_string($number) || trim($number) === '' || Text::length(trim($number)) > 100) {
            $fields['affiliation_order_number'] = 'Enter the order number from the affiliation order (up to 100 characters).';
        }
        if ($date === '') $date = null;
        if ($date !== null && (!is_string($date) || !DateValue::isValid($date) || $date > DateValue::todayIst())) {
            $fields['affiliation_order_date'] = 'Enter the date of the order; it cannot be in the future.';
        }
        if ($year === '') $year = null;
        $sessionYear = $year === null ? null : self::integerValue($year);
        if ($year !== null && ($sessionYear === null || $sessionYear < 1950 || $sessionYear > (int) substr(DateValue::todayIst(), 0, 4) + 1)) {
            $fields['affiliation_session_year'] = 'Enter the four-digit year the session starts, for example 2026.';
        }
        if ($fields) ApiResponse::error('VALIDATION_FAILED', 'Check the affiliation order details.', 422, $fields);
        return ['number' => trim($number), 'date' => $date, 'session_year' => $sessionYear];
    }

    private function recordAffiliation(int $instituteId, int $itsuId, array $before, array $after, string $reason, int $actorId): void
    {
        $this->db->prepare(
            'INSERT INTO itsu_affiliation_history
             (institute_id, itsu_register_id, previous_status, new_status, previous_order_number, new_order_number,
              previous_order_date, new_order_date, previous_session_year, new_session_year, reason, changed_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$instituteId, $itsuId, $before['affiliation_status'], $after['affiliation_status'],
            $before['affiliation_order_number'], $after['affiliation_order_number'],
            $before['affiliation_order_date'], $after['affiliation_order_date'],
            $before['affiliation_session_year'], $after['affiliation_session_year'], $reason, $actorId]);
    }

    /**
     * Records one affiliation order for a trade: the units it gives in each shift. Missing units are added with the
     * lowest free unit number of the shift, since DGT numbers the units of each shift from 1. Units already recorded on the
     * same order are counted, so sending an order again adds nothing and only completes its date and session.
     */
    public function addAffiliationOrder(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'units.manage');
        $body = $this->validatedBody();
        $tradeId = self::integerValue($body['cts_trade_id'] ?? null);
        $dst = $body['is_dst_affiliated'] ?? null;
        $units = [];
        foreach ([1, 2, 3] as $shift) {
            $count = self::integerValue($body["shift_{$shift}_units"] ?? 0);
            if ($count === null || $count < 0 || $count > 40) {
                ApiResponse::error('VALIDATION_FAILED', 'Units of a shift must be a number from 0 to 40.', 422,
                    ["shift_{$shift}_units" => 'Enter a number from 0 to 40.']);
            }
            $units[$shift] = $count;
        }
        if (!$tradeId || !in_array($dst, [true, false, 0, 1, '0', '1'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Choose the trade and whether the order is under DST.', 422);
        }
        if (array_sum($units) === 0) {
            ApiResponse::error('VALIDATION_FAILED', 'Enter the units the order gives in at least one shift.', 422,
                ['shift_1_units' => 'Enter the units of at least one shift.']);
        }
        if ($units[3] > 0) AdmissionChecks::requireThirdShiftDst(3, $dst);
        $order = $this->affiliationOrder($body);

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            // One order at a time for an institute, so two saves cannot take the same unit number.
            $pdo->prepare('SELECT id FROM institutes WHERE id = ? FOR UPDATE')->execute([$instituteId]);
            $trade = $pdo->prepare("SELECT duration_months FROM cts_trades WHERE id = ? AND status = 'ACTIVE'");
            $trade->execute([$tradeId]);
            $months = $trade->fetchColumn();
            if ($months === false) {
                $pdo->rollBack();
                ApiResponse::error('CTS_TRADE_NOT_FOUND', 'The selected CTS trade is not active.', 422);
            }
            $shiftIds = $pdo->query("SELECT shift_number, id FROM shifts WHERE status = 'ACTIVE'")->fetchAll(PDO::FETCH_KEY_PAIR);
            $existing = $pdo->prepare(
                'SELECT g.id, g.trade_unit_id, u.unit_number, s.shift_number, g.affiliation_status, g.affiliation_order_number,
                        g.affiliation_order_date, g.affiliation_session_year
                 FROM itsu_register g JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
                 JOIN shifts s ON s.id = g.shift_id
                 WHERE g.institute_id = ? AND u.cts_trade_id = ? FOR UPDATE'
            );
            $existing->execute([$instituteId, $tradeId]);
            $taken = [];
            $onOrder = [1 => 0, 2 => 0, 3 => 0];
            $completed = 0;
            foreach ($existing->fetchAll() as $row) {
                $shift = (int) $row['shift_number'];
                $taken[$shift][(int) $row['unit_number']] = true;
                if (trim((string) $row['affiliation_order_number']) !== $order['number']) continue;
                if (isset($onOrder[$shift])) $onOrder[$shift]++;
                $year = $row['affiliation_session_year'] === null ? null : (int) $row['affiliation_session_year'];
                if (($row['affiliation_order_date'] !== null && $order['date'] !== null && $row['affiliation_order_date'] !== $order['date'])
                    || ($year !== null && $order['session_year'] !== null && $year !== $order['session_year'])) {
                    $pdo->rollBack();
                    ApiResponse::error('AFFILIATION_ORDER_DIFFERS', 'This order number is already recorded for the trade with another date or session. Check the order, or correct the unit in the ITSU register.', 409);
                }
                $after = ['affiliation_order_date' => $row['affiliation_order_date'] ?? $order['date'],
                    'affiliation_session_year' => $year ?? $order['session_year']] + $row;
                if ($after['affiliation_order_date'] === $row['affiliation_order_date'] && $after['affiliation_session_year'] === $year) continue;
                $pdo->prepare('UPDATE itsu_register SET affiliation_order_date = ?, affiliation_session_year = ? WHERE id = ?')
                    ->execute([$after['affiliation_order_date'], $after['affiliation_session_year'], $row['id']]);
                $this->recordAffiliation($instituteId, (int) $row['id'], $row, $after, 'Order date and session completed', (int) $session['user_id']);
                $completed++;
            }

            $new = ['affiliation_status' => 'PENDING', 'affiliation_order_number' => null, 'affiliation_order_date' => null, 'affiliation_session_year' => null];
            $affiliated = ['affiliation_status' => 'AFFILIATED', 'affiliation_order_number' => $order['number'],
                'affiliation_order_date' => $order['date'], 'affiliation_session_year' => $order['session_year']];
            $unit = $pdo->prepare('INSERT INTO trade_units (institute_id, cts_trade_id, unit_number) VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)');
            $itsu = $pdo->prepare(
                "INSERT INTO itsu_register (institute_id, trade_unit_id, shift_id, is_dst_affiliated, affiliation_status,
                    affiliation_order_number, affiliation_order_date, affiliation_session_year, status)
                 VALUES (?, ?, ?, ?, 'AFFILIATED', ?, ?, ?, 'ACTIVE')"
            );
            $added = [];
            foreach ($units as $shift => $count) {
                // A six-month trade runs session I in shifts 1-3 and session II in shifts 6-8 (DGT calendar 2026,
                // Annexure-II row 14), so its unit is registered for both.
                $numbers = (int) $months <= 6 ? [$shift, $shift + 5] : [$shift];
                for ($missing = $count - $onOrder[$shift]; $missing > 0; $missing--) {
                    $number = 1;
                    while (array_filter($numbers, fn(int $item): bool => isset($taken[$item][$number]))) $number++;
                    if ($number > 40) {
                        $pdo->rollBack();
                        ApiResponse::error('VALIDATION_FAILED', "Shift {$shift} cannot have more than 40 units of a trade.", 422);
                    }
                    $unit->execute([$instituteId, $tradeId, $number]);
                    $unitId = (int) $pdo->lastInsertId();
                    foreach ($numbers as $item) {
                        if (!isset($shiftIds[$item])) {
                            $pdo->rollBack();
                            ApiResponse::error('SHIFT_NOT_FOUND', "Shift {$item} is not active in the shift master.", 422);
                        }
                        $itsu->execute([$instituteId, $unitId, $shiftIds[$item], (int) $dst, $order['number'], $order['date'], $order['session_year']]);
                        $itsuId = (int) $pdo->lastInsertId();
                        $taken[$item][$number] = true;
                        $this->recordAffiliation($instituteId, $itsuId, $new, $affiliated, 'Affiliation order recorded', (int) $session['user_id']);
                        $this->audit((int) $session['user_id'], null, $instituteId, 'ITSU_CREATED', 'SUCCESS', 'itsu', $itsuId);
                        $added[] = ['id' => $itsuId, 'unit_number' => $number, 'shift_number' => $item];
                    }
                }
            }
            if (!$added && !$completed) {
                $pdo->rollBack();
                ApiResponse::error('AFFILIATION_UNCHANGED', 'The units of this order are already recorded.', 409);
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        $message = ($added ? count($added) . ' ITSU added.' : 'No new ITSU was needed.')
            . ($completed ? " Order date and session completed on {$completed} ITSU." : '');
        ApiResponse::json(['message' => $message, 'itsu' => $added], $added ? 201 : 200);
    }

    public function listItsu(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->prepare(
            "SELECT g.id, g.trade_unit_id, u.cts_trade_id, t.trade_name, t.duration_months, u.unit_number,
                    g.affiliation_status, g.affiliation_order_number, g.affiliation_order_date, g.affiliation_session_year,
                    t.unit_strength, t.status AS trade_status, s.status AS shift_status,
                    g.shift_id, s.shift_number, s.shift_name, g.is_dst_affiliated, g.status
             FROM itsu_register g
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             JOIN shifts s ON s.id = g.shift_id
             WHERE g.institute_id = ?
             ORDER BY t.trade_name, s.shift_number, u.unit_number, g.id"
        );
        $stmt->execute([$instituteId]);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function updateItsuStatus(array $session, int $instituteId, int $itsuId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'units.manage');
        $status = $this->validatedBody()['status'] ?? null;
        if (!in_array($status, ['ACTIVE','INACTIVE'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Record status must be ACTIVE or INACTIVE.', 422);
        }
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $current = $pdo->prepare(
                'SELECT g.is_dst_affiliated, g.affiliation_status, s.shift_number, s.status AS shift_status, t.status AS trade_status
                 FROM itsu_register g
                 JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
                 JOIN cts_trades t ON t.id = u.cts_trade_id
                 JOIN shifts s ON s.id = g.shift_id
                 WHERE g.id = ? AND g.institute_id = ? FOR UPDATE'
            );
            $current->execute([$itsuId, $instituteId]);
            $row = $current->fetch();
            if (!$row) {
                $pdo->rollBack();
                ApiResponse::error('CORE_RECORD_NOT_FOUND', 'Institute record was not found.', 404);
            }
            if ($status === 'ACTIVE') {
                if ($row['affiliation_status'] !== 'AFFILIATED' || $row['trade_status'] !== 'ACTIVE' || $row['shift_status'] !== 'ACTIVE') {
                    $pdo->rollBack();
                    ApiResponse::error('ITSU_NOT_ELIGIBLE', 'Activate this ITSU only when it is affiliated and its CTS trade and shift are active.', 422);
                }
                AdmissionChecks::requireThirdShiftDst((int) $row['shift_number'], $row['is_dst_affiliated']);
            }
            $pdo->prepare('UPDATE itsu_register SET status = ? WHERE id = ? AND institute_id = ?')->execute([$status, $itsuId, $instituteId]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'ITSU_' . $status, 'SUCCESS', 'itsu', $itsuId);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id' => $itsuId, 'status' => $status]);
    }

    /** Suspends, de-affiliates or affiliates one ITSU, or records a renewed or corrected order on it. */
    public function updateItsuAffiliation(array $session, int $instituteId, int $itsuId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'units.manage');
        $body = $this->validatedBody();
        $status = $body['affiliation_status'] ?? null;
        $reason = is_string($body['reason'] ?? null) ? trim($body['reason']) : '';
        if (!in_array($status, ['AFFILIATED', 'SUSPENDED', 'DEAFFILIATED'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Choose affiliated, suspended or de-affiliated.', 422);
        }
        if ($reason === '' || Text::length($reason) > 500) {
            ApiResponse::error('VALIDATION_FAILED', 'Give a reason (up to 500 characters) for the affiliation change.', 422,
                ['reason' => 'Give a reason, up to 500 characters.']);
        }
        // Only an affiliation order changes the order details; a suspension is explained in the reason.
        $order = $status === 'AFFILIATED' ? $this->affiliationOrder($body) : null;
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $current = $pdo->prepare('SELECT affiliation_status, affiliation_order_number, affiliation_order_date, affiliation_session_year
                FROM itsu_register WHERE id = ? AND institute_id = ? FOR UPDATE');
            $current->execute([$itsuId, $instituteId]);
            $before = $current->fetch();
            if (!$before) {
                $pdo->rollBack();
                ApiResponse::error('CORE_RECORD_NOT_FOUND', 'ITSU was not found.', 404);
            }
            if ($before['affiliation_session_year'] !== null) $before['affiliation_session_year'] = (int) $before['affiliation_session_year'];
            $after = ['affiliation_status' => $status] + ($order ? ['affiliation_order_number' => $order['number'],
                'affiliation_order_date' => $order['date'], 'affiliation_session_year' => $order['session_year']] : []) + $before;
            if (array_diff_assoc($after, $before) === [] && array_diff_assoc($before, $after) === []) {
                $pdo->rollBack();
                ApiResponse::error('AFFILIATION_UNCHANGED', 'The ITSU already has this affiliation status and order.', 409);
            }
            $pdo->prepare('UPDATE itsu_register SET affiliation_status = ?, affiliation_order_number = ?, affiliation_order_date = ?,
                affiliation_session_year = ? WHERE id = ? AND institute_id = ?')
                ->execute([$status, $after['affiliation_order_number'], $after['affiliation_order_date'], $after['affiliation_session_year'], $itsuId, $instituteId]);
            $this->recordAffiliation($instituteId, $itsuId, $before, $after, $reason, (int) $session['user_id']);
            $this->audit((int) $session['user_id'], null, $instituteId, 'ITSU_AFFILIATION_' . $status, 'SUCCESS', 'itsu', $itsuId);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id' => $itsuId, 'affiliation_status' => $status, 'status' => $status]);
    }

    public function itsuAffiliationHistory(array $session, int $instituteId, int $itsuId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->prepare(
            'SELECT h.id, h.previous_status, h.new_status, h.previous_order_number, h.new_order_number,
                    h.previous_order_date, h.new_order_date, h.previous_session_year, h.new_session_year, h.reason,
                    h.changed_at, u.username AS changed_by
             FROM itsu_affiliation_history h JOIN users u ON u.id = h.changed_by
             WHERE h.institute_id = ? AND h.itsu_register_id = ? ORDER BY h.changed_at DESC, h.id DESC'
        );
        $stmt->execute([$instituteId, $itsuId]);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function coreRoutes(string $method, string $path, ?array $session): bool
    {
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/itsu/([1-9][0-9]*)/affiliation-history$#', $path, $matches) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method !== 'GET') ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
            $this->itsuAffiliationHistory($session, (int) $matches[1], (int) $matches[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/itsu/([1-9][0-9]*)/(affiliation|status)$#', $path, $matches) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method !== 'POST') ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
            if ($matches[3] === 'status') $this->updateItsuStatus($session, (int) $matches[1], (int) $matches[2]);
            $this->updateItsuAffiliation($session, (int) $matches[1], (int) $matches[2]);
        }

        if (in_array($path, ['/api/master/cts-trades', '/api/master/shifts'], true)) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method !== 'GET') ApiResponse::error('METHOD_NOT_ALLOWED', 'Global masters are managed from the server CLI.', 405);
            $this->listGlobalMasters($session, basename($path));
        }

        if (preg_match('#^/api/institutes/([1-9][0-9]*)/(trade-units|itsu)$#', $path, $matches) === 1) {
            if (!$session) {
                ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            }
            $instituteId = (int) $matches[1];
            if ($matches[2] === 'trade-units') {
                if ($method === 'GET') $this->listTradeUnits($session, $instituteId);
                if ($method === 'POST') $this->addAffiliationOrder($session, $instituteId);
            }
            if ($matches[2] === 'itsu') {
                if ($method === 'GET') $this->listItsu($session, $instituteId);
            }
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        return false;
    }
}
