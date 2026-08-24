<?php

declare(strict_types=1);

namespace App\Exceptions\Domain;

use App\Enums\ErrorCode;

/**
 * A flush was refused.
 *
 * The `reason` is a stable machine key, not prose: the client maps it to
 * specific, actionable copy ("export the rest first", "you've added entries
 * since — export again"). A translated message cannot be switched on.
 *
 * Refusing loudly matters more here than anywhere else in the product. A flush
 * that proceeds on a bad precondition destroys a user's financial history with
 * no undo, so every one of these is a case where stopping is unambiguously
 * better than being helpful.
 */
final class FlushNotAllowedException extends DomainException
{
    public function __construct(private readonly string $reason)
    {
        parent::__construct((string) __("flush.refused.{$reason}"));
    }

    public function errorCode(): ErrorCode
    {
        return ErrorCode::FlushNotAllowed;
    }

    public function status(): int
    {
        return 422;
    }

    /**
     * @return array<string, mixed>
     */
    public function meta(): array
    {
        return ['reason' => $this->reason];
    }
}
