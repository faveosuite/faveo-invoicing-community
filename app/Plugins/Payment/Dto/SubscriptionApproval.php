<?php

declare(strict_types=1);

namespace App\Plugins\Payment\Dto;

/**
 * What the customer must do once to approve a subscription or a new payment method.
 * {@see $type}: stripe_setup_intent | razorpay_subscription. {@see $url}: a hosted link usable in an email, if any.
 */
final readonly class SubscriptionApproval
{
    /**
     * @param  array<string, scalar|null>  $clientConfig  What the browser needs to show the approval.
     */
    public function __construct(
        public string $type,
        public string $reference,
        public array $clientConfig,
        public ?string $url = null,
    ) {
    }
}
