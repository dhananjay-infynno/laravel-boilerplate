<?php

declare(strict_types=1);

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Renew / continue / pay. The plan is optional: without one, the customer's
 * own plan is used — "Renew Pro" is one tap, as it should be.
 */
final class RenewSubscription extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'plan_code' => [
                'sometimes',
                'nullable',
                'string',
                Rule::exists('plans', 'code')->where('is_active', true),
            ],
        ];
    }
}
