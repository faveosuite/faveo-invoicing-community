<?php

declare(strict_types=1);

namespace App\Plugins\Payment\Dto;

/** A gateway's news about a saved payment method (from a webhook). */
final readonly class MethodEvent
{
    public const string INVALIDATED = 'invalidated';

    public const string UPDATED = 'updated';

    public const string CONFIRMED = 'confirmed';

    public function __construct(
        public string $type,
        public string $methodRef,
        public ?string $reason = null,
    ) {
    }
}
