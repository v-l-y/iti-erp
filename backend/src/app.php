<?php
declare(strict_types=1);

require_once __DIR__ . '/Core/bootstrap.php';

// Load modules in dependency order; CLI tools only need the shared bootstrap.
require_once __DIR__ . '/Modules/Auth/AccountLifecycleApi.php';
require_once __DIR__ . '/Modules/Institute/InstituteSetupApi.php';
require_once __DIR__ . '/Modules/Institute/InstituteMailboxApi.php';
require_once __DIR__ . '/Modules/Institute/MessageSenderApi.php';
require_once __DIR__ . '/Modules/Institute/ReminderMessageApi.php';
require_once __DIR__ . '/Modules/Institute/MessageTypeApi.php';
require_once __DIR__ . '/Modules/Institute/MessageHistoryApi.php';
require_once __DIR__ . '/Modules/Institute/InstituteOperationsApi.php';
require_once __DIR__ . '/Modules/Institute/MembershipApi.php';
require_once __DIR__ . '/Modules/Institute/CertificateAuthorityApi.php';
require_once __DIR__ . '/Modules/Academic/AcademicAdmissionApi.php';
require_once __DIR__ . '/Modules/Academic/ExaminationApi.php';
require_once __DIR__ . '/Modules/Fees/FeeApi.php';
require_once __DIR__ . '/Modules/Fees/FeeWorkflowApi.php';
require_once __DIR__ . '/Modules/Fees/FeeReadApi.php';
require_once __DIR__ . '/Modules/Fees/FeeReminderApi.php';
require_once __DIR__ . '/Modules/Auth/AuthApi.php';
require_once __DIR__ . '/Modules/Auth/StudentAuthApi.php';
require_once __DIR__ . '/Modules/Student/StudentApi.php';
require_once __DIR__ . '/Modules/DashboardApi.php';
require_once __DIR__ . '/Modules/Academic/AcademicReportApi.php';
require_once __DIR__ . '/Modules/Academic/AdmissionReportApi.php';
require_once __DIR__ . '/Modules/Core/AuditReportApi.php';
require_once __DIR__ . '/Modules/Academic/BulkAdmissionImportApi.php';
require_once __DIR__ . '/Modules/Academic/BulkFeeOperationsApi.php';
require_once __DIR__ . '/Modules/Academic/BulkOperationsApi.php';
require_once __DIR__ . '/Core/SidhApiClient.php';
require_once __DIR__ . '/Core/ApiKernel.php';
