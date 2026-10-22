<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\AppSetting;
use Illuminate\Support\Facades\Cache;

/**
 * The language catalogue, and which of it customers may actually pick.
 *
 * The same two-list shape as `Support\Currency`: `catalogue()` is everything
 * the product is translated into (`config/languages.php`), `enabled()` is the
 * subset the operator has switched on in Admin → Settings.
 *
 * The admin panel always sees the WHOLE catalogue — it is the screen that
 * decides what is on, and you cannot tick a box that is not rendered.
 * Customers only ever see `enabled()`.
 */
final class Language
{
    /** Cache key for the parsed allow-list; cleared when the setting is saved. */
    public const CACHE_KEY = 'app:languages:enabled';

    /**
     * @return array<string, array{name: string, native: string, intl: string, dir: string}>
     */
    public static function catalogue(): array
    {
        /** @var array<string, array{name: string, native: string, intl: string, dir: string}> $all */
        $all = config('languages.catalogue', []);

        return $all;
    }

    public static function fallback(): string
    {
        return (string) config('languages.fallback', 'en');
    }

    public static function exists(?string $code): bool
    {
        return $code !== null && isset(self::catalogue()[strtolower(trim($code))]);
    }

    /**
     * The codes an operator has switched on.
     *
     * The fallback is forced back in, for the same reason as currencies: a
     * customer whose language is switched off has to land somewhere readable,
     * so there must always be one survivor. Empty means "all of them".
     *
     * Read on every API request (SetLocale), so the parsed list is cached
     * briefly. `SettingService` forgets it on save, so a change applies at once.
     *
     * @return list<string>
     */
    public static function enabled(): array
    {
        /** @var list<string> $codes */
        $codes = Cache::remember(self::CACHE_KEY, 300, static function (): array {
            $raw = trim(AppSetting::get(AppSetting::EnabledLanguages));
            $catalogue = self::catalogue();

            if ($raw === '') {
                return array_keys($catalogue);
            }

            $picked = [];

            foreach (explode(',', $raw) as $code) {
                $code = strtolower(trim($code));

                if ($code !== '' && isset($catalogue[$code])) {
                    $picked[$code] = true;
                }
            }

            $picked[self::fallback()] = true;

            return array_values(array_filter(
                array_keys($catalogue),
                static fn (string $code): bool => isset($picked[$code]),
            ));
        });

        return $codes;
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    public static function isEnabled(?string $code): bool
    {
        return $code !== null && in_array(strtolower(trim($code)), self::enabled(), true);
    }

    /**
     * The language to answer in, from whatever the caller sent.
     *
     * Accepts a bare code (`hi`), a regional tag (`hi-IN`) or a whole browser
     * preference list (`gu-IN,gu;q=0.9,en;q=0.8`) — the first entry that is
     * both translated and switched on wins. Anything else is the fallback, never
     * an error: a language preference must not be able to fail a request.
     */
    public static function resolve(?string $requested): ?string
    {
        if ($requested === null || trim($requested) === '') {
            return null;
        }

        foreach (explode(',', $requested) as $part) {
            $tag = strtolower(trim(explode(';', $part)[0]));
            $primary = explode('-', str_replace('_', '-', $tag))[0];

            if ($primary !== '' && self::isEnabled($primary)) {
                return $primary;
            }
        }

        return null;
    }

    /** BCP 47 tag for formatting, e.g. "hi-IN". */
    public static function intl(?string $code): string
    {
        $code = strtolower((string) $code);

        return self::catalogue()[$code]['intl'] ?? 'en-IN';
    }

    /**
     * The catalogue shaped for a client.
     *
     * `is_fallback` marks English: always on, so the admin screen renders its
     * box locked rather than letting somebody untick it and watch it return.
     *
     * @return list<array{code: string, name: string, native: string, enabled: bool, is_fallback: bool}>
     */
    public static function forClient(bool $onlyEnabled = true): array
    {
        $enabled = self::enabled();
        $fallback = self::fallback();
        $rows = [];

        foreach (self::catalogue() as $code => $meta) {
            $isEnabled = in_array($code, $enabled, true);

            if ($onlyEnabled && ! $isEnabled) {
                continue;
            }

            $rows[] = [
                'code' => $code,
                'name' => $meta['name'],
                'native' => $meta['native'],
                'enabled' => $isEnabled,
                'is_fallback' => $code === $fallback,
            ];
        }

        return $rows;
    }
}
