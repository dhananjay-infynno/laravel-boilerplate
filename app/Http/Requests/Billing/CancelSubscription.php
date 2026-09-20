<?php

declare(strict_types=1);

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;

final class CancelSubscription extends FormRequest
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
             * `at_period_end` IS DELIBERATELY NOT HERE.
             *
             * Cancellation always takes effect at the end of the current
             * period. There is no client-supplied alternative, because there is
             * no version of "the customer paid for this month and we cut them
             * off on the 3rd" that is defensible — it is taking money for time
             * not given, and it is what chargebacks are made of.
             *
             * Anything sent under that key is now ignored rather than obeyed.
             * Support ending a subscription early is a Razorpay dashboard
             * action, not an endpoint the app can reach.
             */
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
