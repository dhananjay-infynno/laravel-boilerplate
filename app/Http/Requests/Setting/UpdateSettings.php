<?php

declare(strict_types=1);

namespace App\Http\Requests\Setting;

use App\Models\Account;
use App\Rules\EnabledCurrency;
use App\Rules\EnabledLanguage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class UpdateSettings extends FormRequest
{
    private ?int $resolvedDefaultAccountId = null;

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
            'decimal_places' => ['sometimes', 'integer', 'between:0,4'],
            /*
             * Validated against what the OPERATOR has enabled, not the whole
             * catalogue. A picker that only offers five currencies but an API
             * that accepts thirteen is an allow-list in name only — the rule
             * has to live where the write happens.
             */
            'currency_code' => ['sometimes', 'string', 'size:3', new EnabledCurrency],
            'theme' => ['sometimes', 'in:light,dark,system'],
            'theme_color' => ['sometimes', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            /*
             * The app/web/email language. Only what the operator offers — the
             * picker shows `available_languages`, and the rule has to live
             * where the write happens or the allow-list is decoration.
             */
            'language' => ['sometimes', 'string', 'max:5', new EnabledLanguage],
            'show_print_option' => ['sometimes', 'boolean'],
            'allow_external_transfers' => ['sometimes', 'boolean'],
            'require_pin_on_open' => ['sometimes', 'boolean'],
            'pin_timeout_minutes' => ['sometimes', 'integer', 'between:0,1440'],
            /*
             * Lives on `users`, not `user_settings`, but belongs in this request
             * because it is one of the lock toggles the security screen shows.
             * The controller routes it to the right table.
             */
            'biometric_enabled' => ['sometimes', 'boolean'],
            'date_format' => ['sometimes', 'string', 'max:20'],
            'notify_email' => ['sometimes', 'boolean'],
            'notify_push' => ['sometimes', 'boolean'],
            'notify_external_transfer' => ['sometimes', 'boolean'],
            'notify_payment' => ['sometimes', 'boolean'],
            // Clients send the uuid; internal ids never cross the API.
            'default_account_uuid' => ['sometimes', 'nullable', 'uuid'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->has('default_account_uuid') || $this->input('default_account_uuid') === null) {
                return;
            }

            // Scoped to the caller. Accepting an arbitrary id would be an IDOR
            // that silently points someone's default at another user's account.
            $id = Account::query()
                ->ownedBy((int) $this->user()->id)
                ->where('uuid', $this->input('default_account_uuid'))
                ->value('id');

            if ($id === null) {
                $validator->errors()->add('default_account_uuid', (string) __('validation.exists', ['attribute' => 'default account']));

                return;
            }

            $this->resolvedDefaultAccountId = (int) $id;
        });
    }

    /**
     * The payload to persist, with the uuid swapped for its id.
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        /*
         * `biometric_enabled`, `currency_code` and `language` are excluded here
         * and applied
         * to the USER by the controller — both are columns on `users`, not on
         * `user_settings`, so passing either to `$settings->update()` would
         * silently do nothing. Silently, because mass assignment drops unknown
         * keys rather than complaining: the request would return 200 with the
         * old value, which is the worst possible shape for a settings bug.
         */
        $data = $this->safe()->except([
            'default_account_uuid',
            'biometric_enabled',
            'currency_code',
            'language',
        ]);

        if ($this->has('default_account_uuid')) {
            // An explicit null clears the default; an absent key leaves it be.
            $data['default_account_id'] = $this->input('default_account_uuid') === null
                ? null
                : $this->resolvedDefaultAccountId;
        }

        return $data;
    }
}
