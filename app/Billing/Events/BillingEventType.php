<?php

declare(strict_types=1);

namespace App\Billing\Events;

/** Every fact billing records. Listeners (emails, license sync, alerts) react to these, nothing else. */
enum BillingEventType: string
{
    case RenewalUpcoming = 'subscription.renewal_upcoming';
    case InvoiceIssued = 'invoice.issued';
    case PaymentSucceeded = 'payment.succeeded';
    case PaymentFailed = 'payment.failed';
    case PaymentActionRequired = 'payment.action_required';
    case PaymentMethodExpiring = 'payment_method.expiring';
    case PaymentMethodInvalid = 'payment_method.invalid';
    case SubscriptionRenewed = 'subscription.renewed';
    case SubscriptionPastDue = 'subscription.past_due';
    case SubscriptionSuspended = 'subscription.suspended';
    case SubscriptionResumed = 'subscription.resumed';
    case CancelScheduled = 'subscription.cancel_scheduled';
    case CancelUndone = 'subscription.cancel_undone';
    case SubscriptionCancelled = 'subscription.cancelled';
    case AutoCollectEnabled = 'subscription.auto_collect_enabled';
    case AutoCollectDisabled = 'subscription.auto_collect_disabled';
    case PaymentUnknownUnresolved = 'payment.unknown_unresolved';
    case NeedsAttention = 'billing.needs_attention';
    case DunningExemptChanged = 'subscription.dunning_exempt_changed';
}
