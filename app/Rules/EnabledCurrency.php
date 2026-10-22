<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\Currency;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An ISO currency code the operator has actually switched on.
 *
 * Not `in:INR,USD,…` baked into a rule array: the allow-list is a runtime
 * setting, and an enum in the validator would drift from the checkboxes on the
 * settings screen the first time somebody changed one.
 *
 * The distinction from `Currency::exists()` matters. A code in the catalogue
 * but switched off is not "unknown", it is "not on offer" — and the message
 * says so, because "that is not a currency" would send an operator looking for
 * a typo in a code that is spelled perfectly.
 */
final class EnabledCurrency implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $code = is_string($value) ? strtoupper(trim($value)) : '';

        if (! Currency::exists($code)) {
            $fail((string) __('validation.custom_messages.currency_unknown'));

            return;
        }

        if (! Currency::isEnabled($code)) {
            $fail((string) __('validation.custom_messages.currency_not_offered'));
        }
    }
}
