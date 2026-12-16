<?php

declare(strict_types=1);

namespace App\Plugins\Payment\Dto;

/** A charge made by a gateway subscription from before the billing engine (it keeps renewing until it is cancelled). */
final readonly class LegacySubscriptionCharge
{
    public function __construct(
        public string $subscriptionId,
        public string $chargeRef,
        public int $amountMinor,
        public string $currency,
    ) {
    }
}
