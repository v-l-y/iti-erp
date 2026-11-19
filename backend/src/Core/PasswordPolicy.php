<?php
declare(strict_types=1);

final class PasswordPolicy
{
    public static function isValid(mixed $password): bool
    {
        if (!is_string($password) || strlen($password) > 1024) {
            return false;
        }
        $characterCount = preg_match_all('/./us', $password);
        return $characterCount !== false && $characterCount >= 12;
    }
}
