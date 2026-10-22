<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentStatus: string
{
    case Created = 'created';
    case Authorized = 'authorized';
    case Captured = 'captured';
    case Failed = 'failed';
    case Refunded = 'refunded';
    case PartiallyRefunded = 'partially_refunded';

    public function label(): string
    {
        return match ($this) {
            self::Created => (string) __('billing.payment_status.created'),
            self::Authorized => (string) __('billing.payment_status.authorized'),
            self::Captured => (string) __('billing.payment_status.captured'),
            self::Failed => (string) __('billing.payment_status.failed'),
            self::Refunded => (string) __('billing.payment_status.refunded'),
            self::PartiallyRefunded => (string) __('billing.payment_status.partially_refunded'),
        };
    }

    /** Money actually reached the merchant account. */
    public function isSettled(): bool
    {
        return match ($this) {
            self::Captured, self::PartiallyRefunded => true,
            self::Created, self::Authorized, self::Failed, self::Refunded => false,
        };
    }

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
