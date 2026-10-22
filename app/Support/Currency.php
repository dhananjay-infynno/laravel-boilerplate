<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\AppSetting;

/**
 * The currency catalogue, and which of it customers may actually pick.
 *
 * ── Two different lists, deliberately ───────────────────────────────────────
 *
 * `catalogue()` is everything the application knows how to render — a constant,
 * from `config/currencies.php`. `enabled()` is the subset an operator has
 * switched on, and it is what every customer-facing picker must use.
 *
 * Keeping them apart is what lets an operator run an India-only product without
 * a deploy, and turn on AED the week they open in Dubai — also without one.
 *
 * ── Nothing here converts ───────────────────────────────────────────────────
 *
 * There is no exchange rate in this file and there should never be one. An
 * account's currency is a label on a book, not a unit the ledger does maths in:
 * balances are summed within one account, and a total across accounts in
 * different currencies is refused rather than converted. A rate would turn a
 * cashbook into an FX product, with the reconciliation problems that implies.
 */
final class Currency
{
    /**
     * Every currency the app knows, keyed by ISO 4217 code.
     *
     * @return array<string, array{name: string, symbol: string, decimals: int, grouping: string}>
     */
    public static function catalogue(): array
    {
        /** @var array<string, array{name: string, symbol: string, decimals: int, grouping: string}> $all */
        $all = config('currencies.catalogue', []);

        return $all;
    }

    public static function fallback(): string
    {
        return (string) config('currencies.fallback', 'INR');
    }

    public static function exists(?string $code): bool
    {
        return $code !== null && isset(self::catalogue()[strtoupper($code)]);
    }

    /**
     * The codes an operator has switched on.
     *
     * ── The fallback is forced back in ──────────────────────────────────────
     *
     * Accounts already carry a `currency_code`. If the last enabled currency
     * were turned off, every existing account would point at something no
     * picker offers and no symbol resolves — so the screen would render a bare
     * code next to somebody's balance. Guaranteeing one survivor means the
     * setting can never produce that state, however it is edited.
     *
     * An empty or unparseable setting means "all of them", which is the right
     * reading of a value nobody has configured yet: a fresh install should
     * behave normally.
     *
     * @return list<string>
     */
    public static function enabled(): array
    {
        $raw = trim(AppSetting::get(AppSetting::EnabledCurrencies));
        $catalogue = self::catalogue();

        if ($raw === '') {
            return array_keys($catalogue);
        }

        $codes = [];

        foreach (explode(',', $raw) as $code) {
            $code = strtoupper(trim($code));

            if ($code !== '' && isset($catalogue[$code])) {
                $codes[$code] = true;
            }
        }

        $codes[strtoupper(self::fallback())] = true;

        /*
         * Re-ordered to match the catalogue rather than the stored string, so
         * the picker reads the same way regardless of what order somebody typed
         * the codes in.
         */
        return array_values(array_filter(
            array_keys($catalogue),
            static fn (string $code): bool => isset($codes[$code]),
        ));
    }

    public static function isEnabled(?string $code): bool
    {
        return $code !== null && in_array(strtoupper($code), self::enabled(), true);
    }

    /** Falls back to the code itself, so an unknown currency degrades to "XYZ 100" rather than blank. */
    public static function symbol(?string $code): string
    {
        $code = strtoupper((string) $code);

        return self::catalogue()[$code]['symbol'] ?? $code;
    }

    /**
     * The catalogue shaped for a client, with the enabled flag resolved once.
     *
     * Sent whole to the admin screen (which needs to see what is off in order
     * to turn it on) and filtered to the enabled ones for customers.
     *
     * @return list<array{code: string, name: string, symbol: string, decimals: int, grouping: string, enabled: bool}>
     */
    public static function forClient(bool $onlyEnabled = true): array
    {
        $enabled = self::enabled();
        $rows = [];

        foreach (self::catalogue() as $code => $meta) {
            $isEnabled = in_array($code, $enabled, true);

            if ($onlyEnabled && ! $isEnabled) {
                continue;
            }

            $rows[] = [
                'code' => $code,
                'name' => $meta['name'],
                'symbol' => $meta['symbol'],
                'decimals' => $meta['decimals'],
                'grouping' => $meta['grouping'],
                'enabled' => $isEnabled,
                /*
                 * The one nobody can turn off. The admin screen renders its
                 * checkbox disabled rather than letting somebody click it and
                 * watch it come back on.
                 */
                'is_fallback' => $code === strtoupper(self::fallback()),
            ];
        }

        return $rows;
    }
}
