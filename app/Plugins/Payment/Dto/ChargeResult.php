<?php

declare(strict_types=1);

namespace App\Plugins\Payment\Dto;

/** A gateway's answer to a charge, in one shape for every gateway. */
final readonly class ChargeResult
{
    /** declineCode: our keys or permissions at the gateway are wrong. */
    public const string GATEWAY_SETUP = 'gateway_setup';

    /** declineCode: the gateway refused what we asked, and it is not about the customer's card. */
    public const string BAD_REQUEST = 'gateway_bad_request';

    /** declineCode of an Unknown answer: the gateway was searched and has no such charge. */
    public const string NOT_FOUND = 'not_found';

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
