<?php

declare(strict_types=1);

namespace App\Http\Requests\Setting;

use App\Enums\AppSetting;
use App\Rules\CurrencyCodeList;
use App\Rules\LanguageCodeList;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Updating global settings.
 *
 * ── This used to validate nothing at all ────────────────────────────────────
 *
 * The previous version built its rules by looping `config('site.setting_keys')`,
 * a key that does not exist in `config/site.php`. So the loop ran zero times,
 * the rule set was empty, and `$request->validated()` returned an empty array —
 * which the service then dutifully iterated over, saving nothing. Submitting
 * the form appeared to work and changed nothing, every time.
 *
 * Rules now come from `App\Enums\AppSetting`, which is also what the seeder and
 * the admin screen read. One list, so the three cannot disagree.
 *
 * ── Partial updates are allowed ─────────────────────────────────────────────
 *
 * `sometimes` rather than `required`: the screen submits only what changed, and
 * requiring every key would mean a caller that wants to flip one switch has to
 * send the announcement text back untouched — which is how an announcement gets
 * silently reverted by somebody editing a different field.
 */
class Request extends FormRequest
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
        $rules = [];

        foreach (AppSetting::cases() as $setting) {
            $rules[$setting->value] = match ($setting->type()) {
                /*
                 * Accepted as a boolean and stored as "1"/"0" — see
                 * `prepareForValidation`. `boolean` passes true/false/1/0/"1"/"0",
                 * which covers every shape a JSON client sends.
                 */
                'boolean' => ['sometimes', 'boolean'],
                'email' => ['sometimes', 'email', 'max:190'],
                // Nullable: clearing the announcement is how you turn it off,
                // and an empty string must not be rejected as missing.
                'text' => ['sometimes', 'nullable', 'string', 'max:500'],
                /*
                 * A comma-separated list of catalogue codes.
                 *
                 * Nullable and allowed to be empty, because empty means "all of
                 * them" — see `Support\Currency::enabled()`. Unticking every
                 * box must therefore be possible; it reads as "no restriction",
                 * not as "no currencies", and the fallback is forced back in
                 * regardless so the picker can never end up empty.
                 */
                'currencies' => ['sometimes', 'nullable', 'string', 'max:190', new CurrencyCodeList],
                // Same contract as currencies: empty means every language.
                'languages' => ['sometimes', 'nullable', 'string', 'max:190', new LanguageCodeList],
                default => ['sometimes', 'string', 'max:190'],
            };
        }

        return $rules;
    }

    /**
     * Normalise booleans before validation.
     *
     * The column is a string, so `false` would be cast to `""` on the way in
     * and read back as falsy-but-not-"0" — which `filter_var` handles, but
     * which makes the stored data ambiguous when somebody looks at the table.
     * Storing "1" and "0" keeps it legible.
     */
    protected function prepareForValidation(): void
    {
        $normalised = [];

        foreach (AppSetting::cases() as $setting) {
            if ($setting->type() !== 'boolean' || ! $this->has($setting->value)) {
                continue;
            }

            $normalised[$setting->value] = filter_var(
                $this->input($setting->value),
                FILTER_VALIDATE_BOOLEAN,
            ) ? '1' : '0';
        }

        if ($normalised !== []) {
            $this->merge($normalised);
        }
    }
}
