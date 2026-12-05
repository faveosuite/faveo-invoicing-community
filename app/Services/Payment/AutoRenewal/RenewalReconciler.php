<?php

declare(strict_types=1);

namespace App\Services\Payment\AutoRenewal;

use App\Enums\AutoRenewalStatus;
use App\Model\Common\StatusSetting;
use App\Model\Order\Order;
use App\Model\Payment\AutoRenewal;
use App\Model\Payment\AutoRenewalEvent;
use App\Plugins\Payment\Dto\RenewalEvent;
use App\Plugins\Payment\Dto\SubscriptionSnapshot;
use App\Services\Payment\SubscriptionService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Hourly safety net for missed webhooks (design 6): asks the gateway how each stale subscription is doing
 * and feeds the difference to the processor. Never charges.
 */
class RenewalReconciler
{
    private const STATUSES = ['setting_up', 'active', 'action_required', 'past_due', 'cancelled'];

    public function __construct(
        private readonly SubscriptionService $gateways,
        private readonly RenewalProcessor $processor,
        private readonly AutoRenewalManager $manager,
        private readonly AutoRenewalNotifier $notifier,
    ) {
    }

    /** @return array<string, int> */
    public function run(): array
    {
        $counts = ['checked' => 0, 'events' => 0, 'cancelled' => 0, 'errors' => 0, 'alerts' => 0, 'created' => 0];

        foreach ($this->dueForCreation() as $row) {
            try {
                $this->manager->createDeferredSubscription($row);
                $counts['created']++;
            } catch (Throwable $e) {
                $counts['errors']++;
                Log::warning('Deferred auto-renewal subscription failed', ['row' => $row->id, 'error' => $e->getMessage()]);
            }
        }

        foreach ($this->unconfirmedCardSetups() as $row) {
            try {
                $this->manager->finishCardSetup($row, (string) $row->gateway_payment_method_id);
                $counts['events']++;
            } catch (Throwable) {
                // Not finished by the customer yet: tried again next hour, and given up with the other expired setups.
            }
        }

        foreach ($this->dueForCheck() as $row) {
            $this->check($row, $counts);
        }

        foreach ($this->expired() as [$row, $reason]) {
            // An unapproved replacement: the auto-renewal it would replace is still on, so the customer lost nothing.
            $replaced = $row->replaces_id !== null ? AutoRenewal::find($row->replaces_id) : null;
            $this->manager->cancel($row, $reason, notify: ! ($replaced?->status?->isLive() ?? false));
            $counts['cancelled']++;
        }

        // Once a day, first run after 02:00.
        if (now()->hour >= 2 && Cache::add('auto-renewals:daily:'.now()->toDateString(), true, now()->addDays(2))) {
            $this->daily($counts);
        }

        return $counts;
    }

    /** @param array<string, int> $counts */
    private function daily(array &$counts): void
    {
        // Plan price, tax and agent changes all reach the next charge this way (design 7.6).
        AutoRenewal::live()->get()
            ->each(function (AutoRenewal $row) use (&$counts): void {
                try {
                    $this->manager->reprice($row);
                } catch (Throwable $e) {
                    $counts['errors']++;
                    Log::warning('Auto-renewal reprice failed', ['row' => $row->id, 'error' => $e->getMessage()]);
                }
            });

        // A plan change whose replacement was never approved: the old order is closed, so its subscription must stop.
        AutoRenewal::where('status', 'cancelled')->where('cancel_reason', 'setup_expired')
            ->whereNotNull('replaces_id')->where('cancelled_at', '>=', now()->subDays(7))->get()
            ->each(function (AutoRenewal $replacement) use (&$counts): void {
                $old = AutoRenewal::find($replacement->replaces_id);
                if ($old instanceof AutoRenewal && $old->status?->isLive()
                    && strcasecmp((string) Order::where('id', $old->order_id)->value('order_status'), 'Terminated') === 0) {
                    $this->manager->cancel($old, 'order_closed');
                    $counts['cancelled']++;
                }
            });
    }

    /**
     * Gateway facts the row has not seen yet, oldest first: a newer paid charge, then a status change.
     *
     * @return list<RenewalEvent>
     */
    public static function eventsFromSnapshot(AutoRenewal $row, SubscriptionSnapshot $s): array
    {
        $events = [];
        $known = $row->status?->value;
        $rowEnd = $row->current_period_end?->getTimestamp() ?? 0;

        if ($s->latestChargeId !== null && $s->latestChargePeriodEnd !== null && $s->latestChargePeriodEnd > $rowEnd) {
            $events[] = new RenewalEvent(RenewalEvent::RENEWED, $s->id, $s->latestChargeId, $s->latestChargeAmountMinor,
                $s->latestChargeCurrency, $s->latestChargePeriodEnd, paymentMethodLabel: $s->paymentMethodLabel, occurredAt: time());
            $known = AutoRenewalStatus::Active->value;
        }

        if ($s->status !== $known) {
            $type = match ($s->status) {
                'active' => $known === AutoRenewalStatus::SettingUp->value ? RenewalEvent::ACTIVATED : null,
                'action_required' => RenewalEvent::ACTION_REQUIRED,
                'past_due' => RenewalEvent::PAYMENT_FAILED,
                'cancelled' => RenewalEvent::CANCELLED,
                default => null,
            };
            if ($type !== null) {
                $events[] = new RenewalEvent($type, $s->id, periodEnd: $s->currentPeriodEnd, actionUrl: $s->actionUrl,
                    paymentMethodLabel: $s->paymentMethodLabel, reason: $type === RenewalEvent::PAYMENT_FAILED ? 'Found by the hourly check' : null, occurredAt: time());
            }
        }

        return $events;
    }

