<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The class of client a session belongs to.
 *
 * ── Why this exists ─────────────────────────────────────────────────────────
 *
 * Single-session login used to mean ONE live token per account, full stop. That
 * is right for the threat it defends against — a shared password quietly used
 * by three people — and wrong for a product with both a phone app and a web
 * app, because signing in on the desktop silently signed the user out of their
 * phone, and vice versa. Every time. A person alternating between the two would
 * spend their day logging back in.
 *
 * So the rule becomes: one live session PER PLATFORM. A phone and a browser can
 * be live together; a second phone still displaces the first, and a second
 * browser still displaces the first. The password-sharing case is still caught,
 * because two people cannot both use the web app.
 *
 * ── Derived, not stored ─────────────────────────────────────────────────────
 *
 * `user_sessions.device_type` already carries `android | ios | web`, so this is
 * read off that rather than added as a column — one less migration, and no
 * possibility of the two disagreeing.
 *
 * A null or unrecognised `device_type` resolves to Mobile. That is the
 * conservative default: an old token with no device header keeps behaving
 * exactly as it did before this change, rather than quietly gaining its own
 * session slot.
 */
enum SessionPlatform: string
{
    case Mobile = 'mobile';
    case Web = 'web';

    /** The `X-Device-Type` values that mean "a browser". */
    public const WEB_DEVICE_TYPES = ['web'];

    public static function fromDeviceType(?string $deviceType): self
    {
        return in_array(mb_strtolower(trim((string) $deviceType)), self::WEB_DEVICE_TYPES, true)
            ? self::Web
            : self::Mobile;
    }

    public function label(): string
    {
        return match ($this) {
            self::Mobile => 'Phone or tablet',
            self::Web => 'Web browser',
        };
    }
}
