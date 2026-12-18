<?php
declare(strict_types=1);

final class PasswordPolicy
{
    /**
     * Common passwords that must never be accepted, even when longer than 12 characters.
     * Lower case, no outer spaces.
     */
    private const COMMON_PASSWORDS = [
        'password', 'password1', 'password123', 'password1234', 'password12345', 'password123456',
        'passw0rd', 'p@ssw0rd', 'p@ssword123', 'qwerty123456', 'qwertyuiop12', 'qwertyuiop123',
        '123456789012', '1234567890123', '012345678901', '111111111111', '000000000000',
        '123123123123', 'abc123456789', 'iloveyou1234', 'welcome12345', 'letmein12345',
        'admin1234567', 'administrator', 'administrator1', 'changeme1234', 'welcome@123',
        'qwerty12345678', 'asdfghjkl123', 'zxcvbnm12345', '1q2w3e4r5t6y', '1qaz2wsx3edc',
        'india1234567', 'bihar1234567', 'itiadmin1234', 'principal123', 'principal@123',
        'student12345', 'student@1234', 'testtesttest', 'temporary123', 'temporary@123',
    ];

    public static function isValid(mixed $password): bool
    {
        if (!is_string($password) || strlen($password) > 1024) {
            return false;
        }
        $characterCount = preg_match_all('/./us', $password);
        if ($characterCount === false || $characterCount < 12 || $characterCount > 128) {
            return false;
        }
        // Whitespace alone, or almost only one character, is not a password.
        if (trim($password) === '') {
            return false;
        }
        $characters = preg_split('//u', $password, -1, PREG_SPLIT_NO_EMPTY);
        if ($characters === false || count(array_unique($characters)) < 6) {
            return false;
        }
        // A single repeated character (for example "aaaaaaaaaaaa") or a short pattern read twice.
        if (count(array_count_values($characters)) === 1) {
            return false;
        }
        $lower = strtolower(trim($password));
        if (in_array($lower, self::COMMON_PASSWORDS, true)) {
            return false;
        }
        foreach (self::COMMON_PASSWORDS as $common) {
            // Do not accept a common password with a digit or symbol added at the ends.
            if (str_starts_with($lower, $common) && strlen($lower) <= strlen($common) + 3) {
                return false;
            }
        }
        return true;
    }
}
