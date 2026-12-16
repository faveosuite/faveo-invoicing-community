<?php

declare(strict_types=1);

namespace App\Billing\Subscriptions;

/** Where a subscription stands with its payments. */
enum BillingStatus: string
{
    case Active = 'active';
    /** A renewal is unpaid but still within grace: service continues, retries and reminders run. */
    case PastDue = 'past_due';
    /** Unpaid past grace: cloud is suspended, self-hosted stops getting updates. Paying resumes it. */
    case Suspended = 'suspended';
    /** Ended at the customer's request (cancel at period end). */
    case Cancelled = 'cancelled';
    /** Ended for non-payment, or long past its end. */
    case Expired = 'expired';
}
