<?php
declare(strict_types=1);

final class Money
{
    public static function parseCents(mixed $value): int|false
    {
        if (!is_string($value) && !is_int($value)) {
            return false;
        }
        $text = (string) $value;
        if (preg_match('/^(0|[1-9][0-9]{0,9})(?:\.([0-9]{1,2}))?$/', $text, $matches) !== 1) {
            return false;
        }
        return ((int) $matches[1] * 100) + (int) str_pad($matches[2] ?? '0', 2, '0');
    }

    public static function parseSignedCents(string $value): int|false
    {
        if (preg_match('/^-?(0|[1-9][0-9]{0,9})(?:\.([0-9]{1,2}))?$/', $value, $matches) !== 1) {
            return false;
        }
        $magnitude = ((int) $matches[1] * 100) + (int) str_pad($matches[2] ?? '0', 2, '0');
        return str_starts_with($value, '-') ? -$magnitude : $magnitude;
    }

    /** For a message on the screen: 2771300 -> "₹27,713.00", grouped as in India. */
    public static function display(int $cents): string
    {
        [$rupees, $paise] = explode('.', self::formatCents(abs($cents)));
        return ($cents < 0 ? '-' : '') . '₹' . preg_replace('/(?<=\d)(?=(?:\d{2})*\d{3}$)/', ',', $rupees) . '.' . $paise;
    }

    public static function formatCents(int $cents): string
    {
        $negative = $cents < 0;
        $absolute = abs($cents);
        return ($negative ? '-' : '') . intdiv($absolute, 100) . '.' . str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }
}
