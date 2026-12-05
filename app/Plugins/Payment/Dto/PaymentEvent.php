<?php

declare(strict_types=1);

namespace App\Plugins\Payment\Dto;

/**
 * A payment webhook in gateway-neutral form. gatewayReference is the id stored
 * on payment_attempts (Stripe PaymentIntent / Checkout Session, Razorpay order).
 */
final readonly class PaymentEvent
{
    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const REFUNDED = 'refunded';

    public const DISPUTED = 'disputed';

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $type,
        public string $gatewayReference,
        public ?string $chargeId,
        public int $amountMinor,
        public string $currency,
        public array $metadata,
        public ?string $reason,
        public ?string $refundId = null,
    ) {
    }
}
