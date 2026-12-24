<?php
declare(strict_types=1);

final class ApiRoutes
{
    public static function build(): ApiRouter
    {
        $router = new ApiRouter();
        $auth = new AuthController();
        $health = new HealthController();
        $studentAuth = new StudentAuthController();

        $router->add('#^/api/health$#', [$health, 'handle'], false, ['GET']);
        $router->add('#^/api/auth/login$#', [$auth, 'handle'], false, ['POST']);
        $router->add('#^/api/auth/activate$#', [$auth, 'handle'], false, ['POST']);
        $router->add('#^/api/auth/forgot-password$#', [$auth, 'handle'], false, ['POST']);
        $router->add('#^/api/auth/password-reset$#', [$auth, 'handle'], false, ['POST']);
        $router->add('#^/api/auth/change-temporary-password$#', [$auth, 'handle'], true, ['POST']);
        $router->add('#^/api/auth/csrf$#', [$auth, 'handle'], true, ['GET']);
        $router->add('#^/api/auth/logout$#', [$auth, 'handle'], true, ['POST']);
        $router->add('#^/api/auth/step-up$#', [$auth, 'handle'], true, ['POST']);
        $router->add('#^/api/me$#', [$auth, 'handle'], true, ['GET']);
        $router->add('#^/api/student/login$#', [$studentAuth, 'handle'], false, ['POST']);
        $router->add('#^/api/student/profile$#', [$studentAuth, 'handle'], true, ['GET']);
        $router->add('#^/api/institutes/[1-9][0-9]*/dashboard$#', [new ModuleController('dashboard'), 'handle'], true, ['GET']);
        $router->add('#^/api/institutes/[1-9][0-9]*/academic-report$#', [new ModuleController('academic-report'), 'handle'], true, ['GET']);
        $router->add('#^/api/institutes/[1-9][0-9]*/admission-report$#', [new ModuleController('admission-report'), 'handle'], true, ['GET']);
        $router->add('#^/api/institutes/[1-9][0-9]*/audit-report$#', [new ModuleController('audit-report'), 'handle'], true, ['GET']);
        $router->add('#^/api/institutes/[1-9][0-9]*/certificate-authorities(?:/.*)?$#', [new ModuleController('certificate-authority'), 'handle'], true, ['GET', 'POST', 'DELETE']);
        $router->add('#^/api/institutes/[1-9][0-9]*/bulk(?:/.*)?$#', [new ModuleController('bulk-operations'), 'handle']);
        $router->add('#^/api/student(?:/.*)?$#', [new ModuleController('student'), 'handle']);

        $router->add('#^/api/institutes/initial$#', [new ModuleController('setup'), 'handle'], true, ['POST']);
        $router->add('#^/api/institutes/[1-9][0-9]*$#', [new ModuleController('setup'), 'handle'], true, ['GET', 'POST']);
        $router->add('#^/api/institutes/[1-9][0-9]*/mailbox$#', [new ModuleController('mailbox'), 'handle'], true, ['GET', 'POST']);
        $router->add('#^/api/institutes/[1-9][0-9]*/message-senders(?:/(?:sms|whatsapp))?$#', [new ModuleController('message-senders'), 'handle'], true, ['GET', 'POST']);
        $router->add('#^/api/institutes/[1-9][0-9]*/reminder-message$#', [new ModuleController('reminder-message'), 'handle'], true, ['GET', 'POST']);
        $router->add('#^/api/institutes/[1-9][0-9]*/message-types(?:/(?:trainees|send|[1-9][0-9]*(?:/delete)?))?$#', [new ModuleController('message-types'), 'handle'], true, ['GET', 'POST']);
        $router->add('#^/api/institutes/[1-9][0-9]*/message-history$#', [new ModuleController('message-history'), 'handle'], true, ['GET']);
        $router->add('#^/api/institutes/[1-9][0-9]*/memberships(?:/.*)?$#', [new ModuleController('access'), 'handle']);
        $router->add('#^/api/institutes/[1-9][0-9]*/student-users(?:/resend-activation)?$#', [new ModuleController('access'), 'handle'], true, ['POST']);
        $router->add('#^/api/institutes/[1-9][0-9]*/principal-invitations$#', [new ModuleController('access'), 'handle'], true, ['POST']);
        $router->add('#^/api/master/(?:cts-trades|shifts)$#', [new ModuleController('core'), 'handle'], true, ['GET']);
        $router->add('#^/api/institutes/[1-9][0-9]*/(?:trade-units|itsu)(?:/.*)?$#', [new ModuleController('core'), 'handle']);
        $router->add('#^/api/institutes/[1-9][0-9]*/(?:academic-sessions|academic-intakes|academic-intake-date-history)$#', [new ModuleController('academic'), 'handle'], true, ['GET']);
        $router->add('#^/api/institutes/[1-9][0-9]*/(?:(?:course-years|course-year-date-history|batches|admissions)(?:/.*)?|enrollments(?:/[1-9][0-9]*/status)?)$#', [new ModuleController('academic'), 'handle']);
        $router->add('#^/api/institutes/[1-9][0-9]*/(?:exam-records|certificate-records|enrollments/[1-9][0-9]*/(?:exams|certificate))(?:/.*)?$#', [new ModuleController('examination'), 'handle']);
        $router->add('#^/api/institutes/[1-9][0-9]*/(?:fee-[a-z-]+|payment-reversals)(?:/.*)?$#', [new ModuleController('fees'), 'handle']);
        $router->add('#^/api/institutes/[1-9][0-9]*/(?:enrollments/[1-9][0-9]*/fee-account|cash-drawers(?:/(?:open|close|adjustments))?|cash-drawer-movements)$#', [new ModuleController('fees'), 'handle']);

        return $router;
    }
}
