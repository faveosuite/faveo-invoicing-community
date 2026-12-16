<?php

declare(strict_types=1);

namespace App\Plugins\Payment\Dto;

/** A gateway's answer to a charge, in one shape for every gateway. */
final readonly class ChargeResult
{
    /** @param array<string, mixed> $raw */
    public function __construct(
        public ChargeOutcome $outcome,
        public ?string $gatewayRef,
        public ?string $declineCode = null,
        public bool $hardDecline = false,
        public ?string $actionUrl = null,
        public ?int $amountMinor = null,
        public ?string $currency = null,
        public ?string $reason = null,
        public array $raw = [],
    ) {
    }
}
