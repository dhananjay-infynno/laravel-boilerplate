<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Global settings an operator can change without a deploy.
 *
 * ── Why a catalogue, and not just rows in a table ───────────────────────────
 *
 * The same reasoning as `Permission`: a setting exists because code reads it.
 * A row with no reader is a dial that does nothing, and a reader with no row
 * is a crash — which is exactly what this feature was.
 *
 * The admin screen had a permission (`settings.view` / `settings.update`), a
 * route, a controller and a service, and did nothing at all:
 *
 *   - `SettingRequest::rules()` loops `config('site.setting_keys')`, which is
 *     not defined. So the rule set was empty, `validated()` returned `[]`, and
 *     the update endpoint silently saved nothing.
 *   - The `settings` table has no seeder, so it was empty; and
 *     `SettingService::update` did `$settings[$key]->update(...)` on a
 *     collection keyed by rows that did not exist — a fatal "call to a member
 *     function update() on null" the first time anybody submitted a key.
 *
 * So the whole path was unreachable in two different ways at once.
 *
 * ── Adding one ──────────────────────────────────────────────────────────────
 *
 * Add a case, run `db:seed --class=SettingSeeder`, and READ IT SOMEWHERE. A
 * setting nobody reads is worse than no setting: an operator turns it off,
 * nothing changes, and they stop trusting the screen.
 */
enum AppSetting: string
{
    case SupportEmail = 'support_email';

    /**
     * Shown to every signed-in user. Empty means no banner.
     *
     * The one setting that earns its place on day one — planned downtime, a
     * payment-gateway outage, "we know invoices are late". Without it the only
     * way to tell everybody something is a deploy.
     */
    case Announcement = 'announcement';

    /** Close signups without a deploy — abuse, a pricing change, a bad launch. */
    case RegistrationOpen = 'registration_open';

    /**
     * The global kill switch for user-to-user transfers.
     *
     * Money moving between accounts is the feature most likely to need
     * stopping in a hurry, and the slowest thing to stop if it needs a
     * release. Per-user opt-out already exists in `user_settings`; this is the
     * one that covers everybody at once.
     */
    case ExternalTransfersEnabled = 'external_transfers_enabled';

    /**
     * Which currencies customers may choose from.
     *
     * A comma-separated list of ISO codes, resolved through `Support\Currency`.
     * The catalogue in `config/currencies.php` is what the app can RENDER; this
     * is what it OFFERS — so an operator can run India-only today and switch on
     * AED the week they open in Dubai, without a deploy.
     *
     * Empty means all of them, which is the right reading of a value nobody has
     * configured: a fresh install should behave normally rather than showing an
     * empty picker.
     *
     * Turning one off never touches an account that already uses it. Existing
     * books keep their currency and keep rendering — the setting governs the
     * picker, not the data.
     */
    case EnabledCurrencies = 'enabled_currencies';

    /**
     * Which languages customers may choose from.
     *
     * Same shape as currencies: comma-separated codes from
     * `config/languages.php`, resolved through `Support\Language`. The admin
     * screen always lists the whole catalogue; customers only see what is on.
     *
     * Turning a language off moves anyone using it to English on their next
     * request — their saved preference is kept, so turning it back on returns
     * them to it.
     */
    case EnabledLanguages = 'enabled_languages';

    public function label(): string
    {
        return match ($this) {
            self::SupportEmail => 'Support email',
            self::Announcement => 'Announcement banner',
            self::RegistrationOpen => 'Registration open',
            self::ExternalTransfersEnabled => 'User-to-user transfers enabled',
            self::EnabledCurrencies => 'Currencies on offer',
            self::EnabledLanguages => 'Languages on offer',
        };
    }

    public function help(): string
    {
        return match ($this) {
            self::SupportEmail => 'Shown to customers as the address to contact.',
            self::Announcement => 'Shown to every signed-in user. Leave empty for no banner.',
            self::RegistrationOpen => 'When off, new sign-ups are refused. Existing accounts are unaffected.',
            self::ExternalTransfersEnabled => 'When off, nobody can send money to another FinTrack user. Pending transfers are unaffected.',
            self::EnabledCurrencies => 'Which currencies customers can choose. Accounts already using a currency keep it even if you turn it off.',
            self::EnabledLanguages => 'Which languages customers can switch the app, web and emails to. English is always on. Customers using a language you turn off see English until it is back.',
        };
    }

    /** Drives both validation and which control the admin screen renders. */
    public function type(): string
    {
        return match ($this) {
            self::RegistrationOpen, self::ExternalTransfersEnabled => 'boolean',
            self::Announcement => 'text',
            self::SupportEmail => 'email',
            // Its own control: a row of checkboxes over the catalogue, not a
            // text box somebody has to type comma-separated ISO codes into.
            self::EnabledCurrencies => 'currencies',
            self::EnabledLanguages => 'languages',
        };
    }

    /** Seeded when the row does not exist, and the fallback when it is missing. */
    public function default(): string
    {
        return match ($this) {
            self::SupportEmail => 'support@fintrack.app',
            self::Announcement => '',
            // Both default ON: a fresh install should behave normally, and a
            // missing row must never silently disable a working feature.
            self::RegistrationOpen, self::ExternalTransfersEnabled => '1',
            /*
             * Empty means "all of them" — see `Support\Currency::enabled()`.
             *
             * Not a hardcoded 'INR': a missing row would then silently narrow
             * the product to one country, which is the same class of mistake as
             * a missing row disabling transfers.
             */
            self::EnabledCurrencies => '',
            // Empty = every translated language. See `Support\Language::enabled()`.
            self::EnabledLanguages => '',
        };
    }

    /**
     * Readable without signing in?
     *
     * Only the support address. An announcement can name a customer or an
     * incident, and the two switches describe the state of the business —
     * neither belongs on a public endpoint.
     */
    public function isPublic(): bool
    {
        return $this === self::SupportEmail;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * Read one, with the default when the row is missing or the table is empty.
     *
     * Never throws and never returns null — a caller deciding whether a feature
     * is on must not have to handle "I do not know".
     */
    public static function get(self $setting): string
    {
        /** @var \App\Models\Setting|null $row */
        $row = \App\Models\Setting::query()->where('key', $setting->value)->first();

        return $row?->value ?? $setting->default();
    }

    public static function enabled(self $setting): bool
    {
        return filter_var(self::get($setting), FILTER_VALIDATE_BOOLEAN);
    }
}
