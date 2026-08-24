<?php

namespace App\Http\Requests\User;

use App\Rules\MediaRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Profile update.
 *
 * REWRITTEN from the boilerplate version, which required `first_name`,
 * `last_name`, `username` and `locale` on every call. The app sends `name`,
 * `phone` and `timezone`, so every profile save returned 422 — and because the
 * fields were `required` rather than `sometimes`, even a correctly shaped
 * partial update was rejected.
 *
 * Two changes make it work:
 *
 *  1. Everything is `sometimes`. This is a PATCH in spirit: a user changing
 *     only their timezone must not be forced to resend their name.
 *  2. `name` is accepted and split into the first/last columns the table
 *     actually has — the same normalisation `Register` already does, so the two
 *     entry points cannot drift apart.
 */
class UpdateProfile extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // The app's field. Split in prepareForValidation().
            'name' => ['sometimes', 'string', 'max:241'],

            'first_name' => ['sometimes', 'string', 'max:120'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'username' => ['sometimes', 'string', 'max:120', 'unique:users,username,'.Auth::id()],

            'phone' => ['sometimes', 'nullable', 'string', 'min:8', 'max:20'],
            'mobile_no' => ['sometimes', 'nullable', 'string', 'min:8', 'max:15'],
            'country_code' => ['sometimes', 'nullable', 'string', 'max:5'],
            'timezone' => ['sometimes', 'string', 'max:64', 'timezone'],
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'locale' => ['sometimes', 'string', 'max:5'],

            /*
             * Billing identity — optional, and deliberately so. A consumer on
             * the Rs 99 plan supplies none of this; a required GSTIN field at
             * checkout would cost conversions. It only matters for the B2B
             * customers who ask for a proper tax invoice.
             */
            'billing_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'billing_address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'billing_city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'billing_postal_code' => ['sometimes', 'nullable', 'string', 'max:12'],
            'state_code' => ['sometimes', 'nullable', 'string', 'size:2'],
            // 15 characters in the statutory format. Validated here rather than
            // trusted, because it is printed on a legal document.
            'gstin' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/'],
        ] + MediaRule::rules(config('media.tags.profile'), true);
    }

    /**
     * Normalise `name` into the first/last columns the table actually has.
     *
     * Split on the LAST space, matching Register: "Dhananjay Kumar Thakur"
     * becomes "Dhananjay Kumar" + "Thakur". Single-word names keep an empty
     * last name rather than duplicating the first.
     */
    protected function prepareForValidation(): void
    {
        $name = trim((string) $this->input('name'));

        if ($name === '' || $this->has('first_name')) {
            return;
        }

        $position = strrpos($name, ' ');

        $this->merge([
            'first_name' => $position === false ? $name : substr($name, 0, $position),
            'last_name' => $position === false ? '' : substr($name, $position + 1),
        ]);
    }

    /**
     * Only the keys the caller actually sent, minus the synthetic `name`.
     *
     * `validated()` on its own would hand `UserService::update()` a `name` key
     * that is not a column, and `$user->update()` would silently ignore it
     * while the real columns went unwritten.
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        $data = $this->validated();
        unset($data['name']);

        return $data;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'gstin.regex' => (string) __('validation.custom_messages.gstin_format'),
        ];
    }
}
