<?php
declare(strict_types=1);

final class ModuleController
{
    public function __construct(private readonly string $module)
    {
    }

    public function handle(ApiRequest $request): void
    {
        $session = $request->session;
        $db = Database::connection();
        $handled = match ($this->module) {
            'setup' => (new InstituteSetupApi($db, $request))->setupRoutes($request->method, $request->path, $session),
            'access' => (new MembershipApi($db, $request))->accessRoutes($request->method, $request->path, $session),
            'core' => (new InstituteOperationsApi($db, $request))->coreRoutes($request->method, $request->path, $session),
            'academic' => (new AcademicAdmissionApi($db, $request))->academicAdmissionRoutes($request->method, $request->path, $session),
            'examination' => (new ExaminationApi($db, $request))->examRoutes($request->method, $request->path, $session),
            'fees' => $this->dispatchFees($request, $session, $db),
            'dashboard' => (new DashboardApi($db, $request))->dashboardRoutes($request->method, $request->path, $session),
            'academic-report' => (new AcademicReportApi($db, $request))->academicReportRoutes($request->method, $request->path, $session),
            'admission-report' => (new AdmissionReportApi($db, $request))->admissionReportRoutes($request->method, $request->path, $session),
            'audit-report' => (new AuditReportApi($db, $request))->auditReportRoutes($request->method, $request->path, $session),
            'certificate-authority' => (new CertificateAuthorityApi($db, $request))->certificateAuthorityRoutes($request->method, $request->path, $session),
            'quota-config' => (new QuotaConfigApi($db, $request))->quotaConfigRoutes($request->method, $request->path, $session),
            'apaar-consent' => (new ApaarConsentApi($db, $request))->apaarConsentRoutes($request->method, $request->path, $session),
            'bulk-operations' => (new BulkOperationsApi($db, $request))->bulkRoutes($request->method, $request->path, $session),
            'student' => (new StudentApi($db, $request))->studentRoutes($request->method, $request->path, $session),
            default => false,
        };

        if (!$handled) {
            ApiResponse::error('NOT_FOUND', 'API endpoint not found.', 404);
        }
    }

    private function dispatchFees(ApiRequest $request, ?array $session, PDO $db): bool
    {
        return (new FeeApi($db, $request))->feeRoutes($request->method, $request->path, $session)
            || (new FeeWorkflowApi($db, $request))->feeWorkflowRoutes($request->method, $request->path, $session)
            || (new FeeReadApi($db, $request))->feeReadRoutes($request->method, $request->path, $session);
    }
}
