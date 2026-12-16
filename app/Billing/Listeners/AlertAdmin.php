<?php

declare(strict_types=1);

namespace App\Billing\Listeners;

use App\Billing\Events\BillingEvent;
use App\Billing\Events\BillingEventType;
use App\Model\Order\Invoice;
use App\Model\Product\Subscription;
use App\Services\Notifier;

/** Tells the admins about billing facts that need a person: a charge nobody can confirm, a run that keeps failing. */
class AlertAdmin
{
    public function handle(BillingEvent $event): void
    {
        $heading = match ($event->type) {
            BillingEventType::PaymentUnknownUnresolved => 'A renewal charge could not be confirmed',
            BillingEventType::NeedsAttention => 'A subscription needs attention in billing',
            default => null,
        };
        if ($heading === null) {
            return;
        }
        $context = match ($event->subject_type) {
            (new Invoice)->getMorphClass() => 'Invoice '.Invoice::whereKey($event->subject_id)->value('number'),
            (new Subscription)->getMorphClass() => 'Subscription '.$event->subject_id.' (order id '.Subscription::whereKey($event->subject_id)->value('order_id').')',
            default => $event->subject_type.' '.$event->subject_id,
        };
        $details = collect($event->payload)->filter(fn ($v): bool => is_scalar($v))->map(fn ($v, $k): string => $k.': '.$v)->implode(', ');

        $this->send(['heading' => $heading, 'message' => '<p>'.e($context.'. '.$details).'</p>']);
    }

    /** @param array<string, string> $data */
    protected function send(array $data): void
    {
        Notifier::send('admin_payment_alert', null, $data, ['category' => 'payment-failed']);
    }
}
