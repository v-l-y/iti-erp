<?php
declare(strict_types=1);

final class AssertionFailed extends RuntimeException
{
}

/** Shared state and helpers for the test files: signed-in clients, the seeded ids and common workflow steps. */
final class TestContext
{
    /** @var array<string, ApiClient> */
    private array $clients = [];
    private int $traineeNumber = 0;

    public function __construct(
        public readonly PDO $pdo,
        public readonly Fixture $fixture,
        private readonly string $baseUrl,
        private readonly string $origin,
    ) {
    }

    public function as(string $username): ApiClient
    {
        return $this->clients[$username] ??= ApiClient::signIn($this->baseUrl, $this->origin, $username, Fixture::PASSWORD);
    }

    public function institute(string $key = 'A'): string
    {
        return '/api/institutes/' . $this->fixture->ids['institute'][$key];
    }

    // ---- assertions ----

    public function status(array $response, int $expected, string $what): array
    {
        if ($response['status'] !== $expected) {
            throw new AssertionFailed("{$what}: expected HTTP {$expected}, got {$response['status']} " . json_encode($response['body'], JSON_UNESCAPED_SLASHES));
        }
        return $response['body'];
    }

    public function error(array $response, int $status, string $code, string $what): void
    {
        $this->status($response, $status, $what);
        $actual = $response['body']['error']['code'] ?? null;
        if ($actual !== $code) throw new AssertionFailed("{$what}: expected error {$code}, got " . json_encode($actual));
    }

    public function same(mixed $expected, mixed $actual, string $what): void
    {
        if ($expected !== $actual) {
            throw new AssertionFailed("{$what}: expected " . json_encode($expected) . ', got ' . json_encode($actual));
        }
    }

    public function true(bool $condition, string $what): void
    {
        if (!$condition) throw new AssertionFailed($what);
    }

    public function scalar(string $sql, array $params = []): mixed
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    // ---- workflow steps ----

    private bool $feeStructureReady = false;

    /** Institute A's active fee structure for the test trade (Rs 12,000 tuition), created once by the Principal. */
    public function ensureFeeStructure(): void
    {
        if ($this->feeStructureReady) return;
        $principal = $this->as('principal_a');
        $head = $this->status($principal->post($this->institute() . '/fee-heads', ['head_code' => 'TUITION', 'head_name' => 'Tuition fee']), 201, 'create fee head');
        $structure = $this->status($principal->post($this->institute() . '/fee-structures', [
            'cts_trade_id' => $this->fixture->ids['trade'], 'structure_code' => 'TW-FEE', 'structure_name' => 'Test Welder fee',
            'effective_from' => Fixture::day(-365), 'items' => [['fee_head_id' => $head['id'], 'amount' => '12000.00']],
        ]), 201, 'create fee structure');
        $this->status($principal->post($this->institute() . "/fee-structures/{$structure['id']}/activate"), 200, 'activate fee structure');
        $this->feeStructureReady = true;
    }

    /** Application by an Administrator; returns the admission id. */
    public function apply(string $institute = 'A', string $by = 'admin_full'): int
    {
        $client = $this->as($by);
        $body = $this->status(
            $client->post($this->institute($institute) . '/admissions', Fixture::application($this->fixture->ids['batch'][$institute], ++$this->traineeNumber)),
            201, 'create admission');
        return (int) $body['id'];
    }

    /** SIDH verified with SRN and PRN (Administrator with admission.portal). */
    public function verifyOnSidh(int $admissionId, string $institute = 'A', string $by = 'admin_full'): void
    {
        $this->status($this->as($by)->post($this->institute($institute) . "/admissions/{$admissionId}/portal-status", [
            'portal_status' => 'SIDH_VERIFIED', 'portal_reference' => "SIDH-REF-{$admissionId}",
            'prn' => 'PRN' . str_pad((string) ($admissionId + 1000 * ($institute === 'A' ? 1 : 2)), 8, '0', STR_PAD_LEFT),
            'state_registration_number' => 'SRN' . $institute . $admissionId,
        ]), 200, 'record SIDH verification');
    }

    /** Full admission: apply, verify on SIDH, Principal approves. Returns [admission id, enrollment id, approval body]. */
    public function admit(string $institute = 'A'): array
    {
        $admissionId = $this->apply($institute, $institute === 'A' ? 'admin_full' : 'principal_b');
        $this->verifyOnSidh($admissionId, $institute, $institute === 'A' ? 'admin_full' : 'principal_b');
        $body = $this->status($this->as($institute === 'A' ? 'principal_a' : 'principal_b')
            ->post($this->institute($institute) . "/admissions/{$admissionId}/decision", ['decision' => 'APPROVED']), 200, 'approve admission');
        return [$admissionId, (int) $body['fee_account']['enrollment_id'], $body];
    }

    /** Fee account of an enrollment, with charge ids. */
    public function feeAccount(int $enrollmentId, string $by = 'admin_full'): array
    {
        return $this->status($this->as($by)->get($this->institute() . "/enrollments/{$enrollmentId}/fee-account"), 200, 'read fee account');
    }

    /** Payment of $amount against the account's first charge. */
    public function paymentBody(array $account, string $amount, string $receipt): array
    {
        return [
            'idempotency_key' => bin2hex(random_bytes(12)),
            'amount' => $amount,
            'payment_method' => 'UPI',
            'reference_number' => 'UPI' . $receipt,
            'receipt_number' => $receipt,
            'next_due_date' => Fixture::day(30),
            'allocations' => [['charge_id' => (int) $account['charges'][0]['id'], 'amount' => $amount]],
        ];
    }
}
