<?php

declare(strict_types=1);

namespace App\Plugins\Payment\Dto;

/** A saved payment method, e.g. "Visa ending 4242". */
final readonly class PaymentMethodInfo
{
    public function __construct(
        public string $id,
        public ?string $label,
        public ?string $customerReference,
    ) {
    }
}