    /** @param array<string, int> $counts */
    private function check(AutoRenewal $row, array &$counts): void
    {
        $counts['checked']++;
        $gateway = (string) $row->gateway;

        try {
            $snapshot = $this->gateways->fetchSubscription(ucfirst($gateway), (string) $row->gateway_subscription_id);
        } catch (Throwable $e) {
            $counts['errors']++;
            Log::warning('Auto-renewal check failed', ['row' => $row->id, 'error' => $e->getMessage()]);

            return;
        }

        if (! in_array($snapshot->status, self::STATUSES, true)) {
            $counts['alerts']++;
            AutoRenewalEvent::firstOrCreate(['gateway' => $gateway, 'charge_key' => 'reconciler:unknown:'.$row->id.':'.$snapshot->status], [
                'auto_renewal_id' => $row->id, 'type' => 'alert', 'reason' => 'Gateway reported an unknown state: '.$snapshot->status, 'source' => 'reconciler', 'created_at' => now(),
            ]);
            $this->notifier->admin($row, 'Auto-renewal in an unknown state', "The gateway reported \"{$snapshot->status}\".");

            return;
        }

        foreach (self::eventsFromSnapshot($row, $snapshot) as $event) {
            if (in_array($this->processor->apply($gateway, $event, 'reconciler'), ['applied', 'recorded', 'refused'], true)) {
                $counts['events']++;
            }
            $row->refresh();
        }

        $row->touch(); // checked: not again for a day unless its charge date passes
    }

    /** @return \Illuminate\Support\Collection<int, AutoRenewal> */
    private function dueForCheck(): \Illuminate\Support\Collection
    {
        return AutoRenewal::whereNotNull('gateway_subscription_id')
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->whereIn('status', ['active', 'action_required', 'past_due'])
                    ->where(fn ($q) => $q->where('updated_at', '<', now()->subDay())->orWhere('current_period_end', '<=', now()->subHours(3))))
                ->orWhere(fn ($q) => $q->where('status', 'setting_up')->where('updated_at', '<', now()->subMinutes(10))))
            ->orderBy('id')
            ->get()
            ->toBase();
    }

    /** @return \Illuminate\Support\Collection<int, AutoRenewal> long-plan card setups the browser never confirmed */
    private function unconfirmedCardSetups(): \Illuminate\Support\Collection
    {
        return AutoRenewal::where('status', AutoRenewalStatus::SettingUp->value)
            ->whereNull('gateway_subscription_id')->whereNotNull('gateway_payment_method_id')
            ->where('updated_at', '<', now()->subMinutes(10))
            ->orderBy('id')->get()->toBase();
    }

    /** @return \Illuminate\Support\Collection<int, AutoRenewal> long-plan rows whose first charge the gateway can now schedule */
    private function dueForCreation(): \Illuminate\Support\Collection
    {
        return AutoRenewal::where('status', AutoRenewalStatus::Active->value)
            ->whereNull('gateway_subscription_id')->whereNotNull('gateway_payment_method_id')
            ->get()
            ->filter(fn (AutoRenewal $row): bool => (bool) $row->current_period_end?->lessThan(now()->addDays($this->gateways->capabilities(ucfirst((string) $row->gateway))->maxFirstChargeDelayDays - 1)))
            ->values()
            ->toBase();
    }

    /** @return array<int, array{AutoRenewal, string}> v2 rows to give up on, with the reason */
    private function expired(): array
    {
        $graceStart = now()->subDays(StatusSetting::autoRenewalGraceDays());
        $approvalStart = now()->subDays(StatusSetting::autoRenewalApprovalDays());

        return AutoRenewal::query()
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('status', 'setting_up')->where('created_at', '<', $approvalStart))
                ->orWhere(fn ($q) => $q->whereIn('status', ['action_required', 'past_due'])->where('current_period_end', '<', $graceStart)))
            ->get()
            ->map(fn (AutoRenewal $row): array => [$row, $row->status === AutoRenewalStatus::SettingUp ? 'setup_expired' : 'gateway_gave_up'])
            ->values()
            ->all();
    }
}
