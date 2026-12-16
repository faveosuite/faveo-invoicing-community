<?php

declare(strict_types=1);

namespace App\Plugins\Payment\Dto;

/** How a payment method is saved: currency, mandate limit and interval where the gateway needs them. */
final readonly class SetupOptions
{
    /** @param array<string, scalar> $metadata */
    public function __construct(
        public string $currency,
        public ?int $maxAmountMinor,
        public ?int $intervalMonths,
        public string $returnUrl,
        public array $metadata = [],
    ) {
    }
}
