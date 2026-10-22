<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * Staff setting a customer's password.
 *
 * ── Its own request, its own route, its own audit entry ─────────────────────
 *
 * Kept apart from `UpdateUser` on purpose. This is the most abusable action in
 * the panel — a password somebody else chose is indistinguishable afterwards
 * from one the customer chose — and sharing a validation path with "fix a typo
 * in a surname" would eventually mean sharing a permission check too.
 *
 * ── `confirmed`, even though an admin is typing it ──────────────────────────
 *
 * The customer cannot see what was typed and will be locked out by a typo, with
 * no way to tell the difference between "wrong password" and "wrong password
 * was set for me". Typing it twice is cheap; that support call is not.
 *
 * `Password::defaults()` is the app-wide rule — 10 characters with mixed case,
 * numbers and symbols in production. Staff-set passwords are held to the same
 * standard as customer-set ones rather than a weaker one for convenience.
 */
final class SetUserPassword extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
        ];
    }
}
