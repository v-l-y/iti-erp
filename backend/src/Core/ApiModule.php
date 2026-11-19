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

    protected function audit(?int $actorId, ?int $targetId, ?int $instituteId, string $event, string $outcome): void
    {
        $this->auditLogger->record($actorId, $targetId, $instituteId, $event, $outcome);
    }

    /** @return array<string, mixed> */
    protected function validatedBody(): array
    {
        $body = $this->request->body();
        $errors = ApiValidator::requestBodyErrors($body);
        if ($errors !== []) {
            ApiResponse::error('VALIDATION_FAILED', 'Request data has an invalid structure.', 422, ['fields' => $errors]);
        }
        return $body;
    }
}
