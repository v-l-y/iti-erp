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
            'mailbox' => (new InstituteMailboxApi($db, $request))->mailboxRoutes($request->method, $request->path, $session),
            'message-senders' => (new MessageSenderApi($db, $request))->messageSenderRoutes($request->method, $request->path, $session),
            'reminder-message' => (new ReminderMessageApi($db, $request))->reminderMessageRoutes($request->method, $request->path, $session),
            'message-types' => (new MessageTypeApi($db, $request))->messageTypeRoutes($request->method, $request->path, $session),
            'message-history' => (new MessageHistoryApi($db, $request))->messageHistoryRoutes($request->method, $request->path, $session),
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
            'bulk-operations' => $this->dispatchBulkOperations($request, $session, $db),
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
            || (new FeeReadApi($db, $request))->feeReadRoutes($request->method, $request->path, $session)
            || (new FeeReminderApi($db, $request))->feeReminderRoutes($request->method, $request->path, $session);
    }

    private function dispatchBulkOperations(ApiRequest $request, ?array $session, PDO $db): bool
    {
        return (new BulkOperationsApi($db, $request))->bulkRoutes($request->method, $request->path, $session)
            || (new BulkAdmissionImportApi($db, $request))->admissionImportRoutes($request->method, $request->path, $session)
            || (new OldAdmissionImportApi($db, $request))->oldAdmissionRoutes($request->method, $request->path, $session)
            || (new BulkFeeOperationsApi($db, $request))->feeOperationRoutes($request->method, $request->path, $session);
    }
}
