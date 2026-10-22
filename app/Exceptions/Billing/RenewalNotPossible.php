<?php

declare(strict_types=1);

namespace App\Exceptions\Billing;

use RuntimeException;

/**
 * A renewal that cannot run, for a reason a person should read.
 *
 * Not an HTTP exception: the same service runs from the console, where a 409
 * means nothing. The admin controller translates it; the command prints it.
 */
final class RenewalNotPossible extends RuntimeException
{
    public static function notAtGateway(): self
    {
        return new self(
            'This subscription was never registered with the payment gateway — it is a trial or an abandoned checkout — so there is nothing to renew from.'
        );
    }

    public static function busy(): self
    {
        return new self(
            'A renewal for this subscription is already running. Try again in a minute.'
        );
    }
}
