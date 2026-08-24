<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Date normalisation and the app's display formats.
 *
 * ── Why this exists ─────────────────────────────────────────────────────────
 *
 * The models used to cast timestamps as `'timestamp'`, which returns an epoch
 * INT on read. Half a dozen call sites independently coped with that by writing
 * `CarbonImmutable::createFromTimestamp((int) $value)` — and every one of them
 * broke the moment the casts were corrected to `immutable_datetime`, because
 * `(int)` on a Carbon object is meaningless.
 *
 * Normalising in ONE place means the next cast change is a one-line edit rather
 * than a hunt through the codebase for the ones that were missed.
 *
 * ── The display formats ─────────────────────────────────────────────────────
 *
 * `d-m-Y` and `H:i:s`, matching the mobile app exactly. Dates that read
 * differently on an emailed receipt and in the app are a support ticket: in a
 * market that writes 24-08-2026, an invoice showing 08-24-2026 looks like the
 * wrong invoice.
 */
final class Dates
{
    public const DATE = 'd-m-Y';

    public const TIME = 'H:i:s';

    public const DATE_TIME = 'd-m-Y H:i:s';

    /**
     * Anything date-shaped into a CarbonImmutable, or null.
     *
     * Accepts a Carbon, an epoch int, a numeric string, or a parseable date
     * string. Returns null rather than throwing on junk — a malformed stored
     * date should render as blank, not take down the request that read it.
     */
    public static function toMoment(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value);
        }

        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return CarbonImmutable::createFromTimestamp((int) $value);
        }

        try {
            return CarbonImmutable::parse((string) $value);
        } catch (\Throwable) {
            return null;
        }
    }

    /** `24-08-2026`, or an empty string. */
    public static function date(mixed $value): string
    {
        return self::toMoment($value)?->format(self::DATE) ?? '';
    }

    /** `15:49:23`, or an empty string. */
    public static function time(mixed $value): string
    {
        return self::toMoment($value)?->format(self::TIME) ?? '';
    }

    /** `24-08-2026 15:49:23`, or an empty string. */
    public static function dateTime(mixed $value): string
    {
        return self::toMoment($value)?->format(self::DATE_TIME) ?? '';
    }

    /**
     * Whole days from now until `$value`. Negative if it has passed.
     *
     * Used by the dunning and trial copy, where "3 days left" must never read
     * as "2.7 days" or as a negative number the user has to interpret.
     */
    public static function daysUntil(mixed $value, ?CarbonImmutable $now = null): int
    {
        $moment = self::toMoment($value);

        if ($moment === null) {
            return 0;
        }

        return (int) ($now ?? CarbonImmutable::now())->startOfDay()->diffInDays($moment->startOfDay(), false);
    }

    public static function isFuture(mixed $value, ?CarbonImmutable $now = null): bool
    {
        $moment = self::toMoment($value);

        return $moment !== null && $moment->greaterThan($now ?? CarbonImmutable::now());
    }
}
