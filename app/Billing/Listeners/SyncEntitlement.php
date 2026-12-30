<?php

declare(strict_types=1);

namespace App\Billing\Listeners;

use App\Billing\Collections\BillingSettings;
use App\Billing\Events\BillingEvent;
use App\Billing\Events\BillingEventType;
use App\License\Models\License;
use App\Model\Order\Order;
use App\Model\Product\Subscription;
use App\Services\SubscriptionRenewalService;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Keeps what the customer can use in step with billing. A renewal moves the license dates to
 * the new period end (plus grace, so the license never lapses while a payment is retried);
 * suspension switches a cloud license off and resuming switches it back on; self-hosted
 * licenses simply run to their dates.
 */
class SyncEntitlement
{
    public function __construct(private readonly SubscriptionRenewalService $dates, private readonly BillingSettings $settings)
    {
    }

    public function handle(BillingEvent $event): void
    {
        $sub = Subscription::find($event->subject_id);
        if (! $sub instanceof Subscription) {
            return;
        }

        match ($event->type) {
            BillingEventType::SubscriptionRenewed => $this->dates->setPeriodEnd(
                $sub, CarbonImmutable::parse((string) $event->payload['period_end'])->endOfDay(), $this->settings->graceDays()),
            BillingEventType::SubscriptionSuspended => $this->isCloud($sub) ? $this->setLicenseStatus($sub, 0) : null,
            BillingEventType::SubscriptionResumed => $this->isCloud($sub) ? $this->setLicenseStatus($sub, 1) : null,
            BillingEventType::SubscriptionCancelled => $this->dates->syncLicense($sub, strict: true),
            default => null,
        };
    }

    protected function isCloud(Subscription $sub): bool
    {
        return Order::find($sub->order_id)?->kind() === 'cloud';
    }

    /** The license's saved() hook tells the cloud (license.suspended / license.unsuspended). */
    protected function setLicenseStatus(Subscription $sub, int $status): void
    {
        $number = Order::whereKey($sub->order_id)->value('number');
        $license = $number !== null ? License::where('license_order_number', $number)->first() : null;
        if (! $license instanceof License) {
            throw new RuntimeException("Order {$number} has no license to ".($status === 1 ? 'switch on' : 'suspend').'.'); // tried again, then an admin is told
        }
        $license->update(['license_status' => $status]);
    }
}
