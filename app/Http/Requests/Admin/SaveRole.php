<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\Permission;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Create a role, or replace what it can do.
 *
 * `name` is only read on create — `AdminRoleController::update` passes just the
 * permissions. Renaming a role is deliberately not offered: role names are
 * referenced by `assignRole()` calls and by `PROTECTED_ROLES`, and a rename
 * that silently breaks registration is not worth the convenience.
 */
final class SaveRole extends FormRequest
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
            'name' => [
                $this->isMethod('POST') ? 'required' : 'sometimes',
                'string',
                'max:64',
                /*
                 * Lowercase, hyphenated. Spatie matches role names as exact
                 * strings, so "Billing" and "billing" are two different roles
                 * and one of them will not do what its creator expects.
                 */
                'regex:/^[a-z][a-z0-9-]*$/',
            ],

            'permissions' => ['present', 'array'],

            /*
             * Validated against the ENUM, not the permissions table.
             *
             * The table is what Spatie reads, but the enum is what the code
             * checks. Accepting a row that exists in the database but has no
             * matching case would store a permission nothing ever consults —
             * a role that looks like it grants something and does not.
             */
            'permissions.*' => ['string', Rule::in(Permission::values())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.regex' => 'Use lowercase letters, numbers and hyphens — for example "billing-support".',
        ];
    }
}
