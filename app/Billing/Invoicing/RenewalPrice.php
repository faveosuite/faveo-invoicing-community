<?php

declare(strict_types=1);

namespace App\Billing\Invoicing;

/** What one renewal costs, in minor units: net (plan + renewing extras), then tax on net, then the gateway fee on the taxed total. */
final readonly class RenewalPrice
{
    /**
     * @param  array{name: string, rate: string}  $tax
     * @param  list<array{label: string, quantity: int, amount_minor: int}>  $lines
     */
    public function __construct(
        public int $netMinor,
        public int $taxMinor,
        public int $feeMinor,
        public int $totalMinor,
        public string $currency,
        public array $tax,
        public array $lines,
        public float $feePercent = 0.0,
    ) {
    }
}
