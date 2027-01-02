<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/FeePosting.php';
require_once __DIR__ . '/CashDrawer.php';

final class FeeApi extends ApiModule
{
    // The training fee is only in the global fee (global_fee_heads); an institute's own heads are its additional charges.
    private const CHARGE_BASES = ['EVERY_YEAR', 'FIRST_YEAR'];

    public function feeHeads(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'fees.view');
        $stmt = $this->db->prepare(
            'SELECT id, head_code, head_name, description, charge_basis, global_fee_head_id, status
             FROM fee_heads WHERE institute_id = ?' . (($_GET['scope'] ?? null) === 'additional' ? ' AND global_fee_head_id IS NULL' : '') . ' ORDER BY head_name'
        );
        $stmt->execute([$instituteId]);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    public function createFeeHead(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.sensitive');
        $body = $this->validatedBody();
        $code = strtoupper(trim((string) ($body['head_code'] ?? '')));
        $name = trim((string) ($body['head_name'] ?? ''));
        $description = isset($body['description']) ? trim((string) $body['description']) : null;
        $basis = $body['charge_basis'] ?? 'EVERY_YEAR';
        if ($code === '' || Text::length($code) > 40 || $name === '' || Text::length($name) > 150
            || $description === null || $description === '' || Text::length($description) > 500 || !in_array($basis, self::CHARGE_BASES, true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Enter the code, the name and what the fee is for.', 422);
        }
        self::refuseGlobalCode($code);
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare('INSERT INTO fee_heads (institute_id, head_code, head_name, description, charge_basis) VALUES (?, ?, ?, ?, ?)');
            $stmt->execute([$instituteId, $code, $name, $description, $basis]);
            $headId = (int) $this->db->lastInsertId();
            $this->audit((int) $session['user_id'], null, $instituteId, 'FEE_HEAD_CREATED', 'SUCCESS', 'fee_head', $headId);
            $this->db->commit();
        } catch (PDOException $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            if ((string) $error->getCode() === '23000') ApiResponse::error('FEE_HEAD_EXISTS', 'Fee head code already exists.', 409);
            throw $error;
        }
        ApiResponse::json(['id' => $headId], 201);
    }

