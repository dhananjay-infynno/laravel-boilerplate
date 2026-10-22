<?php

declare(strict_types=1);

namespace App\Http\Resources\Setting;

use App\Models\UserSetting;
use App\Support\Currency;
use App\Support\Language;
use Dedoc\Scramble\Attributes\SchemaName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The user's settings, as the app consumes them.
 *
 * ── Why this class exists ───────────────────────────────────────────────────
 *
 * `GET /settings` used to build this shape inline in SettingController, while
 * `GET /me` returned `$user->settings` — the raw model. So the two endpoints
 * answered the same question with different objects, and the difference was
 * exactly the two fields that are NOT columns on `user_settings`:
 *
 *     pin_set             derived from `users.app_pin_hash`
 *     biometric_enabled   lives on `users`
 *
 * The client mirrors whichever payload arrives last into one store slot. `/me`
 * fires on every cold start, so it landed a second after boot and REPLACED a
 * settings object containing `pin_set: true` with one that had no `pin_set` at
 * all. `useLockConfig` reads `pin_set === true && require_pin_on_open === true`,
 * so the lock silently switched itself off: the keypad appeared for a frame and
 * then the app opened straight into the ledger.
 *
 * That is the whole of "the in-app lock still isn't working". One shape, one
 * class, both endpoints — so it cannot happen again.
 *
 * @property UserSetting $resource
 */
#[SchemaName('UserSetting')]
final class UserSettingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $data = $this->resource->toArray();

        // Internal ids never leave the API. The default account is exposed by
        // uuid below instead.
        unset($data['id'], $data['user_id'], $data['default_account_id']);

        $data['default_account_uuid'] = $this->resource->default_account_id !== null
            ? $this->resource->defaultAccount?->uuid
            : null;

        $user = $this->resource->user()->first();

        /*
         * Whether a lock code EXISTS — never the hash itself.
         *
         * The client genuinely needs this: without it the app cannot tell "set
         * a PIN" from "change your PIN", and cannot decide whether
         * `require_pin_on_open` is even actionable. Sending the boolean answers
         * that; sending `app_pin_hash` would hand an attacker with a stolen
         * token something to crack offline against a 4-digit space.
         */
        $data['pin_set'] = $user !== null && filled($user->app_pin_hash);
        $data['biometric_enabled'] = (bool) ($user->biometric_enabled ?? false);

        /*
         * Currency lives on `users`, not `user_settings`.
         *
         * It was already there and already feeds new account creation, so a
         * second column on this table would be two places holding one fact —
         * and the one that drifts is whichever the next feature forgets to
         * write. It is surfaced HERE because it is a setting from the
         * customer's point of view, whatever table it sits in.
         *
         * `decimal_places` on the row beside it is a different thing entirely:
         * that is a display preference, this is a property of the money.
         */
        $code = strtoupper((string) ($user->currency_code ?? Currency::fallback()));

        $data['currency_code'] = $code;
        $data['currency_symbol'] = Currency::symbol($code);

        /*
         * What the picker may offer, resolved server-side.
         *
         * The operator's allow-list is a runtime setting, so a client holding
         * its own hardcoded list would show currencies that the API then
         * refuses — a dropdown whose options fail validation. Sending the list
         * with the settings means there is exactly one answer to "what may I
         * choose", and it arrives with the thing being chosen.
         */
        $data['available_currencies'] = Currency::forClient();

        /*
         * Language lives on `users.locale` (it drives email and push too), so
         * the unused `user_settings.language` column is overwritten here with
         * the real answer.
         *
         * The EFFECTIVE language, not the stored one: if the operator has since
         * switched the customer's language off, they get English — and the
         * client renders whatever this says, so it can never show a language
         * the server will not answer in.
         */
        $data['language'] = Language::resolve($user?->locale) ?? Language::fallback();
        $data['available_languages'] = Language::forClient();

        return $data;
    }
}
