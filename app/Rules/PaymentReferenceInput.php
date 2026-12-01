<?php

namespace App\Rules;

use Illuminate\Contracts\Validation\ImplicitRule;

/**
 * Raw (untrimmed) payment reference: at most 150 characters and SafeText-safe.
 *
 * Implicit on purpose. Laravel skips every non-implicit rule (string, max,
 * SafeText) when trim($value) === '', and PHP's trim() also strips NUL and
 * vertical tab. Without this, "\0", "\x0B", " \0 " or 151 spaces would pass
 * validation untouched. Any format (spaces, punctuation, leading zeros) is
 * still accepted; null/missing stays valid.
 */
class PaymentReferenceInput implements ImplicitRule
{
    public const MAX_LENGTH = 150;

    private string $failure = 'characters';

    public function passes($attribute, $value): bool
    {
        if ($value === null) {
            return true;
        }
        if (!(new SafeText())->passes($attribute, $value)) {
            $this->failure = 'characters';

            return false;
        }
        if (mb_strlen($value, 'UTF-8') > self::MAX_LENGTH) {
            $this->failure = 'length';

            return false;
        }

        return true;
    }

    public function message(): string
    {
        return $this->failure === 'length'
            ? 'The :attribute may not be greater than ' . self::MAX_LENGTH . ' characters.'
            : (new SafeText())->message();
    }
}
