<?php

declare(strict_types=1);

namespace App\Exceptions\Domain;

use App\Enums\ErrorCode;

/**
 * New sign-ups are switched off in the admin panel.
 *
 * Affects registration only. Everybody who already has an account carries on
 * exactly as before — this is a closed door, not a shut-down.
 */
final class RegistrationClosedException extends DomainException
{
    public function __construct()
    {
        parent::__construct(
            'We are not accepting new sign-ups at the moment. Please try again later.'
        );
    }

    public function errorCode(): ErrorCode
    {
        return ErrorCode::RegistrationClosed;
    }
}
