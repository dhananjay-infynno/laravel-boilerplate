<?php

declare(strict_types=1);

namespace App\Http\Requests\Account;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A manual ordering of the caller's accounts.
 *
 * Ownership of each uuid is enforced in `AccountService::reorder`, which only
 * touches rows belonging to the caller — a foreign uuid is ignored, not moved.
 */
final class ReorderAccounts extends FormRequest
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
            'accounts' => ['required', 'array', 'min:1', 'max:100'],
            'accounts.*.uuid' => ['required', 'uuid'],
            'accounts.*.sort_order' => ['required', 'integer', 'min:0', 'max:9999'],
        ];
    }
}
