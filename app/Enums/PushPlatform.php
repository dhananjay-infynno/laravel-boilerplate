<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a push token came from.
 *
 * Stored per token because the three behave differently at send time — Android
 * and web take a `notification` block directly, iOS needs APNs headers relayed
 * through FCM — and because Settings should be able to say "Chrome on Windows"
 * rather than "a device".
 */
enum PushPlatform: string
{
    case Android = 'android';
    case Ios = 'ios';
    case Web = 'web';

    public static function fromDeviceType(?string $deviceType): self
    {
        return match (mb_strtolower(trim((string) $deviceType))) {
            'ios' => self::Ios,
            'web' => self::Web,
            default => self::Android,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Android => 'Android',
            self::Ios => 'iPhone or iPad',
            self::Web => 'Web browser',
        };
    }

    /**
     * Does delivery need something we may not have configured yet?
     *
     * iOS pushes are relayed by FCM to Apple, which requires an APNs auth key
     * (.p8) uploaded to the Firebase project. That key comes from an Apple
     * Developer account, NOT from Google Cloud — so an otherwise complete
     * Firebase setup still drops every iOS notification silently. Logging that
     * distinctly is the difference between a five-minute fix and a day of
     * wondering why the phone is quiet.
     */
    public function needsApns(): bool
    {
        return $this === self::Ios;
    }
}
