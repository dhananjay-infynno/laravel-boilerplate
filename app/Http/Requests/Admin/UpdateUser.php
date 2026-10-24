<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Rules\EnabledCurrency;
use App\Support\Language;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Staff editing a customer's details.
 *
 * ── A patch, not a replacement ──────────────────────────────────────────────
 *
 * Every rule is `sometimes`, so a form that submits only the field somebody
 * touched changes only that field. The alternative — sending the whole record
 * back — means two staff members editing one customer overwrite each other
 * with values neither of them typed.
 *
 * ── What is deliberately NOT here ───────────────────────────────────────────
 *
 * `password` has its own endpoint and its own request. Folding it in would mean
 * a routine name correction and an account takeover share a validation path, an
 * audit entry and a permission check, and the first time that matters is the
 * time somebody needed them to be different.
 *
 * Theme, accent colour and the in-app lock are not editable by staff either.
 * Those belong to the person holding the phone; a support agent changing
 * somebody's colour scheme is not a support action.
 */
final class UpdateUser extends FormRequest
{
    public function authorize(): bool
    {
        // The route carries `permission:users.update`, and the service applies
        // the self/colleague guards. Nothing left to decide here.
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'first_name' => ['sometimes', 'string', 'max:100'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:100'],

            /*
             * Unique across users, ignoring this one.
             *
             * Without the ignore, saving the form without touching the email
             * fails validation against the customer's own address — which
             * reads as "this email is taken" about the email they already have.
             */
            'email' => [
                'sometimes',
                'email',
                'max:190',
                Rule::unique('users', 'email')->ignore($this->route('uuid'), 'uuid'),
            ],

            // `users.phone` — the one phone column. `mobile_no` from an older
            // admin build is folded into it in prepareForValidation().
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'country_code' => ['sometimes', 'nullable', 'string', 'max:8'],

            // Display settings. Same bounds the customer's own endpoint uses —
            // two different limits on one column is how invalid data arrives.
            'decimal_places' => ['sometimes', 'integer', 'between:0,4'],
            'currency_code' => ['sometimes', 'string', 'size:3', new EnabledCurrency],
            'date_format' => ['sometimes', 'string', 'max:20'],
            /*
             * Any TRANSLATED language, switched on or not. Staff setting a
             * customer's language is a support action ("my mother reads only
             * Gujarati"), and the allow-list governs what customers can pick
             * for themselves — it should not stop support from helping.
             */
            'language' => ['sometimes', 'string', Rule::in(array_keys(Language::catalogue()))],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('phone') && $this->has('mobile_no')) {
            $this->merge(['phone' => $this->input('mobile_no')]);
        }

        if ($this->has('currency_code')) {
            $this->merge(['currency_code' => strtoupper((string) $this->input('currency_code'))]);
        }

        if ($this->has('language')) {
            $this->merge(['language' => strtolower(trim((string) $this->input('language')))]);
        }

        if ($this->has('email')) {
            $this->merge(['email' => strtolower(trim((string) $this->input('email')))]);
        }
    }
}
