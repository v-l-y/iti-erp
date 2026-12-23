<?php
declare(strict_types=1);

final class Text
{
    /** Longest reason, in characters, for the fee requests whose reason column is TEXT. */
    public const MAX_REASON = 2000;

    /** Length in characters, as VARCHAR counts it. strlen() counts bytes, three for each Hindi letter. */
    public static function length(string $value): int|false
    {
        $length = preg_match_all('/./us', $value);
        return $length === false ? false : $length;
    }
}
