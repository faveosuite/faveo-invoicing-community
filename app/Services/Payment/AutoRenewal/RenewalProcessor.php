<?php

declare(strict_types=1);

namespace App\Services\Payment\AutoRenewal;

use App\Enums\AutoRenewalStatus;
use App\Model\Common\StatusSetting;
use App\Model\Order\Invoice;
use App\Model\Payment\AutoRenewal;
use App\Model\Payment\AutoRenewalEvent;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Dto\RenewalEvent;
use App\Plugins\Payment\Support\Money;
use App\Services\Payment\PostPaymentService;
use App\Services\Payment\SubscriptionService;
use App\Services\SubscriptionRenewalService;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Applies gateway facts to an auto-renewal (design 4.8): each fact once, in one transaction,
 * only through the allowed transitions. With the gateway still on the legacy engine it only records.
 */
class RenewalProcessor
{
    /** @var list<Closure(): void> */
    private array $afterCommit = [];

    public function __construct(
        private readonly RenewalInvoiceFactory $invoices,
        private readonly PostPaymentService $payments,
        private readonly SubscriptionRenewalService $dates,
        private readonly AutoRenewalNotifier $notifier,
        private readonly SubscriptionService $gateways,
    ) {
    }

    /** Returns applied, duplicate, same_state, refused or no_row. */
    public function apply(string $gateway, RenewalEvent $event, string $source, ?string $eventId = null): string
    {
        $gateway = strtolower($gateway);
        $chargeKey = $event->chargeKey ?? ($eventId !== null ? 'evt:'.$eventId : "{$source}:{$event->type}:{$event->gatewaySubscriptionId}:{$event->periodEnd}");
        $this->afterCommit = [];

        $result = DB::transaction(fn (): string => $this->applyLocked($gateway, $event, $source, $chargeKey));
        $this->runAfterCommit($event->gatewaySubscriptionId);

        return $result;
    }

    /** Emails, gateway calls and license sync: after the commit, and never able to undo it. */
    private function runAfterCommit(string $subscriptionId): void
    {
        foreach ($this->afterCommit as $task) {
            try {
                $task();
            } catch (Throwable $e) {
                Log::error('Auto-renewal follow-up failed', ['subscription' => $subscriptionId, 'error' => $e->getMessage()]);
            }
        }
        $this->afterCommit = [];
    }

