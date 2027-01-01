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
            // Only the trades this institute runs: those with an active, affiliated unit.
            $stmt = $this->db->prepare(
                "SELECT DISTINCT t.id, t.trade_name, t.dgt_trade_code, t.trade_code, t.duration_months, t.unit_strength, t.trade_category, t.status
                 FROM cts_trades t
                 JOIN trade_units u ON u.cts_trade_id = t.id
                 WHERE u.institute_id = ? AND u.status = 'ACTIVE' AND u.affiliation_status = 'AFFILIATED'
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

    public function listTradeUnits(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->prepare(
            "SELECT u.id, u.cts_trade_id, t.trade_name, t.dgt_trade_code, t.trade_code,
                    t.duration_months, t.unit_strength, u.unit_number,
                    u.affiliation_order_number, u.affiliation_status, u.status
             FROM trade_units u
             JOIN cts_trades t ON t.id = u.cts_trade_id
             WHERE u.institute_id = ?
             ORDER BY t.trade_name, u.unit_number, u.id"
        );
        $stmt->execute([$instituteId]);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function createTradeUnit(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'units.manage');
        $body = $this->validatedBody();
        $tradeId = self::integerValue($body['cts_trade_id'] ?? null);
        $unitNumber = self::integerValue($body['unit_number'] ?? null);
        $orderNumber = isset($body['affiliation_order_number'])
            ? trim((string) $body['affiliation_order_number']) : null;
        if (!$tradeId || !$unitNumber || $unitNumber < 1 || $unitNumber > 40
            || ($orderNumber !== null && Text::length($orderNumber) > 100)) {
            ApiResponse::error('VALIDATION_FAILED', 'Trade unit details do not match the schema.', 422);
        }

        $pdo = $this->db;
        $trade = $pdo->prepare("SELECT id FROM cts_trades WHERE id = ? AND status = 'ACTIVE'");
        $trade->execute([$tradeId]);
        if (!$trade->fetchColumn()) {
            ApiResponse::error('CTS_TRADE_NOT_FOUND', 'The selected CTS trade is not active.', 422);
        }

        try {
            $stmt = $pdo->prepare(
                "INSERT INTO trade_units (institute_id, cts_trade_id, unit_number, affiliation_order_number, affiliation_status, status)
                 VALUES (?, ?, ?, ?, 'PENDING', 'ACTIVE')"
            );
            $stmt->execute([$instituteId, $tradeId, $unitNumber, $orderNumber === '' ? null : $orderNumber]);
            $unitId = (int) $pdo->lastInsertId();
            $this->audit((int) $session['user_id'], null, $instituteId, 'TRADE_UNIT_CREATED', 'SUCCESS', 'trade_unit', $unitId);
        } catch (PDOException $error) {
            if ((string) $error->getCode() === '23000') {
                ApiResponse::error('TRADE_UNIT_EXISTS', 'This trade unit number is already registered for the institute and trade.', 409);
            }
            throw $error;
        }

        ApiResponse::json(['id' => $unitId], 201);
    }

    public function listItsu(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->prepare(
            "SELECT g.id, g.trade_unit_id, u.cts_trade_id, t.trade_name, t.duration_months, u.unit_number,
                    u.affiliation_status, u.affiliation_order_number, t.unit_strength,
                    u.status AS unit_status, t.status AS trade_status, s.status AS shift_status,
                    g.shift_id, s.shift_number, s.shift_name, g.is_dst_affiliated, g.status
             FROM itsu_register g
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             JOIN shifts s ON s.id = g.shift_id
             WHERE g.institute_id = ?
             ORDER BY t.trade_name, u.unit_number, s.shift_number, g.id"
        );
        $stmt->execute([$instituteId]);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function createItsu(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'units.manage');
        $body = $this->validatedBody();
        $unitId = self::integerValue($body['trade_unit_id'] ?? null);
        $shiftId = self::integerValue($body['shift_id'] ?? null);
        $dst = $body['is_dst_affiliated'] ?? null;
        if (!$unitId || !$shiftId || !in_array($dst, [true, false, 0, 1, '0', '1'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'ITSU details do not match the schema.', 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $unit = $pdo->prepare(
                "SELECT u.id FROM trade_units u
                 JOIN cts_trades t ON t.id = u.cts_trade_id AND t.status = 'ACTIVE'
                 WHERE u.id = ? AND u.institute_id = ? AND u.status = 'ACTIVE'
                   AND u.affiliation_status = 'AFFILIATED' FOR UPDATE"
            );
            $unit->execute([$unitId, $instituteId]);
            if (!$unit->fetchColumn()) {
                $pdo->rollBack();
                ApiResponse::error('TRADE_UNIT_NOT_ELIGIBLE', 'The selected trade unit must be active and have confirmed affiliation before creating an ITSU.', 422);
            }
            $shift = $pdo->prepare("SELECT id, shift_number FROM shifts WHERE id = ? AND status = 'ACTIVE'");
            $shift->execute([$shiftId]);
            $shiftRow = $shift->fetch();
            if (!$shiftRow) {
                $pdo->rollBack();
                ApiResponse::error('SHIFT_NOT_FOUND', 'The selected shift is not active.', 422);
            }
            AdmissionChecks::requireThirdShiftDst((int) $shiftRow['shift_number'], $dst);
            $stmt = $pdo->prepare(
                "INSERT INTO itsu_register (institute_id, trade_unit_id, shift_id, is_dst_affiliated, status)
                 VALUES (?, ?, ?, ?, 'ACTIVE')"
            );
            $stmt->execute([$instituteId, $unitId, $shiftId, (int) $dst]);
            $itsuId = (int) $pdo->lastInsertId();
            $this->audit((int) $session['user_id'], null, $instituteId, 'ITSU_CREATED', 'SUCCESS', 'itsu', $itsuId);
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') {
                ApiResponse::error('ITSU_EXISTS', 'This trade unit and shift are already registered together.', 409);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }

        ApiResponse::json(['id' => $itsuId], 201);
    }

    public function updateInstituteMasterStatus(array $session, int $instituteId, string $kind, int $recordId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'units.manage');
        $status = $this->validatedBody()['status'] ?? null;
        if (!in_array($status, ['ACTIVE','INACTIVE'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Record status must be ACTIVE or INACTIVE.', 422);
        }
        $table = $kind === 'trade-units' ? 'trade_units' : 'itsu_register';
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            if ($kind === 'itsu' && $status === 'ACTIVE') {
                $eligible = $pdo->prepare(
                    "SELECT g.id, g.is_dst_affiliated, s.shift_number FROM itsu_register g
                     JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
                     JOIN cts_trades t ON t.id = u.cts_trade_id
                     JOIN shifts s ON s.id = g.shift_id
                     WHERE g.id = ? AND g.institute_id = ?
                       AND u.status = 'ACTIVE' AND u.affiliation_status = 'AFFILIATED'
                       AND t.status = 'ACTIVE' AND s.status = 'ACTIVE' FOR UPDATE"
                );
                $eligible->execute([$recordId, $instituteId]);
                $eligibleItsu = $eligible->fetch();
                if (!$eligibleItsu) {
                    $pdo->rollBack();
                    ApiResponse::error('ITSU_NOT_ELIGIBLE', 'Activate this ITSU only after its trade unit affiliation, CTS trade, and shift are active.', 422);
                }
                AdmissionChecks::requireThirdShiftDst((int) $eligibleItsu['shift_number'], $eligibleItsu['is_dst_affiliated']);
            }
            $exists = $pdo->prepare("SELECT id FROM {$table} WHERE id = ? AND institute_id = ? FOR UPDATE");
            $exists->execute([$recordId, $instituteId]);
            if (!$exists->fetchColumn()) {
                $pdo->rollBack();
                ApiResponse::error('CORE_RECORD_NOT_FOUND', 'Institute record was not found.', 404);
            }
            $update = $pdo->prepare("UPDATE {$table} SET status = ? WHERE id = ? AND institute_id = ?");
            $update->execute([$status, $recordId, $instituteId]);
            $this->audit((int) $session['user_id'], null, $instituteId, ($kind === 'trade-units' ? 'TRADE_UNIT_' : 'ITSU_') . $status, 'SUCCESS', $kind === 'trade-units' ? 'trade_unit' : 'itsu', $recordId);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id' => $recordId, 'status' => $status]);
    }

    public function updateTradeUnitAffiliation(array $session, int $instituteId, int $recordId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'units.manage');
        $body = $this->validatedBody();
        $status = $body['affiliation_status'] ?? null;
        $hasOrderNumber = array_key_exists('affiliation_order_number', $body);
        $orderValue = $hasOrderNumber ? $body['affiliation_order_number'] : null;
        $reasonValue = $body['reason'] ?? null;
        if (($hasOrderNumber && !is_string($orderValue) && $orderValue !== null) || !is_string($reasonValue)) {
            ApiResponse::error('VALIDATION_FAILED', 'Affiliation changes need text values and a reason.', 422);
        }
        $orderNumber = $hasOrderNumber && $orderValue !== null ? trim($orderValue) : null;
        $reason = trim($reasonValue);
        if (!in_array($status, ['PENDING', 'AFFILIATED', 'SUSPENDED', 'DEAFFILIATED'], true)
            || ($orderNumber !== null && Text::length($orderNumber) > 100)
            || ($status === 'AFFILIATED' && ($orderNumber === null || $orderNumber === ''))) {
            ApiResponse::error('VALIDATION_FAILED', 'A confirmed affiliation requires its official order number.', 422);
        }
        if ($reason === '' || Text::length($reason) > 500) {
            ApiResponse::error('VALIDATION_FAILED', 'Give a reason (up to 500 characters) for the affiliation change.', 422);
        }
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $current = $pdo->prepare('SELECT affiliation_status, affiliation_order_number FROM trade_units WHERE id = ? AND institute_id = ? FOR UPDATE');
            $current->execute([$recordId, $instituteId]);
            $before = $current->fetch();
            if (!$before) {
                $pdo->rollBack();
                ApiResponse::error('CORE_RECORD_NOT_FOUND', 'Trade unit was not found.', 404);
            }
            $newOrder = $hasOrderNumber ? ($orderNumber === '' ? null : $orderNumber) : $before['affiliation_order_number'];
            if ($before['affiliation_status'] === $status && $before['affiliation_order_number'] === $newOrder) {
                $pdo->rollBack();
                ApiResponse::error('AFFILIATION_UNCHANGED', 'The trade unit already has this affiliation status and order number.', 409);
            }
            $pdo->prepare('UPDATE trade_units SET affiliation_status = ?, affiliation_order_number = ? WHERE id = ? AND institute_id = ?')
                ->execute([$status, $newOrder, $recordId, $instituteId]);
            $pdo->prepare(
                'INSERT INTO trade_unit_affiliation_history
                 (institute_id, trade_unit_id, previous_status, new_status, previous_order_number, new_order_number, reason, changed_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$instituteId, $recordId, $before['affiliation_status'], $status,
                $before['affiliation_order_number'], $newOrder, $reason, $session['user_id']]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'TRADE_UNIT_AFFILIATION_' . $status, 'SUCCESS', 'trade_unit', $recordId);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id' => $recordId, 'affiliation_status' => $status, 'status' => $status]);
    }

    public function tradeUnitAffiliationHistory(array $session, int $instituteId, int $recordId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->prepare(
            'SELECT h.id, h.previous_status, h.new_status, h.previous_order_number, h.new_order_number, h.reason,
                    h.changed_at, u.username AS changed_by
             FROM trade_unit_affiliation_history h JOIN users u ON u.id = h.changed_by
             WHERE h.institute_id = ? AND h.trade_unit_id = ? ORDER BY h.changed_at DESC, h.id DESC'
        );
        $stmt->execute([$instituteId, $recordId]);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function coreRoutes(string $method, string $path, ?array $session): bool
    {
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/trade-units/([1-9][0-9]*)/affiliation-history$#', $path, $matches) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method !== 'GET') ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
            $this->tradeUnitAffiliationHistory($session, (int) $matches[1], (int) $matches[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/trade-units/([1-9][0-9]*)/affiliation$#', $path, $matches) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method !== 'POST') ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
            $this->updateTradeUnitAffiliation($session, (int) $matches[1], (int) $matches[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/(trade-units|itsu)/([1-9][0-9]*)/status$#', $path, $matches) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method !== 'POST') ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
            $this->updateInstituteMasterStatus($session, (int) $matches[1], $matches[2], (int) $matches[3]);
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
                if ($method === 'POST') $this->createTradeUnit($session, $instituteId);
            }
            if ($matches[2] === 'itsu') {
                if ($method === 'GET') $this->listItsu($session, $instituteId);
                if ($method === 'POST') $this->createItsu($session, $instituteId);
            }
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        return false;
    }
}