    public function feeConcessions(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'fees.view');
        $stmt = $this->db->prepare('SELECT id, concession_name, applies_to, percent, charge_scope, course_year, status FROM fee_concessions WHERE institute_id = ? ORDER BY status, concession_name');
        $stmt->execute([$instituteId]);
        ApiResponse::json(['data' => $stmt->fetchAll()]);
    }

    /** Adds or changes a concession. A change counts for new requests only: a waiver keeps the terms it was asked with. */
    public function saveFeeConcession(array $session, int $instituteId, ?int $concessionId = null): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.sensitive');
        $body = $this->validatedBody();
        $name = is_scalar($body['concession_name'] ?? null) ? trim((string) $body['concession_name']) : '';
        $group = $body['applies_to'] ?? null;
        $scope = $body['charge_scope'] ?? 'TRAINING';
        $year = ($body['course_year'] ?? null) === null || $body['course_year'] === '' ? null : filter_var($body['course_year'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2]]);
        $status = $body['status'] ?? 'ACTIVE';
        if ($name === '' || Text::length($name) > 100 || !in_array($group, FeeConcessions::GROUPS, true) || !in_array($scope, FeeConcessions::SCOPES, true)
            || $year === false || !in_array($status, ['ACTIVE', 'INACTIVE'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Concession details are invalid.', 422);
        }
        try {
            $percent = FeePosting::percentInput($body['percent'] ?? null);
        } catch (FeePostingException $error) {
            ApiResponse::error($error->errorCode, $error->getMessage(), $error->status);
        }
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            if ($concessionId === null) {
                $pdo->prepare('INSERT INTO fee_concessions (institute_id, concession_name, applies_to, percent, charge_scope, course_year, status) VALUES (?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$instituteId, $name, $group, $percent, $scope, $year, $status]);
                $id = (int) $pdo->lastInsertId();
            } else {
                $find = $pdo->prepare('SELECT id FROM fee_concessions WHERE id = ? AND institute_id = ? FOR UPDATE');
                $find->execute([$concessionId, $instituteId]);
                if (!$find->fetchColumn()) {
                    $pdo->rollBack();
                    ApiResponse::error('CONCESSION_NOT_FOUND', 'Concession was not found.', 404);
                }
                $pdo->prepare('UPDATE fee_concessions SET concession_name = ?, applies_to = ?, percent = ?, charge_scope = ?, course_year = ?, status = ? WHERE id = ? AND institute_id = ?')
                    ->execute([$name, $group, $percent, $scope, $year, $status, $concessionId, $instituteId]);
                $id = $concessionId;
            }
            $this->audit((int) $session['user_id'], null, $instituteId, $concessionId === null ? 'FEE_CONCESSION_CREATED' : 'FEE_CONCESSION_UPDATED', 'SUCCESS', 'fee_concession', $id);
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') ApiResponse::error('CONCESSION_EXISTS', 'A concession with this name already exists.', 409);
            throw $error;
        }
        ApiResponse::json(['id' => $id], $concessionId === null ? 201 : 200);
    }

    public function feeStructures(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'fees.view');
        $stmt = $this->db->prepare(
            'SELECT f.id, f.cts_trade_id, f.session_year, t.trade_name, t.trade_category, t.duration_months, f.structure_code, f.structure_name,
                    f.version_no, f.effective_from, f.status
             FROM fee_structures f JOIN cts_trades t ON t.id = f.cts_trade_id
             WHERE f.institute_id = ? ORDER BY f.session_year DESC, t.trade_name, f.version_no DESC'
        );
        $stmt->execute([$instituteId]);
        $structures = $stmt->fetchAll();
        // The screen lists only the fees made for a session (?scope=session), not the older whole-course ones.
        if (($_GET['scope'] ?? null) === 'session') {
            $structures = array_values(array_filter($structures, static fn (array $row): bool => $row['session_year'] !== null));
        }
        $items = $this->db->prepare(
            'SELECT i.fee_structure_id, i.fee_head_id, h.head_code, h.head_name, h.charge_basis, h.global_fee_head_id, i.amount
             FROM fee_structure_items i JOIN fee_heads h ON h.id = i.fee_head_id AND h.institute_id = i.institute_id
             WHERE i.institute_id = ? ORDER BY i.id'
        );
        $items->execute([$instituteId]);
        $items = $items->fetchAll();
        // Each structure carries its own fee-head lines and total, so the list and its detail view show them.
        $byStructure = [];
        foreach ($items as $item) $byStructure[$item['fee_structure_id']][] = $item;
        $globalFee = [];
        foreach ($this->db->query('SELECT DISTINCT trade_category, session_year FROM global_fees') as $row) $globalFee[$row['trade_category'] . $row['session_year']] = true;
        $saved = [];
        foreach ($structures as $row) $saved[$row['cts_trade_id'] . '-' . $row['session_year']] = true;
        foreach ($structures as &$structure) {
            $lines = $byStructure[$structure['id']] ?? [];
            $structure['total_amount'] = Money::formatCents(array_sum(array_map(fn ($line) => Money::parseCents($line['amount']), $lines)));
            $structure['fee_items'] = array_map(fn ($line) => ['fee_head_id' => (int) $line['fee_head_id'], 'head_code' => $line['head_code'], 'head_name' => $line['head_name'], 'charge_basis' => $line['charge_basis'], 'is_global' => $line['global_fee_head_id'] !== null, 'amount' => $line['amount']], $lines);
            $structure['fee_basis'] = $structure['session_year'] === null ? 'Whole course' : 'Per year';
            // Offers the next session only while the global fee has it and the trade has no structure for it.
            $structure['next_session_open'] = $structure['session_year'] !== null && isset($globalFee[$structure['trade_category'] . ($structure['session_year'] + 1)])
                && !isset($saved[$structure['cts_trade_id'] . '-' . ($structure['session_year'] + 1)]);
            // An activated structure whose start date is still ahead is a scheduled activation:
            // it can be withdrawn back to DRAFT while it has not started (see withdrawFeeStructure).
            $structure['not_yet_effective'] = $structure['status'] === 'ACTIVE' && $structure['effective_from'] > self::todayIst();
        }
        unset($structure);
        ApiResponse::json(['data' => $structures, 'items' => $items]);
    }

    /** The fee DGT sets, the same for every institute. Read only here: global-master.php fee manages it. */
    public function globalFees(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'fees.view');
        $rows = $this->db->query(
            'SELECT f.trade_category, f.session_year, h.id AS global_fee_head_id, h.head_code, h.head_name, h.charge_basis, f.amount
             FROM global_fees f JOIN global_fee_heads h ON h.id = f.global_fee_head_id
             ORDER BY f.session_year DESC, f.trade_category, h.id'
        )->fetchAll();
        // One row for each category and session, with its heads, as the screen lists it.
        $fees = [];
        foreach ($rows as $row) {
            $key = $row['trade_category'] . '-' . $row['session_year'];
            $fees[$key] ??= ['id' => $key, 'trade_category' => $row['trade_category'], 'session_year' => (int) $row['session_year'], 'fee_items' => []];
            $fees[$key]['fee_items'][] = ['head_code' => $row['head_code'], 'head_name' => $row['head_name'], 'charge_basis' => $row['charge_basis'], 'is_global' => true, 'amount' => $row['amount']];
        }
        ApiResponse::json(['data' => array_values($fees)]);
    }

    private static function refuseGlobalCode(string $code): void
    {
        if (str_starts_with($code, 'DGT-')) ApiResponse::error('VALIDATION_FAILED', 'Head codes starting with DGT- are kept for the global fee. Use another code.', 422);
    }

    /** "2026-2027" for the session that starts in 2026, as the screens show it. */
    private static function sessionLabel(int $year): string
    {
        return $year . '-' . ($year + 1);
    }

    /**
     * A structure is for one of the institute's trades and one session (the whole course). The global fee of the trade's category and
     * session is copied into it; the institute may add its own heads. Amounts are for one year of training; code, name and
     * dates follow from the trade and session.
     */
    public function createFeeStructure(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.manage');
        $body = $this->validatedBody();
        $tradeId = filter_var($body['cts_trade_id'] ?? null, FILTER_VALIDATE_INT);
        $year = filter_var($body['session_year'] ?? null, FILTER_VALIDATE_INT);
        $items = $body['items'] ?? [];
        if (!$tradeId || !$year || !is_array($items)) {
            ApiResponse::error('VALIDATION_FAILED', 'Choose the trade and the session.', 422);
        }
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            ['id' => $structureId, 'version_no' => $version] = self::addSessionStructure($pdo, $instituteId, $tradeId, $year, $items, (int) $session['user_id']);
            $pdo->commit();
        } catch (FeePostingException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            ApiResponse::error($error->errorCode, $error->getMessage(), $error->status);
        } catch (DomainException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            ApiResponse::error('VALIDATION_FAILED', $error->getMessage(), 422);
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') ApiResponse::error('FEE_STRUCTURE_EXISTS', 'This fee structure version already exists.', 409);
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id' => $structureId, 'status' => 'DRAFT', 'version_no' => $version,
            'message' => "Fee structure saved as draft version {$version}."], 201);
    }

    /**
     * Saves the draft structure of a trade and session: the global fee plus the institute's own heads. Call inside a transaction.
     * @return array{id: int, version_no: int}
     */
    public static function addSessionStructure(PDO $pdo, int $instituteId, int $tradeId, int $year, array $items, int $actorId): array
    {
        $trade = $pdo->prepare("SELECT t.trade_name, t.dgt_trade_code, t.trade_category FROM trade_units u JOIN cts_trades t ON t.id = u.cts_trade_id
             JOIN itsu_register g ON g.trade_unit_id = u.id AND g.institute_id = u.institute_id
             WHERE u.institute_id = ? AND t.id = ? AND t.status = 'ACTIVE' AND g.status = 'ACTIVE' AND g.affiliation_status = 'AFFILIATED' LIMIT 1");
        $trade->execute([$instituteId, $tradeId]);
        $trade = $trade->fetch();
        if (!$trade) throw new FeePostingException('TRADE_NOT_IN_INSTITUTE', 'Choose an affiliated trade of this institute.', 422);
        $next = $pdo->prepare('SELECT COALESCE(MAX(version_no), 0) + 1 FROM fee_structures WHERE institute_id = ? AND cts_trade_id = ? FOR UPDATE');
        $next->execute([$instituteId, $tradeId]);
        $version = (int) $next->fetchColumn();
        $pdo->prepare(
            "INSERT INTO fee_structures (institute_id, cts_trade_id, session_year, structure_code, structure_name, version_no, effective_from, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'DRAFT', ?)"
        )->execute([$instituteId, $tradeId, $year, substr($trade['dgt_trade_code'], 0, 45) . "-{$year}", preg_replace('/^(.{0,130}).*$/us', '$1', $trade['trade_name']) . ' fee ' . self::sessionLabel($year),
            $version, "{$year}-04-01", $actorId]);
        $structureId = (int) $pdo->lastInsertId();
        self::insertFeeStructureItems($pdo, $instituteId, $structureId, $items, $trade['trade_category'], $year);
        return ['id' => $structureId, 'version_no' => $version];
    }

    /** Today's date in India, the reference used for fee structure effective dates. */
    private static function todayIst(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    }

    /**
     * Insert the lines of a structure draft: the global fee of the trade's category and session, then the institute's own
     * additional heads. The global lines are copied, so a later change of the global fee never alters a saved structure.
     * Call inside the caller's transaction.
     */
    private static function insertFeeStructureItems(PDO $pdo, int $instituteId, int $structureId, array $items, ?string $category, int $year): void
    {
        $global = $pdo->prepare('SELECT f.global_fee_head_id, f.amount FROM global_fees f WHERE f.trade_category = ? AND f.session_year = ? ORDER BY f.global_fee_head_id');
        $global->execute([$category, $year]);
        $global = $global->fetchAll();
        if ($category === null) throw new DomainException('This trade is not marked Engineering or Non-Engineering, so its global fee is not known. The category must be added to the trade first.');
        if (!$global) throw new DomainException('There is no global fee for this trade in academic session ' . self::sessionLabel($year) . '. It must be added to the global fee first.');
        // The institute's own row of each global head: every charge and receipt points to a head of the institute.
        $pdo->prepare('INSERT INTO fee_heads (institute_id, head_code, head_name, charge_basis, global_fee_head_id)
             SELECT ?, g.head_code, g.head_name, g.charge_basis, g.id FROM global_fee_heads g
             WHERE NOT EXISTS (SELECT 1 FROM fee_heads h WHERE h.institute_id = ? AND h.global_fee_head_id = g.id)')->execute([$instituteId, $instituteId]);
        $itemInsert = $pdo->prepare('INSERT INTO fee_structure_items (institute_id, fee_structure_id, fee_head_id, amount) VALUES (?, ?, ?, ?)');
        $globalHead = $pdo->prepare('SELECT id FROM fee_heads WHERE institute_id = ? AND global_fee_head_id = ?');
        foreach ($global as $line) {
            $globalHead->execute([$instituteId, $line['global_fee_head_id']]);
            $itemInsert->execute([$instituteId, $structureId, $globalHead->fetchColumn(), $line['amount']]);
        }
        $head = $pdo->prepare("SELECT 1 FROM fee_heads WHERE id = ? AND institute_id = ? AND status = 'ACTIVE' AND global_fee_head_id IS NULL");
        $usedHeads = [];
        foreach ($items as $item) {
            if (!is_array($item)) throw new DomainException('Invalid additional fee.');
            $headId = filter_var($item['fee_head_id'] ?? null, FILTER_VALIDATE_INT);
            $amount = Money::parseCents($item['amount'] ?? null);
            if (!$headId || !$amount) throw new DomainException('Choose the fee head and enter an amount above zero for each additional fee.');
            if (isset($usedHeads[$headId])) throw new DomainException('The same fee head is entered twice. Enter each fee head once.');
            $usedHeads[$headId] = true;
            $head->execute([$headId, $instituteId]);
            if ($head->fetchColumn() === false) throw new DomainException('An additional fee must use an active additional fee head of this institute.');
            $itemInsert->execute([$instituteId, $structureId, $headId, Money::formatCents($amount)]);
        }
    }

    public function activateFeeStructure(array $session, int $instituteId, int $structureId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.approve');
        $this->security->requireStepUp($session);
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            ['status' => $status] = self::activateSessionStructure($pdo, $instituteId, $structureId, (int) $session['user_id']);
            $this->audit((int) $session['user_id'], null, $instituteId, 'FEE_STRUCTURE_ACTIVATED', 'SUCCESS', 'fee_structure', $structureId);
            $pdo->commit();
        } catch (FeePostingException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            ApiResponse::error($error->errorCode, $error->getMessage(), $error->status);
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['ok' => true, 'status' => $status, 'message' => 'Fee structure activated for the trainees of its session.'
            . ($status === 'INACTIVE' ? ' It shows as Inactive because a later session is active.' : '')]);
    }

    /**
     * Makes a draft the fee of its trade and session. Call inside a transaction.
     * @return array{session_year: int, status: string}
     */
    public static function activateSessionStructure(PDO $pdo, int $instituteId, int $structureId, int $actorId): array
    {
        $stmt = $pdo->prepare('SELECT id, cts_trade_id, session_year, status, effective_from FROM fee_structures WHERE id = ? AND institute_id = ? FOR UPDATE');
        $stmt->execute([$structureId, $instituteId]);
        $structure = $stmt->fetch();
        if (!$structure || $structure['status'] !== 'DRAFT') {
            throw new FeePostingException('INVALID_FEE_STRUCTURE_STATE', 'Only a draft fee structure can be activated.', 409);
        }
        if ($structure['session_year'] === null) {
            throw new FeePostingException('WHOLE_COURSE_FEE_RETIRED', 'Fee structures are now made for a trade and a session. Delete this draft and make a new one.', 409);
        }
        $count = $pdo->prepare('SELECT COUNT(*) FROM fee_structure_items WHERE institute_id = ? AND fee_structure_id = ?');
        $count->execute([$instituteId, $structureId]);
        if ((int) $count->fetchColumn() < 1) {
            throw new FeePostingException('FEE_STRUCTURE_EMPTY', 'A fee structure needs at least one item.', 422);
        }
        $inactiveHead = $pdo->prepare(
            "SELECT COUNT(*) FROM fee_structure_items i
             JOIN fee_heads h ON h.id = i.fee_head_id AND h.institute_id = i.institute_id
             WHERE i.institute_id = ? AND i.fee_structure_id = ? AND h.status <> 'ACTIVE'"
        );
        $inactiveHead->execute([$instituteId, $structureId]);
        if ((int) $inactiveHead->fetchColumn() > 0) {
            throw new FeePostingException('FEE_STRUCTURE_HEAD_INACTIVE', 'This draft uses an inactive fee head. Edit the draft to replace it before activating.', 422);
        }
        // The draft holds a copy of the global fee. If DGT's fee was changed since, the old amounts must not be activated.
        $changed = $pdo->prepare(
            'SELECT g.global_fee_head_id FROM global_fees g JOIN cts_trades t ON t.trade_category = g.trade_category
             LEFT JOIN fee_heads h ON h.global_fee_head_id = g.global_fee_head_id AND h.institute_id = ?
             LEFT JOIN fee_structure_items i ON i.fee_head_id = h.id AND i.fee_structure_id = ? AND i.institute_id = h.institute_id
             WHERE t.id = ? AND g.session_year = ? AND (i.id IS NULL OR i.amount <> g.amount) LIMIT 1'
        );
        $changed->execute([$instituteId, $structureId, $structure['cts_trade_id'], $structure['session_year']]);
        if ($changed->fetchColumn()) {
            throw new FeePostingException('GLOBAL_FEE_CHANGED', 'The global fee was changed after this draft was saved. Open Edit draft and save it once to take the new amounts, then activate.', 409);
        }
        // Only the latest session shows as ACTIVE. An earlier session's structure is activated for its own admissions
        // without taking that place, and the trade's older whole-course structure gives way.
        $later = $pdo->prepare("SELECT 1 FROM fee_structures WHERE institute_id = ? AND cts_trade_id = ? AND status = 'ACTIVE' AND session_year > ?");
        $later->execute([$instituteId, $structure['cts_trade_id'], $structure['session_year']]);
        $status = $later->fetchColumn() ? 'INACTIVE' : 'ACTIVE';
        $pdo->prepare(
            "UPDATE fee_structures SET status = 'INACTIVE'
             WHERE institute_id = ? AND cts_trade_id = ? AND status = 'ACTIVE' AND (session_year IS NULL OR session_year <= ?)"
        )->execute([$instituteId, $structure['cts_trade_id'], $structure['session_year']]);
        $pdo->prepare(
            "UPDATE fee_structures SET status = ?, activated_by = ?, activated_at = UTC_TIMESTAMP()
             WHERE id = ? AND institute_id = ? AND status = 'DRAFT'"
        )->execute([$status, $actorId, $structureId, $instituteId]);
        return ['session_year' => (int) $structure['session_year'], 'status' => $status];
    }

    public function updateFeeStructure(array $session, int $instituteId, int $structureId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.manage');
        $body = $this->validatedBody();
        $items = $body['items'] ?? [];
        if (!is_array($items)) ApiResponse::error('VALIDATION_FAILED', 'Additional fees are invalid.', 422);
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT f.id, f.cts_trade_id, f.session_year, f.status, t.trade_category FROM fee_structures f JOIN cts_trades t ON t.id = f.cts_trade_id
                 WHERE f.id = ? AND f.institute_id = ? FOR UPDATE');
            $stmt->execute([$structureId, $instituteId]);
            $structure = $stmt->fetch();
            if (!$structure) {
                $pdo->rollBack();
                ApiResponse::error('FEE_STRUCTURE_NOT_FOUND', 'Fee structure was not found.', 404);
            }
            if ($structure['status'] !== 'DRAFT') {
                $pdo->rollBack();
                ApiResponse::error('INVALID_FEE_STRUCTURE_STATE', 'Only a draft fee structure can be edited. Activated structures are kept as history.', 409);
            }
            if ((int) ($body['cts_trade_id'] ?? $structure['cts_trade_id']) !== (int) $structure['cts_trade_id']
                || (int) ($body['session_year'] ?? $structure['session_year']) !== (int) $structure['session_year']) {
                $pdo->rollBack();
                ApiResponse::error('FEE_STRUCTURE_SCOPE_IMMUTABLE', 'The trade and session of a saved draft cannot be changed. Delete the draft and create a new one.', 422);
            }
            $pdo->prepare('DELETE FROM fee_structure_items WHERE institute_id = ? AND fee_structure_id = ?')
                ->execute([$instituteId, $structureId]);
            if ($structure['session_year'] === null) throw new DomainException('This is an older whole-course draft. Delete it and make a fee structure for the trade and session.');
            self::insertFeeStructureItems($pdo, $instituteId, $structureId, $items, $structure['trade_category'], (int) $structure['session_year']);
            $this->audit((int) $session['user_id'], null, $instituteId, 'FEE_STRUCTURE_UPDATED', 'SUCCESS', 'fee_structure', $structureId);
            $pdo->commit();
        } catch (DomainException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            ApiResponse::error('VALIDATION_FAILED', $error->getMessage(), 422);
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') ApiResponse::error('FEE_STRUCTURE_EXISTS', 'Structure code or version already exists.', 409);
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id' => $structureId, 'status' => 'DRAFT', 'message' => 'Fee structure draft updated.']);
    }

    public function withdrawFeeStructure(array $session, int $instituteId, int $structureId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.approve');
        $this->security->requireStepUp($session);
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT id, cts_trade_id, status, effective_from FROM fee_structures WHERE id = ? AND institute_id = ? FOR UPDATE');
            $stmt->execute([$structureId, $instituteId]);
            $structure = $stmt->fetch();
            if (!$structure) {
                $pdo->rollBack();
                ApiResponse::error('FEE_STRUCTURE_NOT_FOUND', 'Fee structure was not found.', 404);
            }
            if ($structure['status'] !== 'ACTIVE' || $structure['effective_from'] <= self::todayIst()) {
                $pdo->rollBack();
                ApiResponse::error('INVALID_FEE_STRUCTURE_STATE', 'Only an activated structure whose Effective from date is still ahead can be withdrawn back to draft.', 409);
            }
            $used = $pdo->prepare('SELECT COUNT(*) FROM student_fee_accounts WHERE institute_id = ? AND fee_structure_id = ?');
            $used->execute([$instituteId, $structureId]);
            if ((int) $used->fetchColumn() > 0) {
                $pdo->rollBack();
                ApiResponse::error('FEE_STRUCTURE_IN_USE', 'A fee account already uses this structure, so its activation cannot be withdrawn.', 409);
            }
            $pdo->prepare("UPDATE fee_structures SET status = 'DRAFT', activated_by = NULL, activated_at = NULL WHERE id = ? AND institute_id = ? AND status = 'ACTIVE'")
                ->execute([$structureId, $instituteId]);
            // The structure it replaced is the trade's latest again, so it shows as Active.
            $pdo->prepare(
                "UPDATE fee_structures SET status = 'ACTIVE' WHERE institute_id = ? AND cts_trade_id = ? AND status = 'INACTIVE' AND activated_at IS NOT NULL
                 ORDER BY session_year DESC, version_no DESC LIMIT 1"
            )->execute([$instituteId, $structure['cts_trade_id']]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'FEE_STRUCTURE_WITHDRAWN', 'SUCCESS', 'fee_structure', $structureId);
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['ok' => true, 'status' => 'DRAFT', 'message' => 'Activation withdrawn. The structure is a draft again and can be edited or deleted.']);
    }

    public function deleteFeeStructure(array $session, int $instituteId, int $structureId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.manage');
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT id, status FROM fee_structures WHERE id = ? AND institute_id = ? FOR UPDATE');
            $stmt->execute([$structureId, $instituteId]);
            $structure = $stmt->fetch();
            if (!$structure) {
                $pdo->rollBack();
                ApiResponse::error('FEE_STRUCTURE_NOT_FOUND', 'Fee structure was not found.', 404);
            }
            if ($structure['status'] !== 'DRAFT') {
                $pdo->rollBack();
                ApiResponse::error('INVALID_FEE_STRUCTURE_STATE', 'Only a draft fee structure can be deleted. Activated structures are kept as history.', 409);
            }
            $pdo->prepare('DELETE FROM fee_structure_items WHERE institute_id = ? AND fee_structure_id = ?')
                ->execute([$instituteId, $structureId]);
            $pdo->prepare('DELETE FROM fee_structures WHERE id = ? AND institute_id = ? AND status = ?')
                ->execute([$structureId, $instituteId, 'DRAFT']);
            $this->audit((int) $session['user_id'], null, $instituteId, 'FEE_STRUCTURE_DELETED', 'SUCCESS', 'fee_structure', $structureId);
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') ApiResponse::error('FEE_STRUCTURE_IN_USE', 'This draft is referenced by other fee records and cannot be deleted.', 409);
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['ok' => true, 'message' => 'Fee structure draft deleted.']);
    }

    public function updateFeeHead(array $session, int $instituteId, int $headId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.sensitive');
        $body = $this->validatedBody();
        $code = strtoupper(trim((string) ($body['head_code'] ?? '')));
        $name = trim((string) ($body['head_name'] ?? ''));
        $description = isset($body['description']) && $body['description'] !== null ? trim((string) $body['description']) : null;
        $status = (string) ($body['status'] ?? 'ACTIVE');
        if ($code === '' || Text::length($code) > 40 || $name === '' || Text::length($name) > 150
            || $description === null || $description === '' || Text::length($description) > 500
            || !in_array($body['charge_basis'] ?? 'EVERY_YEAR', self::CHARGE_BASES, true) || !in_array($status, ['ACTIVE', 'INACTIVE'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Enter the code, the name and what the fee is for.', 422);
        }
        self::refuseGlobalCode($code);
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT charge_basis, global_fee_head_id FROM fee_heads WHERE id = ? AND institute_id = ? FOR UPDATE');
            $stmt->execute([$headId, $instituteId]);
            $current = $stmt->fetch();
            if (!$current) {
                $pdo->rollBack();
                ApiResponse::error('FEE_HEAD_NOT_FOUND', 'Fee head was not found.', 404);
            }
            if ($current['global_fee_head_id'] !== null) {
                $pdo->rollBack();
                ApiResponse::error('FEE_HEAD_GLOBAL', 'This head belongs to the global fee and cannot be changed by an institute.', 409);
            }
            $basis = $body['charge_basis'] ?? $current['charge_basis'];
            if ($basis !== $current['charge_basis']) {
                $used = $pdo->prepare("SELECT 1 FROM fee_structure_items i JOIN fee_structures f ON f.id = i.fee_structure_id AND f.institute_id = i.institute_id
                     WHERE i.institute_id = ? AND i.fee_head_id = ? AND f.session_year IS NOT NULL LIMIT 1");
                $used->execute([$instituteId, $headId]);
                if ($used->fetchColumn()) {
                    $pdo->rollBack();
                    ApiResponse::error('FEE_HEAD_IN_USE', 'A session fee structure uses this head, so how it is charged cannot change. Make a new fee head.', 409);
                }
            }
            $pdo->prepare('UPDATE fee_heads SET head_code = ?, head_name = ?, description = ?, charge_basis = ?, status = ? WHERE id = ? AND institute_id = ?')
                ->execute([$code, $name, $description, $basis, $status, $headId, $instituteId]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'FEE_HEAD_UPDATED', 'SUCCESS', 'fee_head', $headId);
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') ApiResponse::error('FEE_HEAD_EXISTS', 'Fee head code already exists.', 409);
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id' => $headId, 'status' => $status, 'message' => 'Fee head updated.']);
    }

    public function feeAccount(array $session, int $instituteId, int $enrollmentId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'fees.view');
        $stmt = $this->db->prepare(
            'SELECT a.id, a.enrollment_id, a.fee_structure_id, a.account_status, a.next_due_date, a.opening_reason,
                    COALESCE(SUM(l.debit_amount - l.credit_amount),0) AS balance
             FROM student_fee_accounts a
             LEFT JOIN student_fee_ledger_entries l ON l.institute_id = a.institute_id AND l.student_fee_account_id = a.id
             WHERE a.institute_id = ? AND a.enrollment_id = ?
             GROUP BY a.id'
        );
        $stmt->execute([$instituteId, $enrollmentId]);
        $account = $stmt->fetch();
        if (!$account) ApiResponse::error('FEE_ACCOUNT_NOT_FOUND', 'Fee account was not found.', 404);
        $charges = $this->db->prepare(
            'SELECT c.id, COALESCE(c.description, h.head_name) AS head_name, c.description, c.amount, c.charged_at
             FROM student_fee_charges c JOIN fee_heads h ON h.id = c.fee_head_id AND h.institute_id = c.institute_id
             WHERE c.institute_id = ? AND c.student_fee_account_id = ? ORDER BY c.id'
        );
        $charges->execute([$instituteId, $account['id']]);
        $ledger = $this->db->prepare(
            'SELECT entry_type, source_type, source_id, debit_amount, credit_amount, posted_at
             FROM student_fee_ledger_entries WHERE institute_id = ? AND student_fee_account_id = ? ORDER BY id'
        );
        $ledger->execute([$instituteId, $account['id']]);
        $due = $this->db->prepare('SELECT previous_due_date,next_due_date,change_source,reason,(SELECT username FROM users WHERE users.id=fee_due_updates.updated_by) AS updated_by,created_at FROM fee_due_updates WHERE institute_id=? AND student_fee_account_id=? ORDER BY id DESC');
        $due->execute([$instituteId,$account['id']]);
        $adjustments = $this->db->prepare('SELECT id,student_fee_charge_id,adjustment_number,adjustment_type,amount,reason,status,(SELECT username FROM users WHERE users.id=requested_by) AS requested_by,(SELECT username FROM users WHERE users.id=approved_by) AS approved_by,approved_at,created_at FROM student_fee_charge_adjustments WHERE institute_id=? AND student_fee_account_id=? ORDER BY id DESC');
        $adjustments->execute([$instituteId,$account['id']]);
        $waivers = $this->db->prepare('SELECT id,waiver_number,amount,' . FeePosting::reasonColumn('reason') . ' AS reason,status,(SELECT username FROM users WHERE users.id=requested_by) AS requested_by,(SELECT username FROM users WHERE users.id=approved_by) AS approved_by,approved_at,created_at FROM fee_waivers WHERE institute_id=? AND student_fee_account_id=? ORDER BY id DESC');
        $waivers->execute([$instituteId,$account['id']]);
        $refunds = $this->db->prepare('SELECT id,refund_number,amount,refund_method,reference_number,' . FeePosting::reasonColumn('reason') . ' AS reason,status,(SELECT username FROM users WHERE users.id=requested_by) AS requested_by,(SELECT username FROM users WHERE users.id=approved_by) AS approved_by,(SELECT username FROM users WHERE users.id=paid_by) AS paid_by,approved_at,refunded_at,created_at FROM fee_refunds WHERE institute_id=? AND student_fee_account_id=? ORDER BY id DESC');
        $refunds->execute([$instituteId,$account['id']]);
        $reversals=$this->db->prepare('SELECT r.id,r.original_payment_id,r.reversal_number,r.reason,r.status,(SELECT username FROM users WHERE users.id=r.requested_by) AS requested_by,(SELECT username FROM users WHERE users.id=r.approved_by) AS approved_by,r.reversed_at,r.created_at FROM fee_payment_reversals r JOIN fee_payments p ON p.id=r.original_payment_id AND p.institute_id=r.institute_id WHERE r.institute_id=? AND p.student_fee_account_id=? ORDER BY r.id DESC');
        $reversals->execute([$instituteId,$account['id']]);
        ApiResponse::json(['account' => $account, 'charges' => $charges->fetchAll(), 'ledger' => $ledger->fetchAll(),
            'due_updates'=>$due->fetchAll(),'adjustments'=>$adjustments->fetchAll(),
            'waivers'=>$waivers->fetchAll(),'refunds'=>$refunds->fetchAll(),'reversals'=>$reversals->fetchAll()]);
    }

    /**
     * Opens a fee account and posts the structure charges. Call inside the caller's transaction.
     * Used when the Principal assigns the fee to a trainee.
     */
    public static function postFeeAccount(PDO $pdo, int $instituteId, int $enrollmentId, int $structureId, int $userId): int
    {
        $insert = $pdo->prepare('INSERT INTO student_fee_accounts (institute_id, enrollment_id, fee_structure_id) VALUES (?, ?, ?)');
        $insert->execute([$instituteId, $enrollmentId, $structureId]);
        $accountId = (int) $pdo->lastInsertId();
        self::postStructureCharges($pdo, $instituteId, $enrollmentId, $accountId, $structureId, $userId, gmdate('Y-m-d H:i:s'));
        FeeConcessions::requestForNewAccount($pdo, $instituteId, $accountId, $userId);
        return $accountId;
    }

    /** Posts the charges of a structure, year by year, with their ledger entries. Call inside a transaction. */
    public static function postStructureCharges(PDO $pdo, int $instituteId, int $enrollmentId, int $accountId, int $structureId, int $userId, string $chargedAt): void
    {
        $items = $pdo->prepare(
            'SELECT i.id, i.fee_head_id, i.amount, h.head_name, h.charge_basis, s.session_year FROM fee_structure_items i
             JOIN fee_structures s ON s.id = i.fee_structure_id AND s.institute_id = i.institute_id
             JOIN fee_heads h ON h.id = i.fee_head_id AND h.institute_id = i.institute_id
             WHERE i.institute_id = ? AND i.fee_structure_id = ? ORDER BY i.id'
        );
        // The activated structure is the charge snapshot: every item is posted even if its fee head
        // was later deactivated (deactivation only stops the head being used in new structures).
        $items->execute([$instituteId, $structureId]);
        $items = $items->fetchAll(PDO::FETCH_ASSOC);
        // A structure without a session holds the whole course's fee. A session's structure holds one year's fee and is charged
        // for every year of the course at the admission session's rate.
        $months = 12;
        if (($items[0]['session_year'] ?? null) !== null) {
            $course = $pdo->prepare('SELECT t.duration_months FROM enrollments e
                 JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
                 JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
                 JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
                 JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
                 JOIN cts_trades t ON t.id = u.cts_trade_id WHERE e.id = ? AND e.institute_id = ?');
            $course->execute([$enrollmentId, $instituteId]);
            $months = (int) $course->fetchColumn();
        }
        $charge = $pdo->prepare(
            'INSERT INTO student_fee_charges (institute_id, student_fee_account_id, fee_head_id, source_structure_item_id, fee_structure_id, description, amount, charged_at, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ledger = $pdo->prepare(
            "INSERT INTO student_fee_ledger_entries (institute_id, student_fee_account_id, entry_type, source_type, source_id, debit_amount, credit_amount, posted_at, posted_by)
             VALUES (?, ?, 'CHARGE', 'CHARGE', ?, ?, 0, ?, ?)"
        );
        $years = (int) ceil($months / 12);
        for ($year = 1; $year <= $years; $year++) {
            $part = min(12, $months - 12 * ($year - 1));
            foreach ($items as $item) {
                $cents = Money::parseCents((string) $item['amount']);
                // Only the training fee is by time; an examination fee is due in full. The part is rounded to the rupee.
                if ($year > 1 && $item['session_year'] !== null && $item['charge_basis'] === 'FIRST_YEAR') continue;
                if ($item['charge_basis'] === 'TRAINING' && $part < 12) $cents = intdiv($cents * $part + 600, 1200) * 100;
                if ($cents === 0) continue;
                $charge->execute([$instituteId, $accountId, $item['fee_head_id'], $item['id'], $structureId,
                    $item['head_name'] . ($years > 1 ? " - Year {$year}" : ''), Money::formatCents($cents), $chargedAt, $userId]);
                $chargeId = (int) $pdo->lastInsertId();
                $ledger->execute([$instituteId, $accountId, $chargeId, Money::formatCents($cents), $chargedAt, $userId]);
            }
        }
    }

    /**
     * Fee structure that applies to an enrollment, so an account opened late still charges the rate of the session in which
     * the trainee joined. See structureForBatch. Null when there is none.
     */
    public static function structureForEnrollment(PDO $pdo, int $instituteId, int $enrollmentId, ?string $admissionDate = null): ?int
    {
        $admission = $pdo->prepare('SELECT a.batch_id, a.admitted_on FROM enrollments e
             JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id WHERE e.id = ? AND e.institute_id = ?');
        $admission->execute([$enrollmentId, $instituteId]);
        $row = $admission->fetch();
        return $row ? self::structureForBatch($pdo, $instituteId, (int) $row['batch_id'], $admissionDate ?? $row['admitted_on']) : null;
    }

    /**
     * The activated structure (current or superseded) of the trade for the batch's session, highest version first. Sessions
     * before the trade's first session structure keep the older rule: its whole-course structure in force on the admission date. A later session without a structure gets none, so an old rate is never charged by mistake.
     */
    public static function structureForBatch(PDO $pdo, int $instituteId, int $batchId, string $admissionDate): ?int
    {
        $batch = $pdo->prepare(
            'SELECT u.cts_trade_id, y.session_year FROM batches b
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN academic_intakes i ON i.id = b.academic_intake_id
             JOIN academic_sessions y ON y.id = i.academic_session_id
             WHERE b.id = ? AND b.institute_id = ?'
        );
        $batch->execute([$batchId, $instituteId]);
        $batch = $batch->fetch(PDO::FETCH_ASSOC);
        if (!$batch) return null;
        $bySession = $pdo->prepare(
            "SELECT id, session_year FROM fee_structures
             WHERE institute_id = ? AND cts_trade_id = ? AND session_year <= ? AND status IN ('ACTIVE', 'INACTIVE') AND activated_at IS NOT NULL
             ORDER BY session_year DESC, version_no DESC LIMIT 1"
        );
        $bySession->execute([$instituteId, $batch['cts_trade_id'], $batch['session_year']]);
        if ($structure = $bySession->fetch(PDO::FETCH_ASSOC)) {
            return (int) $structure['session_year'] === (int) $batch['session_year'] ? (int) $structure['id'] : null;
        }
        $stmt = $pdo->prepare(
            "SELECT id FROM fee_structures
             WHERE institute_id = ? AND cts_trade_id = ? AND session_year IS NULL AND status IN ('ACTIVE', 'INACTIVE') AND activated_at IS NOT NULL
               AND effective_from <= ?
             ORDER BY effective_from DESC, version_no DESC, id DESC LIMIT 1"
        );
        $stmt->execute([$instituteId, $batch['cts_trade_id'], $admissionDate]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    public function openFeeAccount(array $session, int $instituteId, int $enrollmentId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.assign');
        $body = $this->validatedBody();
        // Optional: the server applies the structure of the trainee's session; a given id must be that one.
        $requestedStructure = $body['fee_structure_id'] ?? null;
        $requestedStructure = $requestedStructure === null || $requestedStructure === '' ? null : filter_var($requestedStructure, FILTER_VALIDATE_INT);
        if ($requestedStructure === false) ApiResponse::error('VALIDATION_FAILED', 'Fee structure is invalid.', 422);
        $reasonValue = $body['recovery_reason'] ?? null;
        $reason = is_string($reasonValue) ? trim($reasonValue) : null;
        if ($reasonValue !== null && (!is_string($reasonValue) || Text::length($reason) === false || Text::length($reason) > 255)) {
            ApiResponse::error('VALIDATION_FAILED', 'Recovery reason must be text of at most 255 characters.', 422);
        }
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $eligible = $pdo->prepare(
                "SELECT 1 FROM enrollments e
                 JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
                 WHERE e.id = ? AND e.institute_id = ? AND a.admission_status = 'APPROVED' FOR UPDATE"
            );
            $eligible->execute([$enrollmentId, $instituteId]);
            $structureId = $eligible->fetchColumn() ? self::structureForEnrollment($pdo, $instituteId, $enrollmentId) : null;
            if ($structureId === null) {
                $pdo->rollBack();
                ApiResponse::error('FEE_ACCOUNT_NOT_ELIGIBLE', 'An institute-approved provisional or active enrollment and an activated fee structure for its trade and session are required.', 422);
            }
            if ($requestedStructure !== null && $requestedStructure !== $structureId) {
                $pdo->rollBack();
                ApiResponse::error('FEE_STRUCTURE_NOT_APPLICABLE', 'Another fee structure applies: the one of the trainee\'s trade and session.', 422);
            }
            $status = $pdo->prepare('SELECT status FROM enrollments WHERE id = ? AND institute_id = ? FOR UPDATE');
            $status->execute([$enrollmentId, $instituteId]);
            $ended = !in_array($status->fetchColumn(), ['PROVISIONAL', 'ACTIVE'], true);
            // Recovery: an enrollment that ended before its account was opened (no fee structure at approval) can
            // still get one, so its dues are recorded and settled. Principal-only (fees.sensitive), reason required.
            if ($ended && !$this->instituteAuthorizer->allows((int) $session['user_id'], $instituteId, 'fees.sensitive')) {
                $pdo->rollBack();
                ApiResponse::error('FEE_ACCOUNT_RECOVERY_PRINCIPAL_ONLY', 'Only the Principal can assign a fee after the enrollment has ended.', 403);
            }
            if ($ended && ($reason === null || $reason === '')) {
                $pdo->rollBack();
                ApiResponse::error('FEE_ACCOUNT_RECOVERY_REASON_REQUIRED', 'This enrollment has ended. Give the reason for opening its fee account now.', 422);
            }
            $accountId = self::postFeeAccount($pdo, $instituteId, $enrollmentId, (int) $structureId, (int) $session['user_id']);
            if ($ended) {
                $pdo->prepare('UPDATE student_fee_accounts SET opening_reason = ? WHERE id = ? AND institute_id = ?')->execute([$reason, $accountId, $instituteId]);
            }
            $this->audit((int) $session['user_id'], null, $instituteId, $ended ? 'FEE_ACCOUNT_RECOVERY_OPENED' : 'FEE_ACCOUNT_OPENED', 'SUCCESS', 'fee_account', $accountId);
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $error->getCode() === '23000') ApiResponse::error('FEE_ACCOUNT_EXISTS', 'The fee is already assigned to this trainee.', 409);
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id' => $accountId, 'message' => 'Fee assigned' . ($ended ? ' (recovery for an ended enrollment).' : '.')], 201);
    }

    public function feePayment(array $session, int $instituteId, int $accountId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.manage');
        $body = $this->validatedBody();
        try {
            $result = (new FeePosting($this->db, $this->auditLogger))->postPayment(
                $instituteId,
                $accountId,
                (int) $session['user_id'],
                $body,
                $this->instituteAuthorizer->allows((int) $session['user_id'], $instituteId, 'fees.sensitive'),
            );
        } catch (FeePostingException $error) {
            ApiResponse::error($error->errorCode, $error->getMessage(), $error->status);
        }
        ApiResponse::json($result, ($result['replayed'] ?? false) ? 200 : 201);
    }
    public function drawer(array $session, int $instituteId, string $action): never
    {
        $this->security->csrfGuard($session);
        if ($action === 'open') {
            $this->authorizeInstitute($session, $instituteId, 'fees.manage');
        } else {
            // The collector may reconcile their own drawer; fee approval may close any collector's drawer.
            $this->authorizeInstituteAny($session, $instituteId, ['fees.manage', 'fees.approve']);
        }
        $pdo = $this->db;
        if ($action === 'open') {
            $body = $this->validatedBody();
            $opening = Money::parseCents($body['opening_balance'] ?? null);
            if ($opening === false) ApiResponse::error('VALIDATION_FAILED', 'Opening balance is invalid.', 422);
            $stmt = $pdo->prepare("INSERT INTO cash_drawer_sessions (institute_id, opened_by, opened_at, opening_balance, status) VALUES (?, ?, UTC_TIMESTAMP(), ?, 'OPEN')");
            $pdo->beginTransaction();
            try {
                $stmt->execute([$instituteId, $session['user_id'], Money::formatCents($opening)]);
                $drawerId = (int) $pdo->lastInsertId();
                $this->audit((int) $session['user_id'], null, $instituteId, 'CASH_DRAWER_OPENED', 'SUCCESS', 'cash_drawer', $drawerId);
                $pdo->commit();
            } catch (PDOException $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                if ((string) $error->getCode() === '23000') ApiResponse::error('DRAWER_ALREADY_OPEN', 'A cash drawer is already open for this collector.', 409);
                throw $error;
            }
            ApiResponse::json(['id' => $drawerId, 'status' => 'OPEN'], 201);
        }

        $body = $this->validatedBody();
        $drawerId = filter_var($body['drawer_id'] ?? null, FILTER_VALIDATE_INT);
        $actual = Money::parseCents($body['actual_closing_balance'] ?? null);
        $note = isset($body['closing_note']) ? trim((string) $body['closing_note']) : null;
        if (!$drawerId || $actual === false || ($note !== null && strlen($note) > 65535)) {
            ApiResponse::error('VALIDATION_FAILED', 'Drawer closing details are invalid.', 422);
        }
        $pdo->beginTransaction();
        try {
            $query = $pdo->prepare("SELECT opened_by FROM cash_drawer_sessions WHERE id = ? AND institute_id = ? AND status = 'OPEN' FOR UPDATE");
            $query->execute([$drawerId, $instituteId]);
            $drawer = $query->fetch();
            if (!$drawer) {
                $pdo->rollBack();
                ApiResponse::error('DRAWER_NOT_OPEN', 'Open drawer was not found.', 404);
            }
            // A different collector may close it only with fee approval (the Principal's reconciliation).
            if ((int) $drawer['opened_by'] !== (int) $session['user_id']
                && !$this->instituteAuthorizer->allows((int) $session['user_id'], $instituteId, 'fees.approve')) {
                $pdo->rollBack();
                ApiResponse::error('DRAWER_NOT_YOURS', 'Only the collector who opened this drawer or a user with fee approval can close it.', 403);
            }
            $expected = CashDrawer::balanceCents($pdo, $instituteId, (int) $drawerId);
            $difference = $actual - $expected;
            $other = (int) $drawer['opened_by'] !== (int) $session['user_id'];
            if (($difference !== 0 || $other) && ($note === null || $note === '')) {
                $pdo->rollBack();
                ApiResponse::error('DRAWER_REASON_REQUIRED', $other
                    ? 'Write a closing note when you close another collector\'s drawer.'
                    : 'A reason is required when the counted cash differs from the expected balance.', 422);
            }
            $close = $pdo->prepare(
                "UPDATE cash_drawer_sessions SET closed_by = ?, closed_at = UTC_TIMESTAMP(),
                 expected_closing_balance = ?, actual_closing_balance = ?, difference_amount = ?, closing_note = ?, status = 'CLOSED'
                 WHERE id = ? AND institute_id = ? AND status = 'OPEN'"
            );
            $close->execute([$session['user_id'], Money::formatCents($expected), Money::formatCents($actual), Money::formatCents($difference), $note, $drawerId, $instituteId]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'CASH_DRAWER_CLOSED', 'SUCCESS', 'cash_drawer', (int) $drawerId);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['ok' => true, 'expected_closing_balance' => Money::formatCents($expected), 'difference_amount' => Money::formatCents($difference)]);
    }

    public function feeRoutes(string $method, string $path, ?array $session): bool
    {
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/fee-global$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method !== 'GET') ApiResponse::error('METHOD_NOT_ALLOWED', 'The global fee is managed from the server CLI.', 405);
            $this->globalFees($session, (int) $m[1]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/fee-concessions(?:/([1-9][0-9]*)/update)?$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET' && !isset($m[2])) $this->feeConcessions($session, (int) $m[1]);
            if ($method === 'POST') $this->saveFeeConcession($session, (int) $m[1], isset($m[2]) ? (int) $m[2] : null);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/(fee-heads|fee-structures)$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $id = (int) $m[1];
            if ($m[2] === 'fee-heads') {
                if ($method === 'GET') $this->feeHeads($session, $id);
                if ($method === 'POST') $this->createFeeHead($session, $id);
            }
            if ($m[2] === 'fee-structures') {
                if ($method === 'GET') $this->feeStructures($session, $id);
                if ($method === 'POST') $this->createFeeStructure($session, $id);
            }
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/fee-structures/([1-9][0-9]*)/activate$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->activateFeeStructure($session, (int) $m[1], (int) $m[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/fee-structures/([1-9][0-9]*)/(update|delete|withdraw)$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($m[3] === 'update') $this->updateFeeStructure($session, (int) $m[1], (int) $m[2]);
            if ($m[3] === 'withdraw') $this->withdrawFeeStructure($session, (int) $m[1], (int) $m[2]);
            $this->deleteFeeStructure($session, (int) $m[1], (int) $m[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/fee-heads/([1-9][0-9]*)/update$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->updateFeeHead($session, (int) $m[1], (int) $m[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/enrollments/([1-9][0-9]*)/fee-account$#', $path, $m) === 1) {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            if ($method === 'GET') $this->feeAccount($session, (int) $m[1], (int) $m[2]);
            if ($method === 'POST') $this->openFeeAccount($session, (int) $m[1], (int) $m[2]);
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/fee-accounts/([1-9][0-9]*)/payments$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->feePayment($session, (int) $m[1], (int) $m[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/cash-drawers/(open|close)$#', $path, $m) === 1 && $method === 'POST') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->drawer($session, (int) $m[1], $m[2]);
        }
        return false;
    }
}
