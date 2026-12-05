<?php

declare(strict_types=1);

namespace App\Plugins\Payment\Dto;

/**
 * A request to open (or reprice) a recurring subscription on a gateway. The per-cycle charge is in
 * MINOR units ({@see $amountMinor}, e.g. 4999 = 49.99 USD), the unit every gateway's API takes.
 */
final readonly class SubscriptionRequest
{
    /**
     * @param  int  $amountMinor  Per-cycle charge in minor units (gateway-native).
     * @param  int  $intervalMonths  Billing period in months.
     * @param  string|null  $paymentMethodReference  Stripe: the PaymentIntent (pi_) or PaymentMethod (pm_) that saved the card.
     * @param  array<string, scalar>  $metadata
     * @param  int|null  $firstChargeAt  When the first charge happens (unix); the customer approves now.
     * @param  string|null  $customerReference  Existing gateway customer id to reuse.
     * @param  Customer|null  $customer  Details for creating the gateway customer.
     * @param  string|null  $priceKey  Stable key for reusing a gateway price (Stripe lookup_key).
     * @param  int|null  $approvalDeadline  Unix time after which an unapproved subscription expires (Razorpay expire_by).
     */
    public function __construct(
        public int $amountMinor,
        public string $currency,
        public int $intervalMonths,
        public string $planName,
        public ?string $paymentMethodReference = null,
        public array $metadata = [],
        public ?int $firstChargeAt = null,
        public ?string $customerReference = null,
        public ?Customer $customer = null,
        public ?string $priceKey = null,
        public ?int $approvalDeadline = null,
    ) {
    }
}
