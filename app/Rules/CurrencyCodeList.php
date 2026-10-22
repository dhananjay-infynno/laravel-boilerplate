<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\Currency;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A comma-separated list of codes from the currency catalogue.
 *
 * Validated rather than silently filtered. `Currency::enabled()` drops anything
 * it does not recognise when READING, which is the right behaviour there — a
 * stale code left over from a removed catalogue entry must not break the app.
 * But dropping on WRITE would mean an operator ticks five currencies, saves,
 * and finds four, with nothing to explain the missing one.
 *
 * The rule names the offender so the fix is obvious.
 */
final class CurrencyCodeList implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $raw = is_string($value) ? trim($value) : '';

        // Empty is meaningful: it is how "no restriction" is stored.
        if ($raw === '') {
            return;
        }

        $unknown = [];

        foreach (explode(',', $raw) as $code) {
            $code = strtoupper(trim($code));

            if ($code === '') {
                continue;
            }

            if (! Currency::exists($code)) {
                $unknown[$code] = true;
            }
        }

        if ($unknown !== []) {
            $fail((string) __('validation.custom_messages.currency_list_unknown', ['codes' => implode(', ', array_keys($unknown))]));
        }
    }
}
