<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Suspend or restore a customer account.
 *
 * Authorisation is the middleware's (`admin` on the group) and the service's —
 * which is where the rules that need to know WHO is acting on WHOM live: not
 * yourself, not a colleague unless you are super-admin.
 */
final class SuspendUser extends FormRequest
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
            'is_suspended' => ['required', 'boolean'],

            /*
             * Required in practice, but enforced in the SERVICE rather than
             * here — the rule is "required when suspending, forbidden when
             * restoring", and `required_if` on a boolean is a well-known trap:
             * it compares against the string "1" after the boolean cast has
             * already run, so it passes when it should not.
             *
             * 500 because it is shown back to the customer in the app and
             * stored on the row; a paragraph is a reason, an essay is a note
             * that belongs somewhere else.
             */
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
