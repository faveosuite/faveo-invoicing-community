<?php

declare(strict_types=1);

namespace App\Enums;

/** State of one auto-renewal (design 4.2). Only AutoRenewalManager and RenewalProcessor change it. */
enum AutoRenewalStatus: string
{
    case SettingUp = 'setting_up';
    case Active = 'active';
    case ActionRequired = 'action_required';
    case PastDue = 'past_due';
    case Cancelled = 'cancelled';

    /** The gateway subscription exists and the customer approved it. */
    public function isLive(): bool
    {
        return in_array($this, [self::Active, self::ActionRequired, self::PastDue], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::SettingUp => 'Waiting for customer approval',
            self::Active => 'On',
            self::ActionRequired => 'Customer must approve a payment',
            self::PastDue => 'Payment failed, gateway retrying',
            self::Cancelled => 'Off',
        };
    }

    /** The state a gateway event type leads to, whatever the current state. */
    public static function targetOf(string $eventType): ?self
    {
        return match ($eventType) {
            'activated', 'renewed' => self::Active,
            'action_required' => self::ActionRequired,
            'payment_failed' => self::PastDue,
            'cancelled' => self::Cancelled,
            default => null,
        };
    }

    /** The state after a gateway event, or null when the transition is not allowed. */
    public static function afterEvent(?self $from, string $eventType): ?self
    {
        return match ($eventType) {
            'activated' => $from === self::SettingUp ? self::Active : null,
            'renewed' => in_array($from, [self::SettingUp, self::Active, self::ActionRequired, self::PastDue], true) ? self::Active : null,
            'action_required' => in_array($from, [self::Active, self::PastDue], true) ? self::ActionRequired : null,
            'payment_failed' => in_array($from, [self::Active, self::ActionRequired], true) ? self::PastDue : null,
            'cancelled' => $from !== null && $from !== self::Cancelled ? self::Cancelled : null,
            default => null,
        };
    }
}
