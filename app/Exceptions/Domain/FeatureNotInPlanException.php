<?php

declare(strict_types=1);

namespace App\Exceptions\Domain;

use App\Enums\ErrorCode;

/**
 * The customer's plan does not include this feature. 402, so the clients open
 * the paywall rather than showing an error they cannot act on.
 */
final class FeatureNotInPlanException extends DomainException
{
    public function __construct(private readonly string $feature)
    {
        parent::__construct((string) __('errors.feature_not_in_plan'));
    }

    public function errorCode(): ErrorCode
    {
        return ErrorCode::FeatureNotInPlan;
    }

    public function meta(): array
    {
        return ['feature' => $this->feature];
    }
}
