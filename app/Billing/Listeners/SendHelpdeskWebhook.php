<?php

declare(strict_types=1);

namespace App\Billing\Listeners;

use App\Billing\Events\BillingEvent;
use App\Billing\Events\BillingEventType;
use App\Model\Order\Invoice;
use App\Model\Payment\PaymentAttempt;
use App\Model\Product\Subscription;
use App\Services\Webhooks\HelpdeskWebhooks;

/**
 * Tells connected helpdesks what billing did on its own: a renewal, a failed renewal charge, the end of a
 * subscription, auto-renewal turned off. What staff do from the helpdesk itself is sent by HelpdeskActionController.
 */
class SendHelpdeskWebhook
{
    public function __construct(private readonly HelpdeskWebhooks $webhooks)
    {
    }

    public function handle(BillingEvent $event): void
    {
        $reason = (string) ($event->payload['reason'] ?? '');

        if ($event->type === BillingEventType::PaymentFailed) {
            $invoice = Invoice::find($event->subject_id);
            if ($invoice instanceof Invoice) {
                $this->webhooks->paymentFailed($invoice, Subscription::find($invoice->subscription_id), (string) PaymentAttempt::whereKey($event->payload['attempt_id'] ?? 0)->value('gateway'), $reason);
            }

            return;
        }

        $sub = Subscription::find($event->subject_id);
        if (! $sub instanceof Subscription) {
            return;
        }

        match (true) {
            $event->type === BillingEventType::SubscriptionRenewed => $this->webhooks->subscriptionRenewed($sub),
            $event->type === BillingEventType::SubscriptionCancelled => $reason === 'non_payment'
                ? $this->webhooks->subscriptionCancelled($sub, 'gateway', 'payment_failed')
                : $this->webhooks->subscriptionCancelled($sub, 'client'),
            $event->type === BillingEventType::AutoCollectDisabled && in_array($reason, ['admin', 'customer'], true) => $this->webhooks
                ->subscriptionCancelled($sub, $reason === 'admin' ? 'admin' : 'client', 'auto_renewal_off'),
            default => null,
        };
    }
}
