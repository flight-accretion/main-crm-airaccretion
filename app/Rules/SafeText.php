<?php

namespace App\Rules;

use Illuminate\Contracts\Validation\Rule;

/**
 * Free text that is safe to store in PostgreSQL text/varchar columns:
 * valid UTF-8 and no NUL or other control characters (tab, line feed and
 * carriage return are allowed). All printable characters, including banking
 * punctuation, spaces and leading zeros, are accepted unchanged.
 */
class SafeText implements Rule
{
    public function passes($attribute, $value): bool
    {
        if ($value === null) {
            return true;
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return false;
        }

        return preg_match(
            '/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}-\x{009F}]/u',
            $value
        ) === 0;
    }

    public function message(): string
    {
        return 'The :attribute contains invalid characters. Remove hidden or unsupported characters and try again.';
    }
}
