<?php

declare(strict_types=1);

namespace App\Exceptions\Domain;

use App\Enums\ErrorCode;

/**
 * A party with money outstanding cannot be deleted — the dues would vanish
 * with it. Settle up (or correct the opening balance) first.
 */
final class PartyHasBalanceException extends DomainException
{
    public function __construct(private readonly string $balance = '0.0000')
    {
        parent::__construct((string) __('errors.party_has_balance'));
    }

    public function errorCode(): ErrorCode
    {
        return ErrorCode::PartyHasBalance;
    }

    public function meta(): array
    {
        return ['current_balance' => $this->balance];
    }
}
