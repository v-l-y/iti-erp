<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';

final class InstituteOperationsApi extends ApiModule
{


    public function listGlobalMasters(array $session, string $kind): never
    {
        $instituteId = $this->request->integerQuery('institute_id') ?? 0;
        $this->authorizeInstitute($session, $instituteId, 'institute.view');

        $statusFilter = $this->request->query('include_inactive', '') === '1' ? '' : " WHERE status = 'ACTIVE'";
        if ($kind === 'cts-trades') {
            $stmt = $this->db->query(
                "SELECT id, trade_name, dgt_trade_code, trade_code, duration_months, unit_strength, status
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
        $this->authorizeInstitute($session, $instituteId, 'institute.manage');
        $body = $this->validatedBody();
        $tradeId = filter_var($body['cts_trade_id'] ?? null, FILTER_VALIDATE_INT);
        $unitNumber = filter_var($body['unit_number'] ?? null, FILTER_VALIDATE_INT);
        $orderNumber = isset($body['affiliation_order_number'])
            ? trim((string) $body['affiliation_order_number']) : null;
        if (!$tradeId || !$unitNumber || $unitNumber < 1 || $unitNumber > 40
            || ($orderNumber !== null && strlen($orderNumber) > 100)) {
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
        } catch (PDOException $error) {
            if ((string) $error->getCode() === '23000') {
                ApiResponse::error('TRADE_UNIT_EXISTS', 'This trade unit number is already registered for the institute and trade.', 409);
            }
            throw $error;
        }

        ApiResponse::json(['id' => (int) $pdo->lastInsertId()], 201);
    }

    public function listItsu(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $stmt = $this->db->prepare(
            "SELECT g.id, g.trade_unit_id, u.cts_trade_id, t.trade_name, t.duration_months, u.unit_number,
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
        $this->authorizeInstitute($session, $instituteId, 'institute.manage');
        $body = $this->validatedBody();
        $unitId = filter_var($body['trade_unit_id'] ?? null, FILTER_VALIDATE_INT);
        $shiftId = filter_var($body['shift_id'] ?? null, FILTER_VALIDATE_INT);
        $dst = $body['is_dst_affiliated'] ?? null;
        if (!$unitId || !$shiftId || !in_array($dst, [true, false, 0, 1, '0', '1'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'ITSU details do not match the schema.', 422);
        }

        $pdo = $this->db;
        $unit = $pdo->prepare(
            "SELECT u.id FROM trade_units u
             JOIN cts_trades t ON t.id = u.cts_trade_id AND t.status = 'ACTIVE'
             WHERE u.id = ? AND u.institute_id = ? AND u.status = 'ACTIVE'"
        );
        $unit->execute([$unitId, $instituteId]);
        if (!$unit->fetchColumn()) {
            ApiResponse::error('TRADE_UNIT_NOT_FOUND', 'The selected trade unit is not active in this institute.', 422);
        }
        $shift = $pdo->prepare("SELECT id FROM shifts WHERE id = ? AND status = 'ACTIVE'");
        $shift->execute([$shiftId]);
        if (!$shift->fetchColumn()) {
            ApiResponse::error('SHIFT_NOT_FOUND', 'The selected shift is not active.', 422);
        }

        try {
            $stmt = $pdo->prepare(
                "INSERT INTO itsu_register (institute_id, trade_unit_id, shift_id, is_dst_affiliated, status)
                 VALUES (?, ?, ?, ?, 'ACTIVE')"
            );
            $stmt->execute([$instituteId, $unitId, $shiftId, (int) $dst]);
        } catch (PDOException $error) {
            if ((string) $error->getCode() === '23000') {
                ApiResponse::error('ITSU_EXISTS', 'This trade unit and shift are already registered together.', 409);
            }
            throw $error;
        }

        ApiResponse::json(['id' => (int) $pdo->lastInsertId()], 201);
    }

    public function createGlobalMaster(array $session, int $instituteId, string $kind): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'masters.manage');
        $body=$this->validatedBody();$pdo=$this->db;
        try{
            if($kind==='cts-trades'){
                $name=trim((string)($body['trade_name']??''));$dgt=trim((string)($body['dgt_trade_code']??''));$code=isset($body['trade_code'])?trim((string)$body['trade_code']):null;
                $duration=filter_var($body['duration_months']??null,FILTER_VALIDATE_INT);$strength=filter_var($body['unit_strength']??null,FILTER_VALIDATE_INT);
                if($name===''||strlen($name)>200||$dgt===''||strlen($dgt)>50||($code!==null&&strlen($code)>50)||!$duration||$duration<1||$duration>65535||!$strength||$strength<1||$strength>65535)ApiResponse::error('VALIDATION_FAILED','CTS trade details are invalid.',422);
                $stmt=$pdo->prepare("INSERT INTO cts_trades (trade_name,dgt_trade_code,trade_code,duration_months,unit_strength,status) VALUES (?,?,?,?,?,'ACTIVE')");
                $stmt->execute([$name,$dgt,$code===''?null:$code,$duration,$strength]);
            }else{
                $number=filter_var($body['shift_number']??null,FILTER_VALIDATE_INT);$name=trim((string)($body['shift_name']??''));
                if(!$number||$number<1||$number>65535||$name===''||strlen($name)>100)ApiResponse::error('VALIDATION_FAILED','Shift details are invalid.',422);
                $stmt=$pdo->prepare("INSERT INTO shifts (shift_number,shift_name,status) VALUES (?,?,'ACTIVE')");
                $stmt->execute([$number,$name]);
            }
        }catch(PDOException $error){
            if((string)$error->getCode()==='23000')ApiResponse::error('MASTER_VALUE_EXISTS','CTS trade code or shift number already exists.',409);
            throw $error;
        }
        ApiResponse::json(['id'=>(int)$pdo->lastInsertId()],201);
    }

    public function updateGlobalMasterStatus(array $session, int $instituteId, string $kind, int $masterId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'masters.manage');
        $status = $this->validatedBody()['status'] ?? null;
        if (!in_array($status, ['ACTIVE','INACTIVE'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Master status must be ACTIVE or INACTIVE.', 422);
        }
        $table = $kind === 'cts-trades' ? 'cts_trades' : 'shifts';
        $pdo = $this->db;
        $exists = $pdo->prepare("SELECT id FROM {$table} WHERE id = ?");
        $exists->execute([$masterId]);
        if (!$exists->fetchColumn()) {
            ApiResponse::error('MASTER_NOT_FOUND', 'Shared master record was not found.', 404);
        }
        $update = $pdo->prepare("UPDATE {$table} SET status = ? WHERE id = ?");
        $update->execute([$status, $masterId]);
        ApiResponse::json(['id' => $masterId, 'status' => $status]);
    }

    public function updateInstituteMasterStatus(array $session, int $instituteId, string $kind, int $recordId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'institute.manage');
        $status = $this->validatedBody()['status'] ?? null;
        if (!in_array($status, ['ACTIVE','INACTIVE'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Record status must be ACTIVE or INACTIVE.', 422);
        }
        $table = $kind === 'trade-units' ? 'trade_units' : 'itsu_register';
        $pdo = $this->db;
        $exists = $pdo->prepare("SELECT id FROM {$table} WHERE id = ? AND institute_id = ?");
        $exists->execute([$recordId, $instituteId]);
        if (!$exists->fetchColumn()) {
            ApiResponse::error('CORE_RECORD_NOT_FOUND', 'Institute record was not found.', 404);
        }
        $update = $pdo->prepare("UPDATE {$table} SET status = ? WHERE id = ? AND institute_id = ?");
        $update->execute([$status, $recordId, $instituteId]);
        ApiResponse::json(['id' => $recordId, 'status' => $status]);
    }

    public function coreRoutes(string $method, string $path, ?array $session): bool
    {
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/(trade-units|itsu)/([1-9][0-9]*)/status$#', $path, $matches) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method !== 'POST') ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
            $this->updateInstituteMasterStatus($session, (int) $matches[1], $matches[2], (int) $matches[3]);
        }

        if (preg_match('#^/api/master/(cts-trades|shifts)/([1-9][0-9]*)/status$#', $path, $matches) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method !== 'POST') ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
            $this->updateGlobalMasterStatus(
                $session,
                $this->request->integerQuery('institute_id') ?? 0,
                $matches[1],
                (int) $matches[2]
            );
        }

        if (in_array($method, ['GET','POST'], true) && in_array($path, ['/api/master/cts-trades', '/api/master/shifts'], true)) {
            if (!$session) {
                ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            }
            $kind = str_ends_with($path, 'cts-trades') ? 'cts-trades' : 'shifts';
            if ($method === 'GET') $this->listGlobalMasters($session, $kind);
            $this->createGlobalMaster($session, $this->request->integerQuery('institute_id') ?? 0, $kind);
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
