<?php
declare(strict_types=1);

final class DateValue
{
    public static function isValid(mixed $value): bool
    {
        if (!is_string($value) || str_contains($value, "\0")) {
            return false;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    /** Today's calendar date in India (all regulatory dates are IST calendar dates). */
    public static function todayIst(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    }

    /** A stored date as the screens show it: 31/08/2026. */
    public static function display(string $date): string
    {
        return implode('/', array_reverse(explode('-', substr($date, 0, 10))));
    }

    /** Batch admission status: Open up to and including the intake's effective closing date, Closed after it. */
    public static function admissionStatus(?string $endDate, string $today): string
    {
        return $endDate !== null && self::isValid($endDate) && $today <= $endDate ? 'Open' : 'Closed';
    }
}
