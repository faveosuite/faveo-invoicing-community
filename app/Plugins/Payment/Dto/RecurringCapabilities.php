<?php

declare(strict_types=1);

namespace App\Plugins\Payment\Dto;

/** What a gateway's merchant-initiated charges can do. */
final readonly class RecurringCapabilities
{
    /**
     * @param  list<string>  $currencies
     * @param  list<string>  $methodTypes
     */
    public function __construct(
        public array $currencies,
        public array $methodTypes,
        public bool $asyncCharges,
        /** Hours between starting a charge and the money moving (pre-debit notice, bank files). */
        public int $chargeLeadHours,
        /** Above this amount every charge needs the customer's approval (India: ₹15,000). */
        public ?int $approvalLimitMinor,
        public ?string $approvalLimitCurrency,
        /** How long an approval link stays valid. */
        public int $actionExpiryHours,
    ) {
    }
}
