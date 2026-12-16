<?php

declare(strict_types=1);

namespace App\Billing\Invoicing;

use Carbon\CarbonImmutable;

/** The next renewal as it would be invoiced now: period, due date and price. Nothing is saved. */
final readonly class RenewalPreview
{
    public function __construct(
        public CarbonImmutable $periodStart,
        public CarbonImmutable $periodEnd,
        public CarbonImmutable $dueDate,
        public RenewalPrice $price,
        public ?string $gateway,
    ) {
    }
}
