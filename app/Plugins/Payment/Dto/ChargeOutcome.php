<?php

declare(strict_types=1);

namespace App\Plugins\Payment\Dto;

/** What a merchant-initiated charge came to. Billing reacts to each one differently. */
enum ChargeOutcome: string
{
    case Succeeded = 'succeeded';
    /** Accepted; the result comes later (webhook or fetch). */
    case Pending = 'pending';
    /** The customer must approve it (3-D Secure, amount above the mandate or approval limit). */
    case RequiresAction = 'requires_action';
    case Declined = 'declined';
    /** Never reached the gateway, so it is safe to try again soon. */
    case TechnicalError = 'technical_error';
    /** No answer (timeout): it may or may not have charged. Never retried, only looked up. */
    case Unknown = 'unknown';

    public function isFinal(): bool
    {
        return $this === self::Succeeded || $this === self::Declined;
    }

    /** While an attempt has this outcome, no new charge may start for the same invoice. */
    public function blocksNewCharge(): bool
    {
        return in_array($this, [self::Pending, self::RequiresAction, self::Unknown], true);
    }
}
