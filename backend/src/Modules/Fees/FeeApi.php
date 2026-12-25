<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/FeePosting.php';
require_once __DIR__ . '/CashDrawer.php';

final class FeeApi extends ApiModule
{
    private const CHARGE_BASES = ['TRAINING', 'EVERY_YEAR', 'FIRST_YEAR'];

    public function feeHeads(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'fees.view');
        $stmt = $this->db->prepare(
            // latest_amount: what the latest session's fee structure charges for the head; it starts the next structure's form.
            'SELECT h.id, h.head_code, h.head_name, h.description, h.charge_basis, h.status,
                    (SELECT i.amount FROM fee_structure_items i JOIN fee_structures f ON f.id = i.fee_structure_id AND f.institute_id = i.institute_id
                     WHERE i.institute_id = h.institute_id AND i.fee_head_id = h.id AND f.session_year IS NOT NULL
                     ORDER BY f.session_year DESC, f.version_no DESC, f.id DESC LIMIT 1) AS latest_amount
             FROM fee_heads h WHERE h.institute_id = ? ORDER BY h.head_name'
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
            || ($description !== null && Text::length($description) > 500) || !in_array($basis, self::CHARGE_BASES, true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Fee head details are invalid.', 422);
        }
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

    public function feeStructures(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'fees.view');
        $stmt = $this->db->prepare(
            'SELECT f.id, f.cts_trade_id, f.trade_category, f.session_year, f.state_order_reference, t.trade_name, f.structure_code, f.structure_name,
                    f.version_no, f.effective_from, f.effective_to, f.status
             FROM fee_structures f LEFT JOIN cts_trades t ON t.id = f.cts_trade_id
             WHERE f.institute_id = ? ORDER BY f.trade_category IS NULL, f.session_year DESC, f.trade_category, t.trade_name, f.version_no DESC'
        );
        $stmt->execute([$instituteId]);
        $structures = $stmt->fetchAll();
        // The screen lists session fees and the retired trade-wise ones apart: ?scope=session or ?scope=trade.
        $scope = $_GET['scope'] ?? null;
        if (in_array($scope, ['session', 'trade'], true)) {
            $structures = array_values(array_filter($structures, static fn (array $row): bool => ($row['session_year'] !== null) === ($scope === 'session')));
        }
        $items = $this->db->prepare(
            'SELECT i.fee_structure_id, i.fee_head_id, h.head_code, h.head_name, h.charge_basis, i.amount
             FROM fee_structure_items i JOIN fee_heads h ON h.id = i.fee_head_id AND h.institute_id = i.institute_id
             WHERE i.institute_id = ? ORDER BY i.id'
        );
        $items->execute([$instituteId]);
        $items = $items->fetchAll();
        // Each structure carries its own fee-head lines and total, so the list and its detail view show them.
        $byStructure = [];
        foreach ($items as $item) $byStructure[$item['fee_structure_id']][] = $item;
        $saved = [];
        foreach ($structures as $row) $saved[$row['trade_category'] . $row['session_year']] = true;
        foreach ($structures as &$structure) {
            $lines = $byStructure[$structure['id']] ?? [];
            $structure['total_amount'] = Money::formatCents(array_sum(array_map(fn ($line) => Money::parseCents($line['amount']), $lines)));
            $structure['fee_items'] = array_map(fn ($line) => ['fee_head_id' => (int) $line['fee_head_id'], 'head_code' => $line['head_code'], 'head_name' => $line['head_name'], 'charge_basis' => $line['charge_basis'], 'amount' => $line['amount']], $lines);
            $structure['applies_to'] = $structure['trade_name'] ?? self::CATEGORIES[$structure['trade_category']] . ' trades';
            $structure['fee_basis'] = $structure['session_year'] === null ? 'Whole course' : 'Per year';
            // Offers the next session with the yearly increase only while that session has no structure.
            $structure['next_session_open'] = $structure['session_year'] !== null && $structure['session_year'] < (int) substr(self::todayIst(), 0, 4) + 1
                && !isset($saved[$structure['trade_category'] . ($structure['session_year'] + 1)]);
            // An activated structure whose start date is still ahead is a scheduled activation:
            // it can be withdrawn back to DRAFT while it has not started (see withdrawFeeStructure).
            $structure['not_yet_effective'] = $structure['status'] === 'ACTIVE' && $structure['effective_from'] > self::todayIst();
        }
        unset($structure);
        ApiResponse::json(['data' => $structures, 'items' => $items]);
    }

