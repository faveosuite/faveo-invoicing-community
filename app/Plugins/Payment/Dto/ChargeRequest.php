<?php

declare(strict_types=1);

namespace App\Plugins\Payment\Dto;

/** A charge on a saved payment method, without the customer present. */
final readonly class ChargeRequest
{
    /** @param array<string, scalar> $metadata */
    public function __construct(
        public string $idempotencyKey,
        public string $customerRef,
        public string $methodRef,
        public int $amountMinor,
        public string $currency,
        public string $description,
        public array $metadata = [],
        public ?string $mandateRef = null,
    ) {
    }
}
