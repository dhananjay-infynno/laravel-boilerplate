<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Replace the roles held by one account.
 *
 * A full replacement rather than add/remove, matching the role editor: two
 * admins staffing the same person would otherwise interleave into a set
 * neither of them chose.
 *
 * Who may do this, and to whom, is decided by `AdminUserService::setRoles` —
 * the rules depend on the ACTOR and the SUBJECT together, which a form request
 * cannot see.
 */
final class SetUserRoles extends FormRequest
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
            /*
             * `present`, not `required` — an empty array is the meaningful
             * instruction "take away everything", and `required` rejects it.
             * That is the exact request somebody makes when a colleague
             * leaves, so it has to be expressible.
             */
            'roles' => ['present', 'array'],

            /*
             * Not validated against a list of names here. The service resolves
             * them against the `roles` table, which is the only source that
             * cannot go stale — roles are created at runtime, so any list
             * written in code is out of date the moment somebody adds one.
             */
            'roles.*' => ['string', 'max:64'],
        ];
    }
}
