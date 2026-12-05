<?php

declare(strict_types=1);

namespace App\Plugins\Payment\Dto;

/**
 * A subscription as the gateway sees it now. {@see $status} is normalised to
 * setting_up | active | action_required | past_due | cancelled.
 */
final readonly class SubscriptionSnapshot
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $id,
        public string $status,
        public ?int $currentPeriodEnd,
        public ?string $paymentMethodLabel = null,
        public ?string $actionUrl = null,
        public ?string $latestChargeId = null,
        public ?int $latestChargeAmountMinor = null,
        public ?string $latestChargeCurrency = null,
        public ?int $latestChargePeriodEnd = null,
        public ?string $paymentMethodId = null,
        public ?string $customerReference = null,
        public ?SubscriptionApproval $approval = null,
        public array $raw = [],
    ) {
    }
}
