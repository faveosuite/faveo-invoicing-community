<?php

declare(strict_types=1);

namespace App\Plugins\Payment\Dto;

/** What a gateway's recurring billing can do; the app decides behaviour from this, never from the gateway name. */
final readonly class SubscriptionCapabilities
{
    /**
     * @param  list<int>  $intervalMonths  Billing periods the gateway supports, in months.
     */
    public function __construct(
        public array $intervalMonths,
        public int $maxFirstChargeDelayDays,
        public int $minFirstChargeDelayMinutes,
        public bool $inPlacePaymentMethodChange,
        public bool $needsApprovalOnCreate,
    ) {
    }

    public function supportsInterval(int $months): bool
    {
        return in_array($months, $this->intervalMonths, true);
    }
}
