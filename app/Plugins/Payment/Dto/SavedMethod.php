<?php

declare(strict_types=1);

namespace App\Plugins\Payment\Dto;

use Carbon\CarbonImmutable;

/** A payment method the gateway keeps for us: only references and display details, never card data. */
final readonly class SavedMethod
{
    public function __construct(
        public string $customerRef,
        public string $methodRef,
        public string $type,
        public ?string $brand = null,
        public ?string $last4 = null,
        public ?int $expMonth = null,
        public ?int $expYear = null,
        public ?string $mandateRef = null,
        public ?int $mandateMaxMinor = null,
        public ?string $mandateCurrency = null,
        public ?string $mandateStatus = null,
        public ?CarbonImmutable $mandateExpiresAt = null,
        public bool $offSessionCapable = true,
        /** Same value whenever the same card (or UPI id) is saved again, at this gateway. */
        public ?string $fingerprint = null,
    ) {
    }
}