    // Normative training fee of private ITIs a year: DGT letter DGE&T-19/19/2012-CD (Pt), 6 April 2022, 5% more every year
    // from 2024. DGT's Affiliation Norms 2025, para 7.2(vi), make a higher fee a ground of de-affiliation. A State may fix
    // its own norm. Mirrored in frontend/src/lib/feeSessionTable.js.
    private const NORMATIVE_FEE = ['ENGINEERING' => 26000, 'NON_ENGINEERING' => 21200];

    /** The normative training fee of a session in rupees, or null for a session before the 2022 letter. */
    private static function normativeFee(string $category, int $year): ?int
    {
        if ($year < 2022) return null;
        $fee = self::NORMATIVE_FEE[$category];
        for ($session = 2024; $session <= $year; $session++) $fee = (int) round($fee * 105 / 100);
        return $fee;
    }

    private const CATEGORIES = ['ENGINEERING' => 'Engineering', 'NON_ENGINEERING' => 'Non-Engineering'];

    /** "2026-2027" for the session that starts in 2026, as the screens show it. */
    private static function sessionLabel(int $year): string
    {
        return $year . '-' . ($year + 1);
    }

    /**
     * A structure is for one trade category (DGT's Engineering / Non-Engineering) and one academic session. Its amounts
     * are for one year of training; code, name and dates follow from the category and session.
     */
    public function createFeeStructure(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.manage');
        $body = $this->validatedBody();
        $category = $body['trade_category'] ?? null;
        $year = filter_var($body['session_year'] ?? null, FILTER_VALIDATE_INT);
        $items = $body['items'] ?? null;
        if (!is_string($category) || !isset(self::CATEGORIES[$category]) || $year === false || $year < 2014 || $year > (int) substr(self::todayIst(), 0, 4) + 1
            || !is_array($items) || count($items) < 1) {
            ApiResponse::error('VALIDATION_FAILED', 'Choose Engineering or Non-Engineering, the academic session and at least one fee head.', 422);
        }
        $stateOrder = self::stateOrder($body);
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $trade = $pdo->prepare("SELECT 1 FROM trade_units u JOIN cts_trades t ON t.id = u.cts_trade_id
                 WHERE u.institute_id = ? AND t.trade_category = ? AND t.status = 'ACTIVE' AND u.status = 'ACTIVE' AND u.affiliation_status = 'AFFILIATED' LIMIT 1");
            $trade->execute([$instituteId, $category]);
            if (!$trade->fetchColumn()) {
                $pdo->rollBack();
                ApiResponse::error('TRADE_CATEGORY_NOT_IN_INSTITUTE', 'This institute has no affiliated ' . self::CATEGORIES[$category] . ' trade.', 422);
            }
            $next = $pdo->prepare('SELECT COALESCE(MAX(version_no), 0) + 1 FROM fee_structures WHERE institute_id = ? AND trade_category = ? AND session_year = ? FOR UPDATE');
            $next->execute([$instituteId, $category, $year]);
            $version = (int) $next->fetchColumn();
            $label = self::sessionLabel($year);
            $pdo->prepare(
                "INSERT INTO fee_structures (institute_id, trade_category, session_year, state_order_reference, structure_code, structure_name, version_no, effective_from, status, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'DRAFT', ?)"
            )->execute([$instituteId, $category, $year, $stateOrder, ($category === 'ENGINEERING' ? 'ENG-' : 'NON-ENG-') . $year, self::CATEGORIES[$category] . " fee {$label}",
                $version, "{$year}-04-01", $session['user_id']]);
            $structureId = (int) $pdo->lastInsertId();
            $this->insertFeeStructureItems($pdo, $instituteId, $structureId, $items, $category, $year, $stateOrder);
            $pdo->commit();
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
            'message' => "Fee structure for {$label} saved as draft version {$version}."], 201);
    }

    /** Today's date in India, the reference used for fee structure effective dates. */
    private static function todayIst(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    }

    private static function stateOrder(array $body): ?string
    {
        $order = $body['state_order_reference'] ?? null;
        if ($order !== null && (!is_string($order) || Text::length(trim($order)) > 150)) {
            ApiResponse::error('VALIDATION_FAILED', 'State order number must be at most 150 characters.', 422);
        }
        return $order === null || trim($order) === '' ? null : trim($order);
    }

    /**
     * Validate and insert the fee-head lines of a structure draft. Call inside the caller's transaction.
     * The training fee is required and may pass DGT's normative fee only with a State order.
     */
    private function insertFeeStructureItems(PDO $pdo, int $instituteId, int $structureId, array $items, string $category, int $year, ?string $stateOrder): void
    {
        $itemInsert = $pdo->prepare('INSERT INTO fee_structure_items (institute_id, fee_structure_id, fee_head_id, amount) VALUES (?, ?, ?, ?)');
        $head = $pdo->prepare("SELECT charge_basis FROM fee_heads WHERE id = ? AND institute_id = ? AND status = 'ACTIVE'");
        $usedHeads = [];
        $training = 0;
        foreach ($items as $item) {
            if (!is_array($item)) throw new DomainException('Invalid fee structure item.');
            $headId = filter_var($item['fee_head_id'] ?? null, FILTER_VALIDATE_INT);
            $amount = Money::parseCents($item['amount'] ?? null);
            if (!$headId || $amount === false) throw new DomainException('Invalid fee structure item.');
            if (isset($usedHeads[$headId])) throw new DomainException('The same fee head is entered twice. Enter each fee head once.');
            $usedHeads[$headId] = true;
            $head->execute([$headId, $instituteId]);
            $basis = $head->fetchColumn();
            if ($basis === false) throw new DomainException('Fee head is not active in this institute.');
            if ($basis === 'TRAINING') $training += $amount;
            $itemInsert->execute([$instituteId, $structureId, $headId, Money::formatCents($amount)]);
        }
        if ($training === 0) throw new DomainException('Add the training fee: a fee head charged as "Training fee" with its amount for one year.');
        $limit = self::normativeFee($category, $year);
        if ($limit !== null && $training > $limit * 100 && $stateOrder === null) {
            throw new DomainException("The training fee is above DGT's normative fee of ₹" . number_format($limit) . ' a year for ' . self::CATEGORIES[$category]
                . ' trades in session ' . self::sessionLabel($year) . '. Lower it, or enter the State order that allows a higher fee.');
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
            $stmt = $pdo->prepare('SELECT id, trade_category, session_year, status, effective_from FROM fee_structures WHERE id = ? AND institute_id = ? FOR UPDATE');
            $stmt->execute([$structureId, $instituteId]);
            $structure = $stmt->fetch();
            if (!$structure || $structure['status'] !== 'DRAFT') {
                $pdo->rollBack();
                ApiResponse::error('INVALID_FEE_STRUCTURE_STATE', 'Only a draft fee structure can be activated.', 409);
            }
            if ($structure['trade_category'] === null) {
                $pdo->rollBack();
                ApiResponse::error('TRADE_WISE_FEE_RETIRED', 'Fees are now set for Engineering and Non-Engineering trades. Delete this draft and make one for the category and session.', 409);
            }
            $count = $pdo->prepare('SELECT COUNT(*) FROM fee_structure_items WHERE institute_id = ? AND fee_structure_id = ?');
            $count->execute([$instituteId, $structureId]);
            if ((int) $count->fetchColumn() < 1) {
                $pdo->rollBack();
                ApiResponse::error('FEE_STRUCTURE_EMPTY', 'A fee structure needs at least one item.', 422);
            }
            $inactiveHead = $pdo->prepare(
                "SELECT COUNT(*) FROM fee_structure_items i
                 JOIN fee_heads h ON h.id = i.fee_head_id AND h.institute_id = i.institute_id
                 WHERE i.institute_id = ? AND i.fee_structure_id = ? AND h.status <> 'ACTIVE'"
            );
            $inactiveHead->execute([$instituteId, $structureId]);
            if ((int) $inactiveHead->fetchColumn() > 0) {
                $pdo->rollBack();
                ApiResponse::error('FEE_STRUCTURE_HEAD_INACTIVE', 'This draft uses an inactive fee head. Edit the draft to replace it before activating.', 422);
            }
            // Only the latest session shows as ACTIVE. An earlier session's structure is activated for its own admissions
            // without taking that place, and trade-wise structures of the category give way.
            $later = $pdo->prepare("SELECT 1 FROM fee_structures WHERE institute_id = ? AND trade_category = ? AND status = 'ACTIVE' AND session_year > ?");
            $later->execute([$instituteId, $structure['trade_category'], $structure['session_year']]);
            $status = $later->fetchColumn() ? 'INACTIVE' : 'ACTIVE';
            $pdo->prepare(
                "UPDATE fee_structures f LEFT JOIN cts_trades t ON t.id = f.cts_trade_id SET f.status = 'INACTIVE'
                 WHERE f.institute_id = ? AND f.status = 'ACTIVE' AND (t.trade_category = ? OR (f.trade_category = ? AND f.session_year <= ?))"
            )->execute([$instituteId, $structure['trade_category'], $structure['trade_category'], $structure['session_year']]);
            $pdo->prepare(
                "UPDATE fee_structures SET status = ?, activated_by = ?, activated_at = UTC_TIMESTAMP()
                 WHERE id = ? AND institute_id = ? AND status = 'DRAFT'"
            )->execute([$status, $session['user_id'], $structureId, $instituteId]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'FEE_STRUCTURE_ACTIVATED', 'SUCCESS', 'fee_structure', $structureId);
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        $label = self::sessionLabel((int) $structure['session_year']);
        ApiResponse::json(['ok' => true, 'status' => $status, 'message' => "Fee structure activated for admissions of session {$label}."
            . ($status === 'INACTIVE' ? ' It shows as Inactive because a later session is active.' : '')]);
    }

    public function updateFeeStructure(array $session, int $instituteId, int $structureId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.manage');
        $body = $this->validatedBody();
        $items = $body['items'] ?? null;
        if (!is_array($items) || count($items) < 1) {
            ApiResponse::error('VALIDATION_FAILED', 'Add at least one fee head.', 422);
        }
        $stateOrder = self::stateOrder($body);
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT id, trade_category, session_year, status FROM fee_structures WHERE id = ? AND institute_id = ? FOR UPDATE');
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
            if (($body['trade_category'] ?? $structure['trade_category']) !== $structure['trade_category']
                || (int) ($body['session_year'] ?? $structure['session_year']) !== (int) $structure['session_year']) {
                $pdo->rollBack();
                ApiResponse::error('FEE_STRUCTURE_SCOPE_IMMUTABLE', 'The category and session of a saved draft cannot be changed. Delete the draft and create a new one.', 422);
            }
            $pdo->prepare('DELETE FROM fee_structure_items WHERE institute_id = ? AND fee_structure_id = ?')
                ->execute([$instituteId, $structureId]);
            if ($structure['trade_category'] === null) throw new DomainException('This is a trade-wise draft. Delete it and make a fee structure for the category and session.');
            $pdo->prepare('UPDATE fee_structures SET state_order_reference = ? WHERE id = ? AND institute_id = ?')->execute([$stateOrder, $structureId, $instituteId]);
            $this->insertFeeStructureItems($pdo, $instituteId, $structureId, $items, $structure['trade_category'], (int) $structure['session_year'], $stateOrder);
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
            $stmt = $pdo->prepare('SELECT id, status, effective_from FROM fee_structures WHERE id = ? AND institute_id = ? FOR UPDATE');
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
            || ($description !== null && Text::length($description) > 500)
            || !in_array($body['charge_basis'] ?? 'EVERY_YEAR', self::CHARGE_BASES, true) || !in_array($status, ['ACTIVE', 'INACTIVE'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Fee head details are invalid.', 422);
        }
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT charge_basis FROM fee_heads WHERE id = ? AND institute_id = ? FOR UPDATE');
            $stmt->execute([$headId, $instituteId]);
            $current = $stmt->fetchColumn();
            if ($current === false) {
                $pdo->rollBack();
                ApiResponse::error('FEE_HEAD_NOT_FOUND', 'Fee head was not found.', 404);
            }
            $basis = $body['charge_basis'] ?? $current;
            if ($basis !== $current) {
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
        $waivers = $this->db->prepare('SELECT id,waiver_number,amount,reason,status,(SELECT username FROM users WHERE users.id=requested_by) AS requested_by,(SELECT username FROM users WHERE users.id=approved_by) AS approved_by,approved_at,created_at FROM fee_waivers WHERE institute_id=? AND student_fee_account_id=? ORDER BY id DESC');
        $waivers->execute([$instituteId,$account['id']]);
        $refunds = $this->db->prepare('SELECT id,refund_number,amount,refund_method,reference_number,reason,status,(SELECT username FROM users WHERE users.id=requested_by) AS requested_by,(SELECT username FROM users WHERE users.id=approved_by) AS approved_by,(SELECT username FROM users WHERE users.id=paid_by) AS paid_by,approved_at,refunded_at,created_at FROM fee_refunds WHERE institute_id=? AND student_fee_account_id=? ORDER BY id DESC');
        $refunds->execute([$instituteId,$account['id']]);
        $reversals=$this->db->prepare('SELECT r.id,r.original_payment_id,r.reversal_number,r.reason,r.status,(SELECT username FROM users WHERE users.id=r.requested_by) AS requested_by,(SELECT username FROM users WHERE users.id=r.approved_by) AS approved_by,r.reversed_at,r.created_at FROM fee_payment_reversals r JOIN fee_payments p ON p.id=r.original_payment_id AND p.institute_id=r.institute_id WHERE r.institute_id=? AND p.student_fee_account_id=? ORDER BY r.id DESC');
        $reversals->execute([$instituteId,$account['id']]);
        ApiResponse::json(['account' => $account, 'charges' => $charges->fetchAll(), 'ledger' => $ledger->fetchAll(),
            'due_updates'=>$due->fetchAll(),'adjustments'=>$adjustments->fetchAll(),
            'waivers'=>$waivers->fetchAll(),'refunds'=>$refunds->fetchAll(),'reversals'=>$reversals->fetchAll()]);
    }

    /**
     * Opens a fee account and posts the structure charges. Call inside the caller's transaction.
     * Used by the manual "open account" route and by admission approval (automatic opening).
     */
    public static function postFeeAccount(PDO $pdo, int $instituteId, int $enrollmentId, int $structureId, int $userId): int
    {
        $insert = $pdo->prepare('INSERT INTO student_fee_accounts (institute_id, enrollment_id, fee_structure_id) VALUES (?, ?, ?)');
        $insert->execute([$instituteId, $enrollmentId, $structureId]);
        $accountId = (int) $pdo->lastInsertId();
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
        // A trade-wise structure holds the whole course's fee. A session's structure holds one year's fee and is charged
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
             VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), ?)'
        );
        $ledger = $pdo->prepare(
            "INSERT INTO student_fee_ledger_entries (institute_id, student_fee_account_id, entry_type, source_type, source_id, debit_amount, credit_amount, posted_at, posted_by)
             VALUES (?, ?, 'CHARGE', 'CHARGE', ?, ?, 0, UTC_TIMESTAMP(), ?)"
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
                    $item['head_name'] . ($years > 1 ? " - Year {$year}" : ''), Money::formatCents($cents), $userId]);
                $chargeId = (int) $pdo->lastInsertId();
                $ledger->execute([$instituteId, $accountId, $chargeId, Money::formatCents($cents), $userId]);
            }
        }
        return $accountId;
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
     * The activated structure (current or superseded) of the trade's category for the batch's session, highest version first.
     * Sessions before the institute's first category structure keep the older rule: the trade's own structure in force on the
     * admission date. A later session without a structure gets none, so an old rate is never charged by mistake.
     */
    public static function structureForBatch(PDO $pdo, int $instituteId, int $batchId, string $admissionDate): ?int
    {
        $batch = $pdo->prepare(
            'SELECT u.cts_trade_id, t.trade_category, y.session_year FROM batches b
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             JOIN academic_intakes i ON i.id = b.academic_intake_id
             JOIN academic_sessions y ON y.id = i.academic_session_id
             WHERE b.id = ? AND b.institute_id = ?'
        );
        $batch->execute([$batchId, $instituteId]);
        $batch = $batch->fetch(PDO::FETCH_ASSOC);
        if (!$batch) return null;
        $byCategory = $pdo->prepare(
            "SELECT id, session_year FROM fee_structures
             WHERE institute_id = ? AND trade_category = ? AND session_year <= ? AND status IN ('ACTIVE', 'INACTIVE') AND activated_at IS NOT NULL
             ORDER BY session_year DESC, version_no DESC LIMIT 1"
        );
        $byCategory->execute([$instituteId, $batch['trade_category'], $batch['session_year']]);
        if ($structure = $byCategory->fetch(PDO::FETCH_ASSOC)) {
            return (int) $structure['session_year'] === (int) $batch['session_year'] ? (int) $structure['id'] : null;
        }
        $stmt = $pdo->prepare(
            "SELECT id FROM fee_structures
             WHERE institute_id = ? AND cts_trade_id = ? AND status IN ('ACTIVE', 'INACTIVE') AND activated_at IS NOT NULL
               AND effective_from <= ? AND (effective_to IS NULL OR effective_to >= ?)
             ORDER BY effective_from DESC, version_no DESC, id DESC LIMIT 1"
        );
        $stmt->execute([$instituteId, $batch['cts_trade_id'], $admissionDate, $admissionDate]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    public function openFeeAccount(array $session, int $instituteId, int $enrollmentId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'fees.sensitive');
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
                ApiResponse::error('FEE_ACCOUNT_NOT_ELIGIBLE', 'An institute-approved provisional or active enrollment and an activated fee structure for its trade category and session are required.', 422);
            }
            if ($requestedStructure !== null && $requestedStructure !== $structureId) {
                $pdo->rollBack();
                ApiResponse::error('FEE_STRUCTURE_NOT_APPLICABLE', 'Another fee structure applies: the one of the trainee\'s trade category and session.', 422);
            }
            $status = $pdo->prepare('SELECT status FROM enrollments WHERE id = ? AND institute_id = ? FOR UPDATE');
            $status->execute([$enrollmentId, $instituteId]);
            $ended = !in_array($status->fetchColumn(), ['PROVISIONAL', 'ACTIVE'], true);
            // Recovery: an enrollment that ended before its account was opened (no fee structure at approval) can
            // still get one, so its dues are recorded and settled. Principal-only (fees.sensitive), reason required.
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
            if ((string) $error->getCode() === '23000') ApiResponse::error('FEE_ACCOUNT_EXISTS', 'A fee account already exists for this enrollment.', 409);
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id' => $accountId, 'message' => 'Fee account opened' . ($ended ? ' (recovery for an ended enrollment).' : '.')], 201);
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
