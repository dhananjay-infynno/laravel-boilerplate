<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\Language;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A comma-separated list of codes from the language catalogue.
 *
 * Validated rather than silently filtered, for the same reason as
 * `CurrencyCodeList`: an operator who ticks three languages and finds two
 * saved deserves to be told which one was refused.
 */
final class LanguageCodeList implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $raw = is_string($value) ? trim($value) : '';

        // Empty is meaningful: it is how "every language" is stored.
        if ($raw === '') {
            return;
        }

        $unknown = [];

        foreach (explode(',', $raw) as $code) {
            $code = strtolower(trim($code));

            if ($code !== '' && ! Language::exists($code)) {
                $unknown[$code] = true;
            }
        }

        if ($unknown !== []) {
            $fail((string) __('validation.custom_messages.language_list_unknown', [
                'codes' => implode(', ', array_keys($unknown)),
            ]));
        }
    }
}
