<?php

declare(strict_types=1);

namespace App\Plugins\Payment\Dto;

/** A started payment-method setup: its reference and what the browser needs to finish it. */
final readonly class SetupSession
{
    /** @param array<string, scalar|null> $clientData */
    public function __construct(
        public string $reference,
        public array $clientData,
    ) {
    }
}
