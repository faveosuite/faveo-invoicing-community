<?php

declare(strict_types=1);

namespace App\Plugins\Payment\Dto;

/**
 * A gateway fact about a recurring subscription, normalised across gateways.
 * Timestamps are unix seconds. {@see $chargeKey} identifies a charge (Stripe invoice id,
 * Razorpay payment id) and is null for events that carry no money.
 */
final readonly class RenewalEvent
{
    public const ACTIVATED = 'activated';

    public const RENEWED = 'renewed';

    public const ACTION_REQUIRED = 'action_required';

    public const PAYMENT_FAILED = 'payment_failed';

    public const CANCELLED = 'cancelled';

    public function __construct(
        public string $type,
        public string $gatewaySubscriptionId,
        public ?string $chargeKey = null,
        public ?int $amountMinor = null,
        public ?string $currency = null,
        public ?int $periodEnd = null,
        public ?string $actionUrl = null,
        public ?string $paymentMethodLabel = null,
        public ?string $reason = null,
        public ?int $occurredAt = null,
    ) {
    }
}
