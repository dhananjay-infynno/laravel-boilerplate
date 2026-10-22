<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\Language;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A language code the operator has actually switched on.
 *
 * "Not translated" and "not on offer" are different answers, and the message
 * says which, so nobody goes hunting for a typo in a code spelled correctly.
 */
final class EnabledLanguage implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $code = is_string($value) ? strtolower(trim($value)) : '';

        if (! Language::exists($code)) {
            $fail((string) __('validation.custom_messages.language_unknown'));

            return;
        }

        if (! Language::isEnabled($code)) {
            $fail((string) __('validation.custom_messages.language_not_offered'));
        }
    }
}
