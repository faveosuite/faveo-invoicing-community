<?php

declare(strict_types=1);

namespace App\Services\Payment\AutoRenewal;

use Carbon\CarbonImmutable;

/** Whether an order may turn on auto-renewal with a gateway, and if not, the reason shown to the customer. */
final readonly class Eligibility
{
    public function __construct(
        public bool $allowed,
        public ?string $reason,
        public ?int $intervalMonths = null,
        public ?RenewalQuote $quote = null,
        public ?CarbonImmutable $firstChargeAt = null,
    ) {
    }

    public static function deny(string $reason): self
    {
        return new self(false, $reason);
    }
}
