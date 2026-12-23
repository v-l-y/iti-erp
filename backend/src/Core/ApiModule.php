<?php
declare(strict_types=1);

abstract class ApiModule
{
    protected readonly ApiSecurity $security;
    protected readonly AuditLogger $auditLogger;
    protected readonly InstituteAuthorizer $instituteAuthorizer;
    protected readonly FeeLedgerWriter $feeLedgerWriter;

    public function __construct(
        protected readonly PDO $db,
        protected readonly ApiRequest $request,
    ) {
        $this->security = new ApiSecurity($request);
        $this->auditLogger = new AuditLogger($db, $this->security);
        $this->instituteAuthorizer = new InstituteAuthorizer($db, $this->auditLogger);
        $this->feeLedgerWriter = new FeeLedgerWriter($db);
    }

    protected function authorizeInstitute(array $session, int $instituteId, string $permission): array
    {
        return $this->instituteAuthorizer->authorize($session, $instituteId, $permission);
    }

    /** @param non-empty-list<string> $permissions */
    protected function authorizeInstituteAny(array $session, int $instituteId, array $permissions): array
    {
        return $this->instituteAuthorizer->authorizeAny($session, $instituteId, $permissions);
    }

    protected function audit(?int $actorId, ?int $targetId, ?int $instituteId, string $event, string $outcome, ?string $recordType = null, ?int $recordId = null): void
    {
        $this->auditLogger->record($actorId, $targetId, $instituteId, $event, $outcome, $recordType, $recordId);
    }

    /**
     * Respond with a register list. `?limit=1..100&offset=N&q=text` returns one page with the total matching
     * count, and `q` searches the given columns on the server, so search covers every record rather than only
     * the loaded page. Without `limit` the first page (50 rows) is returned. Pass $allowUnbounded = true only
     * for small reference/master lists that callers rely on returning in full.
     *
     * @param list<mixed> $params values for the placeholders in $where
     * @param list<string> $searchColumns SQL expressions matched with LIKE '%q%'
     * @param array<string, string> $filters optional query keys mapped to columns; `key=A,B` keeps rows whose column is A or B
     */
    protected function respondList(string $select, string $from, string $where, array $params, string $order, array $searchColumns, array $filters = [], ?callable $transform = null, bool $allowUnbounded = false): never
    {
        foreach ($filters as $key => $column) {
            $value = $this->request->query($key);
            if ($value === null || $value === '') continue;
            $values = is_string($value) ? explode(',', $value) : [];
            if ($values === [] || count($values) > 10 || array_filter($values, static fn(string $item): bool => preg_match('/\A[A-Z_]{1,40}\z/', $item) !== 1)) {
                ApiResponse::error('VALIDATION_FAILED', "Filter {$key} must be a comma-separated list of status codes.", 422);
            }
            $where .= " AND {$column} IN (" . implode(',', array_fill(0, count($values), '?')) . ')';
            $params = [...$params, ...$values];
        }
        $limitParam = $this->request->query('limit');
        if ($limitParam === null && !$allowUnbounded) {
            $limitParam = '50';
        }
        if ($limitParam === null) {
            $stmt = $this->db->prepare("$select $from WHERE $where ORDER BY $order");
            $stmt->execute($params);
            $rows = $stmt->fetchAll();
            ApiResponse::json(['data' => $transform ? $transform($rows) : $rows]);
        }
        $limit = filter_var($limitParam, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        $offset = filter_var($this->request->query('offset', '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $search = $this->request->query('q', '');
        if ($limit === false || $offset === false || !is_string($search) || Text::length($search) > 100) {
            ApiResponse::error('VALIDATION_FAILED', 'Use limit 1-100, a non-negative offset and a search of up to 100 characters.', 422);
        }
        $search = trim($search);
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where .= ' AND (' . implode(' OR ', array_map(static fn(string $column): string => "$column LIKE ?", $searchColumns)) . ')';
            $params = [...$params, ...array_fill(0, count($searchColumns), $like)];
        }
        $count = $this->db->prepare("SELECT COUNT(*) $from WHERE $where");
        $count->execute($params);
        $stmt = $this->db->prepare("$select $from WHERE $where ORDER BY $order LIMIT $limit OFFSET $offset");
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        ApiResponse::json(['data' => $transform ? $transform($rows) : $rows, 'total' => (int) $count->fetchColumn(), 'limit' => $limit, 'offset' => $offset]);
    }

    /** @return array{0: int, 1: int} validated limit and offset for a bounded detail/history response */
    protected function paginationParams(int $defaultLimit = 50, int $maxLimit = 100): array
    {
        $limitParam = $this->request->query('limit');
        $offsetParam = $this->request->query('offset');
        $limit = ($limitParam === null || $limitParam === '')
            ? $defaultLimit
            : filter_var($limitParam, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $maxLimit]]);
        $offset = ($offsetParam === null || $offsetParam === '')
            ? 0
            : filter_var($offsetParam, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($limit === false || $offset === false) {
            ApiResponse::error('VALIDATION_FAILED', "Use limit 1-{$maxLimit} and a non-negative offset.", 422);
        }
        return [(int) $limit, (int) $offset];
    }

    /** @return array<string, mixed> */
    protected function validatedBody(int $maxText = 50000): array
    {
        $body = $this->request->body();
        $errors = ApiValidator::requestBodyErrors($body, $maxText);
        if ($errors !== []) {
            ApiResponse::error('VALIDATION_FAILED', 'Request data has an invalid structure.', 422, ['fields' => $errors]);
        }
        return $body;
    }
}
