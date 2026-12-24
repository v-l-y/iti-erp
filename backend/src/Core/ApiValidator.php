<?php
declare(strict_types=1);

final class ApiValidator
{
    /** The only request fields that hold a list or an object. A new one must be added here before it is accepted. */
    private const COLLECTION_FIELDS = ['allocations', 'blanks', 'columns', 'declaration', 'items', 'payments', 'permissions', 'qualifications',
        'requests', 'rows', 'student', 'subject_marks', 'subjects'];

    /** @return array<string, string> */
    public static function requestBodyErrors(array $data, int $maxText = 50000): array
    {
        $errors = [];
        foreach ($data as $field => $value) {
            if (!is_string($field) || preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/', $field) !== 1) {
                $errors['body'] = 'Request field names must be valid identifiers of at most 64 characters.';
                continue;
            }
            self::inspectField($field, $value, $field, 0, $errors, $maxText);
        }
        return $errors;
    }

    /**
     * Validate a decoded request body. Rules support required, nullable, type,
     * min, max, pattern, values, and email. Returns field-keyed error messages.
     *
     * @param array<string, mixed> $data
     * @param array<string, array<string, mixed>> $rules
     * @return array<string, string>
     */
    public static function errors(array $data, array $rules): array
    {
        $errors = [];
        foreach ($rules as $field => $rule) {
            $exists = array_key_exists($field, $data);
            $value = $exists ? $data[$field] : null;
            $label = $rule['label'] ?? $field;

            if (!$exists) {
                if (($rule['required'] ?? false) === true) {
                    $errors[$field] = $label . ' is required.';
                }
                continue;
            }

            if ($value === null || (is_string($value) && trim($value) === '')) {
                if (($rule['required'] ?? false) === true && !($rule['nullable'] ?? false)) {
                    $errors[$field] = $label . ' is required.';
                }
                continue;
            }

            $type = $rule['type'] ?? 'string';
            $validType = match ($type) {
                'string' => is_string($value),
                'integer' => is_int($value) || (is_string($value) && filter_var($value, FILTER_VALIDATE_INT) !== false),
                'number' => is_numeric($value),
                'boolean' => is_bool($value) || in_array($value, [0, 1, '0', '1'], true),
                'array' => is_array($value) && array_is_list($value),
                'object' => is_array($value) && !array_is_list($value),
                default => false,
            };
            if (!$validType) {
                $errors[$field] = $label . ' has an invalid type.';
                continue;
            }

            if ($type === 'string') {
                $length = preg_match_all('/./us', $value);
                if ($length === false) {
                    $errors[$field] = $label . ' must be valid text.';
                    continue;
                }
                if (isset($rule['min']) && $length < $rule['min']) {
                    $errors[$field] = $label . ' is too short.';
                    continue;
                }
                if (isset($rule['max']) && $length > $rule['max']) {
                    $errors[$field] = $label . ' is too long.';
                    continue;
                }
                if (isset($rule['pattern']) && preg_match($rule['pattern'], $value) !== 1) {
                    $errors[$field] = $label . ' has an invalid format.';
                    continue;
                }
                if (($rule['email'] ?? false) && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    $errors[$field] = $label . ' must be a valid email address.';
                    continue;
                }
                if (($rule['date'] ?? false) && !self::isDate($value)) {
                    $errors[$field] = $label . ' must be a valid date in YYYY-MM-DD format.';
                    continue;
                }
            } elseif (in_array($type, ['integer', 'number'], true)) {
                $number = (float) $value;
                if (isset($rule['min']) && $number < $rule['min']) {
                    $errors[$field] = $label . ' is below the minimum.';
                    continue;
                }
                if (isset($rule['max']) && $number > $rule['max']) {
                    $errors[$field] = $label . ' exceeds the maximum.';
                    continue;
                }
            }

            if (isset($rule['values']) && !in_array($value, $rule['values'], true)) {
                $errors[$field] = $label . ' has an invalid value.';
            }
        }
        return $errors;
    }

    public static function requireValid(array $data, array $rules): void
    {
        $errors = self::errors($data, $rules);
        if ($errors !== []) {
            ApiResponse::error('VALIDATION_FAILED', 'One or more fields are invalid.', 422, ['fields' => $errors]);
        }
    }

    private static function isDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    /** @param array<string, string> $errors */
    private static function inspectField(string $name, mixed $value, string $path, int $depth, array &$errors, int $maxText): void
    {
        if (is_array($value) && !in_array($name, self::COLLECTION_FIELDS, true)) {
            $errors[$path] = 'Must be a single value, not a list.';
            return;
        }
        self::inspectValue($value, $path, $depth, $errors, $maxText);
    }

    /** @param array<string, string> $errors */
    private static function inspectValue(mixed $value, string $path, int $depth, array &$errors, int $maxText): void
    {
        if ($depth > 16) {
            $errors[$path] = 'Nested request data is too deep.';
            return;
        }
        if (is_string($value)) {
            $length = preg_match_all('/./us', $value);
            if ($length === false || $length > $maxText || str_contains($value, "\0")) {
                $errors[$path] = "Text is invalid or exceeds {$maxText} characters.";
            }
            return;
        }
        if (is_float($value) && !is_finite($value)) {
            $errors[$path] = 'Number must be finite.';
            return;
        }
        if (is_array($value)) {
            if (count($value) > 1000) {
                $errors[$path] = 'A request collection cannot contain more than 1000 items.';
                return;
            }
            foreach ($value as $key => $child) {
                $childPath = is_int($key) ? $path . '.' . $key : $path . '.' . $key;
                if (is_string($key) && preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/', $key) !== 1) {
                    $errors[$childPath] = 'Nested field names must be valid identifiers of at most 64 characters.';
                    continue;
                }
                if (is_string($key)) {
                    self::inspectField($key, $child, $childPath, $depth + 1, $errors, $maxText);
                } else {
                    self::inspectValue($child, $childPath, $depth + 1, $errors, $maxText);
                }
            }
        }
    }
}
