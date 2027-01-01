<?php
declare(strict_types=1);

final class PermissionPolicy
{
    public const ADMINISTRATOR = [
        'institute.view', 'institute.manage', 'admission.view', 'admission.manage',
        'admission.portal', 'batch.manage', 'examination.view', 'examination.manage',
        'fees.view', 'fees.manage', 'fees.assign', 'student.accounts.manage', 'messages.bulk',
    ];
    public const PRINCIPAL_ONLY = [
        'users.manage', 'units.manage', 'batch.status',
        'admission.review', 'examination.correct', 'certificate.issue', 'fees.approve', 'fees.sensitive',
    ];
    public const STUDENT = [
        'student.profile.view', 'student.admission.view', 'student.fee_account.view',
        'student.exam_results.view', 'student.certificate.view', 'student.payment_history.view',
    ];
    // Existing Principal memberships keep their authority without a mandatory migration.
    public const LEGACY = [
        'units.manage' => 'institute.manage', 'batch.manage' => 'institute.manage',
        'batch.status' => 'institute.manage', 'admission.portal' => 'admission.review',
        'examination.correct' => 'examination.manage', 'fees.sensitive' => 'fees.manage', 'fees.assign' => 'fees.sensitive',
        'student.accounts.manage' => 'users.manage', 'messages.bulk' => 'users.manage',
    ];
    public static function effective(string $role, array $permissions): array
    {
        if ($role === 'PRINCIPAL') {
            foreach (self::LEGACY as $action => $legacy) {
                if (in_array($legacy, $permissions, true)) $permissions[] = $action;
            }
            return array_values(array_unique(array_intersect($permissions, [...self::ADMINISTRATOR, ...self::PRINCIPAL_ONLY])));
        }
        if ($role === 'STUDENT') {
            return array_values(array_intersect($permissions, self::STUDENT));
        }
        return $role === 'ADMINISTRATOR' ? array_values(array_intersect($permissions, self::ADMINISTRATOR)) : [];
    }
}