    private function applyLocked(string $gateway, RenewalEvent $event, string $source, string $chargeKey): string
    {
        $row = AutoRenewal::where('gateway', $gateway)->where('gateway_subscription_id', $event->gatewaySubscriptionId)->lockForUpdate()->first();
        if (! $row instanceof AutoRenewal) {
            $this->later(fn () => $this->notifier->admin(null, 'Auto-renewal event for an unknown subscription',
                "{$event->type} for {$gateway} subscription {$event->gatewaySubscriptionId}, which no order has."));

            return 'no_row';
        }

        try {
            AutoRenewalEvent::create([
                'auto_renewal_id' => $row->id, 'gateway' => $gateway, 'type' => $event->type, 'charge_key' => $chargeKey,
                'amount_minor' => $event->amountMinor, 'currency' => $event->currency,
                'period_end' => $event->periodEnd !== null ? Date::createFromTimestamp($event->periodEnd) : null,
                'reason' => $event->reason !== null ? mb_substr($event->reason, 0, 255) : null, 'source' => $source, 'created_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return 'duplicate';
        }
        $row->last_event_at = now();

        $from = $row->status;
        $to = AutoRenewalStatus::afterEvent($from, $event->type);

        if ($to === null) {
            if ($event->type === RenewalEvent::RENEWED && $from === AutoRenewalStatus::Cancelled) {
                $this->fulfil($row, $event, $gateway, $chargeKey, $source, licenseGrace: false);
                $row->save();
                $this->later(fn () => $this->notifier->admin($row, 'A cancelled auto-renewal was charged',
                    "Charge {$chargeKey} was applied to the order. Refund it from the gateway dashboard if the customer did not want it."));

                return 'applied';
            }

            // "Active" on a live row: a failed payment recovering, and the charge event (renewed) does the work.
            if ($from !== null && ($from === AutoRenewalStatus::targetOf($event->type) || ($event->type === RenewalEvent::ACTIVATED && $from->isLive()))) {
                $row->save();

                return 'same_state';
            }

            $reason = "Gateway event \"{$event->type}\" is not allowed while the auto-renewal is ".($from->value ?? 'unknown').'.';
            $this->alert($row, $gateway, $chargeKey, $source, $reason);
            $row->save();
            $this->later(fn () => $this->notifier->admin($row, 'Auto-renewal event refused', $reason));

            return 'refused';
        }

        $invoice = $event->type === RenewalEvent::RENEWED
            ? $this->fulfil($row, $event, $gateway, $chargeKey, $source, licenseGrace: true)
            : null;

        $row->status = $to;
        // Only a charge or the first activation moves the paid-up date; a failure carries the gateway's next period end.
        $movesPeriod = $event->type === RenewalEvent::RENEWED
            || ($event->type === RenewalEvent::ACTIVATED && $from === AutoRenewalStatus::SettingUp);
        // A charge arriving late (an older period) records the payment but never moves the paid-up date back.
        $stale = $event->type === RenewalEvent::RENEWED && $event->periodEnd !== null
            && $row->current_period_end !== null && $event->periodEnd < $row->current_period_end->getTimestamp();
        if ($movesPeriod && $event->periodEnd !== null && ! $stale) {
            $row->current_period_end = Date::createFromTimestamp($event->periodEnd);
        }
        if ($event->paymentMethodLabel !== null) {
            $row->payment_method_label = $event->paymentMethodLabel;
        }
        $row->action_url = $to === AutoRenewalStatus::ActionRequired ? $event->actionUrl : null;
        $row->status_reason = $to === AutoRenewalStatus::Active ? null : $event->reason;

        if ($to === AutoRenewalStatus::Cancelled) {
            $row->cancel_reason ??= 'gateway_gave_up';
            $row->cancelled_at = now();
            $sub = Subscription::where('order_id', $row->order_id)->first();
            $sub && $this->later(fn () => $this->dates->syncLicense($sub));
        }

        if ($to === AutoRenewalStatus::Active && $from === AutoRenewalStatus::SettingUp && $row->replaces_id !== null) {
            $this->retireReplaced($row);
        }

        $row->save();
        $row->mirrorToSubscription();

        if ($to !== $from) {
            $this->later(fn () => $this->notifier->stateChanged($row, $from));
        }
        if ($invoice !== null) {
            $this->later(fn () => $this->notifier->renewed($row, $invoice));
        }

        return 'applied';
    }

    /** A paid renewal: invoice from the quote, payment with the charge key, dates from the gateway period. */
    private function fulfil(AutoRenewal $row, RenewalEvent $event, string $gateway, string $chargeKey, string $source, bool $licenseGrace): Invoice
    {
        $invoice = $this->invoices->create($row, $event);
        $this->payments->recordPayment($invoice, $gateway, $chargeKey);

        $sub = Subscription::where('order_id', $row->order_id)->first();
        // A charge for an older period (arriving after a newer one) keeps the later paid-through dates.
        $later = $sub instanceof Subscription && $sub->ends_at !== null && $event->periodEnd !== null
            && Date::parse($sub->ends_at)->getTimestamp() > $event->periodEnd;
        if ($sub instanceof Subscription && $event->periodEnd !== null && ! $later) {
            $this->dates->setPeriodEnd($sub, Date::createFromTimestamp($event->periodEnd), $licenseGrace ? StatusSetting::autoRenewalGraceDays() : null);
        }

        $expected = $row->quote !== null ? RenewalQuote::fromArray($row->quote) : null;
        if ($expected !== null && $event->amountMinor !== null && $event->amountMinor !== $expected->totalMinor()) {
            $charged = currencyFormat(Money::fromMinor($event->amountMinor, (string) $event->currency), (string) $event->currency);
            $reason = "Charged {$charged}, expected ".currencyFormat($expected->total, $expected->currency).'. The invoice shows the charged amount.';
            $this->alert($row, $gateway, $chargeKey, $source, $reason);
            $this->later(fn () => $this->notifier->admin($row, 'Auto-renewal charged a different amount', $reason));
        }

        return $invoice;
    }

    /** The approved replacement takes over: the old row is closed first (one live row per order), its subscription after commit. */
    private function retireReplaced(AutoRenewal $row): void
    {
        $old = AutoRenewal::whereKey($row->replaces_id)->lockForUpdate()->first();
        if (! $old instanceof AutoRenewal || $old->status === AutoRenewalStatus::Cancelled) {
            return;
        }

        $old->update(['status' => AutoRenewalStatus::Cancelled, 'cancel_reason' => 'replaced', 'cancelled_at' => now()]);
        if ($old->order_id !== $row->order_id) {
            $old->mirrorToSubscription(); // plan change: the old order stops showing auto-renewal
        }
        $gateway = (string) $old->gateway;
        $subscriptionId = (string) $old->gateway_subscription_id;
        if ($subscriptionId === '') {
            return;
        }

        $this->later(function () use ($old, $gateway, $subscriptionId): void {
            try {
                $this->gateways->cancelSubscription(ucfirst($gateway), $subscriptionId);
            } catch (Throwable $e) {
                $this->notifier->admin($old, 'Old auto-renewal could not be cancelled at the gateway',
                    "Subscription {$subscriptionId} was replaced but cancelling it failed: {$e->getMessage()}. Cancel it in the {$gateway} dashboard so it does not charge again.");
            }
        });
    }

    private function alert(AutoRenewal $row, string $gateway, string $chargeKey, string $source, string $reason): void
    {
        AutoRenewalEvent::firstOrCreate(['gateway' => $gateway, 'charge_key' => 'alert:'.$chargeKey], [
            'auto_renewal_id' => $row->id, 'type' => 'alert', 'reason' => mb_substr($reason, 0, 255), 'source' => $source, 'created_at' => now(),
        ]);
    }

    private function later(Closure $task): void
    {
        $this->afterCommit[] = $task;
    }
}
