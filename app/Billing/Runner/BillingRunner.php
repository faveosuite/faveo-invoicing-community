<?php

declare(strict_types=1);

namespace App\Billing\Runner;

use App\Billing\Collections\BillingSettings;
use App\Billing\Collections\DunningEvaluator;
use App\Billing\Events\BillingEvent;
use App\Billing\Events\BillingEventType;
use App\Billing\Events\Recorder;
use App\Billing\Invoicing\RenewalInvoiceGenerator;
use App\Billing\Payments\Collector;
use App\Billing\Payments\NothingToCollect;
use App\Billing\Payments\PaymentMethod;
use App\Billing\Subscriptions\BillingStatus;
use App\Billing\Subscriptions\SubscriptionActions;
use App\Model\Common\StatusSetting;
use App\Model\Order\Invoice;
use App\Model\Payment\PaymentAttempt;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Contracts\RecurringPaymentGateway;
use App\Plugins\Payment\Support\Money;
use App\Services\Payment\PaymentService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One pass of the billing calendar. Every step picks what is due on or before today and not yet
 * done, so a missed run catches up and a repeated one does nothing new. Each subscription is
 * handled on its own: one that fails is flagged for an admin and the rest carry on.
 */
class BillingRunner
{
    private const string PAY_PAGE = 'my-invoice/';

    private RunReport $report;

    public function __construct(
        private readonly BillingSettings $settings,
        private readonly RenewalInvoiceGenerator $invoices,
        private readonly Collector $collector,
        private readonly SubscriptionActions $actions,
        private readonly DunningEvaluator $dunning,
        private readonly PaymentService $payments,
        private readonly Recorder $events,
    ) {
        $this->report = new RunReport;
    }

    public function run(CarbonImmutable $today): RunReport
    {
        $this->report = new RunReport;
        $today = $today->startOfDay();

        $this->reminders($today);
        $this->expiringMethods($today);
        $this->issueInvoices($today);
        $this->charge();
        $this->retry();
        $this->finishCancels($today);
        $this->evaluateDunning($today);

        return $this->report;
    }

    private function reminders(CarbonImmutable $today): void
    {
        $this->renewing()->where('current_period_end', '<=', $today->addDays($this->settings->reminderDays())->toDateString())
            ->where('current_period_end', '>=', $today->toDateString())
            ->each(fn (Subscription $sub) => $this->safely($sub, function () use ($sub, $today): void {
                $periodEnd = (string) $sub->current_period_end?->toDateString();
                $remindOn = CarbonImmutable::parse($periodEnd)->subDays($this->settings->reminderDays());
                if (($sub->created_at !== null && CarbonImmutable::parse($sub->created_at)->startOfDay()->gt($remindOn)) || $today->lt($remindOn)
                    || $this->recorded(BillingEventType::RenewalUpcoming, $sub, 'period_end', $periodEnd)) {
                    return;
                }
                $preview = $this->invoices->preview($sub);
                $auto = $sub->chargesAutomatically();
                $method = $auto ? $this->chargeableMethod($sub) : null;
                $this->events->record(BillingEventType::RenewalUpcoming, $sub, ['period_end' => $periodEnd, 'due_date' => $preview->dueDate->toDateString(),
                    'total_minor' => $preview->price->totalMinor, 'currency' => $preview->price->currency, 'auto' => $auto,
                    'payment_method' => $method?->label(),
                    'needs_customer' => $method !== null ? $this->needsCustomer($method, $preview->price->totalMinor, $preview->price->currency) : null]);
                $this->report->add('reminders');
            }));
    }

    private function expiringMethods(CarbonImmutable $today): void
    {
        $this->renewing()->where('collection', 'auto')->whereNotNull('payment_method_id')
            ->where('current_period_end', '<=', $today->addDays($this->settings->reminderDays())->toDateString())
            ->each(fn (Subscription $sub) => $this->safely($sub, function () use ($sub): void {
                $method = $sub->paymentMethod();
                $due = $sub->current_period_end?->addDay();
                $periodEnd = (string) $sub->current_period_end?->toDateString();
                if ($method === null || ! $sub->chargesAutomatically() || $due === null || ($until = $method->usableUntil()) === null || ! $until->lt($due)
                    || $this->recorded(BillingEventType::PaymentMethodExpiring, $method, 'period_end', $periodEnd)) {
                    return;
                }
                $this->events->record(BillingEventType::PaymentMethodExpiring, $method, ['period_end' => $periodEnd, 'subscription_id' => $sub->id,
                    'label' => $method->label(), 'expires' => $until->toDateString(), 'user_id' => $method->user_id]);
                $this->report->add('expiring_methods');
            }));
    }

    private function issueInvoices(CarbonImmutable $today): void
    {
        // The widest lead time any gateway needs; each subscription then checks its own.
        $this->renewing()->where('current_period_end', '<', $today->addDays($this->maxLeadDays())->toDateString())
            ->each(fn (Subscription $sub) => $this->safely($sub, function () use ($sub, $today): void {
                $due = $sub->current_period_end?->addDay();
                if ($due === null || $due->subDays(max($this->leadDays($sub), 1))->gt($today)) {
                    return;
                }
                $invoice = $this->invoices->createFor($sub);
                if ($invoice->wasRecentlyCreated) {
                    $this->report->add('invoices');
                }
            }));
    }

    private function charge(): void
    {
        $open = Invoice::where('billing_reason', 'renewal')->whereIn('status', ['pending', 'partially paid'])->whereNotNull('subscription_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_attempts')->whereColumn('payment_attempts.payable_id', 'invoices.id')
                ->where('payment_attempts.payable_type', Invoice::class)->whereNotNull('payment_attempts.trigger'))
            ->get();
        foreach ($open as $invoice) {
            $sub = Subscription::find($invoice->subscription_id);
            $dueDate = $invoice->due_date;
            if (! $sub instanceof Subscription || $sub->collection !== 'auto' || $dueDate === null) {
                continue;
            }
            $this->safely($sub, fn () => $this->chargeInvoice($sub, $invoice, $dueDate));
        }
    }

    /** The first charge of one renewal invoice, or why it can't be taken automatically. */
    private function chargeInvoice(Subscription $sub, Invoice $invoice, CarbonImmutable $dueDate): void
    {
        $method = $this->chargeableMethod($sub);
        if ($sub->autoCollectionPaused() || ($method !== null && ! StatusSetting::autoRenewalEnabledFor($method->gateway))) {
            $this->payLinkWhilePaused($sub, $invoice);

            return;
        }
        $leadHours = $method !== null ? $this->leadHours($method->gateway) : 0;
        if ($dueDate->subHours($leadHours)->isFuture()) {
            return;
        }
        $total = Money::toMinor($invoice->outstanding(), (string) $invoice->currency);
        if ($method instanceof PaymentMethod && ($reason = $this->needsCustomer($method, $total, (string) $invoice->currency)) !== null) {
            if (! $this->recorded(BillingEventType::PaymentActionRequired, $invoice, 'reason', $reason)) {
                $this->events->record(BillingEventType::PaymentActionRequired, $invoice, ['reason' => $reason, 'subscription_id' => $sub->id,
                    'action_url' => url(self::PAY_PAGE.$invoice->id), 'payment_method' => $method->label()]);
            }

            return;
        }
        if (! $method instanceof PaymentMethod || ! $method->isUsableFor((string) $invoice->currency, $total)) {
            if (! $this->recorded(BillingEventType::PaymentFailed, $invoice, 'reason', 'no_usable_method')) {
                $this->events->record(BillingEventType::PaymentFailed, $invoice, ['reason' => 'no_usable_method', 'subscription_id' => $sub->id,
                    'pay_url' => url(self::PAY_PAGE.$invoice->id)]);
            }

            return;
        }
        try {
            $this->collector->collect($invoice, $method, 'auto');
            $this->report->add('charges');
        } catch (NothingToCollect) {
            // paid or cancelled since it was picked: nothing is owed any more
        }
    }

    private function retry(): void
    {
        $due = PaymentAttempt::whereNotNull('trigger')->where('status', PaymentAttempt::FAILED)->where('next_retry_at', '<=', now())->get();
        foreach ($due as $attempt) {
            $invoice = Invoice::find($attempt->payable_id);
            $sub = $invoice?->subscription_id !== null ? Subscription::find($invoice->subscription_id) : null;
            if (! $invoice instanceof Invoice || ! $sub instanceof Subscription || $sub->collection !== 'auto'
                || ! in_array($sub->billing_status, [BillingStatus::Active, BillingStatus::PastDue, BillingStatus::Suspended], true)) {
                $attempt->update(['next_retry_at' => null]); // no longer possible

                continue;
            }
            $this->safely($sub, fn () => $this->retryInvoice($sub, $invoice, $attempt));
        }
    }

    private function retryInvoice(Subscription $sub, Invoice $invoice, PaymentAttempt $attempt): void
    {
        $method = $this->chargeableMethod($sub);
        if ($sub->autoCollectionPaused() || ($method !== null && ! StatusSetting::autoRenewalEnabledFor($method->gateway))) {
            $this->payLinkWhilePaused($sub, $invoice); // the retry waits until an admin switches charging on again

            return;
        }
        $attempt->update(['next_retry_at' => null]); // this retry is being used now
        if ($method instanceof PaymentMethod && $this->needsCustomer($method, Money::toMinor($invoice->outstanding(), (string) $invoice->currency), (string) $invoice->currency) === null
            && $method->isUsableFor((string) $invoice->currency, Money::toMinor($invoice->outstanding(), (string) $invoice->currency))) {
            try {
                $this->collector->collect($invoice, $method, 'retry');
                $this->report->add('retries');
            } catch (NothingToCollect) {
                // paid or cancelled since it was picked: nothing is owed any more
            }
        }
    }

    private function finishCancels(CarbonImmutable $today): void
    {
        Subscription::whereNotNull('cancel_at')->where('cancel_at', '<', $today->toDateString())
            ->whereIn('billing_status', [BillingStatus::Active->value, BillingStatus::PastDue->value, BillingStatus::Suspended->value])
            ->eachById(fn (Subscription $sub) => $this->safely($sub, function () use ($sub): void {
                $this->actions->finaliseCancel($sub);
                $this->report->add('cancels');
            }));
    }

    private function evaluateDunning(CarbonImmutable $today): void
    {
        $withUnpaid = Invoice::where('billing_reason', 'renewal')->whereIn('status', ['pending', 'partially paid'])->whereNotNull('subscription_id')->select('subscription_id');
        Subscription::where(fn ($q) => $q->whereIn('id', $withUnpaid)->orWhereIn('billing_status', [BillingStatus::PastDue->value, BillingStatus::Suspended->value]))
            ->eachById(fn (Subscription $sub) => $this->safely($sub, function () use ($sub, $today): void {
                $before = $sub->billing_status;
                if ($this->dunning->evaluate($sub, $today) !== $before) {
                    $this->report->add('dunning');
                }
            }));
    }

    /** @return \Illuminate\Database\Eloquent\Builder<Subscription> live subscriptions the engine renews, not ending at period end */
    private function renewing(): \Illuminate\Database\Eloquent\Builder
    {
        return Subscription::whereNotNull('current_period_end')
            ->whereNull('legacy_gateway_subscription_id') // still renewed by its old gateway subscription until that is cancelled
            ->whereIn('billing_status', [BillingStatus::Active->value, BillingStatus::PastDue->value])
            ->where(fn ($q) => $q->whereNull('cancel_at')->orWhereColumn('cancel_at', '>', 'current_period_end'))
            ->where('subscriptions.is_deleted', 0) // its cloud site was deleted
            ->whereHas('user')
            ->whereHas('order', fn ($q) => $q->where('order_status', '!=', 'Terminated'));
    }

    /**
     * The method to charge: the subscription's own while it can be charged, else the customer's
     * current default (a card added after the old one stopped working), which becomes the subscription's.
     */
    private function chargeableMethod(Subscription $sub): ?PaymentMethod
    {
        $method = $sub->paymentMethod();
        if ($method instanceof PaymentMethod && $method->status === PaymentMethod::ACTIVE) {
            return $method;
        }
        $default = PaymentMethod::where('user_id', $sub->user_id)->where('status', PaymentMethod::ACTIVE)->where('is_default', true)->first();
        if ($default instanceof PaymentMethod) {
            $sub->update(['payment_method_id' => $default->id]);
        }

        return $default ?? $method;
    }

    /**
     * Why this charge needs the customer instead of being taken automatically, or null: above the
     * mandate's maximum, or above the amount the bank approves without the customer (India: ₹15,000).
     */
    private function needsCustomer(PaymentMethod $method, int $amountMinor, string $currency): ?string
    {
        if ($method->mandate_max_minor !== null && $amountMinor > $method->mandate_max_minor) {
            return 'above_mandate_max';
        }
        $driver = $this->payments->manager()->has($method->gateway) ? $this->payments->manager()->gateway($method->gateway) : null;
        $caps = $driver instanceof RecurringPaymentGateway ? $driver->recurringCapabilities() : null;

        return $caps?->approvalLimitMinor !== null && strtoupper($currency) === strtoupper((string) $caps->approvalLimitCurrency)
            && $amountMinor > $caps->approvalLimitMinor ? 'approval_limit' : null;
    }

    /**
     * Auto-renewal is paused by an admin switch: the customer pays this one by link. Told once, and only when the
     * invoice went out as an automatic one (one issued while paused already carried the pay link).
     */
    private function payLinkWhilePaused(Subscription $sub, Invoice $invoice): void
    {
        $issuedAsAuto = BillingEvent::where('type', BillingEventType::InvoiceIssued)->where('subject_type', $invoice->getMorphClass())
            ->where('subject_id', $invoice->id)->where('payload->auto', true)->exists();
        if ($issuedAsAuto && ! $this->recorded(BillingEventType::PaymentActionRequired, $invoice, 'reason', 'auto_paused')) {
            $this->events->record(BillingEventType::PaymentActionRequired, $invoice, ['reason' => 'auto_paused', 'subscription_id' => $sub->id,
                'action_url' => url(self::PAY_PAGE.$invoice->id)]);
        }
    }

    private function safely(Subscription $sub, Closure $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            $this->report->add('errors');
            Log::error('Billing run failed for a subscription', ['subscription' => $sub->id, 'error' => $e->getMessage()]);
            $first = $sub->needs_attention_at === null || ! $sub->needs_attention_at->isToday();
            Subscription::whereKey($sub->id)->update(['needs_attention_at' => now()]);
            if ($first) {
                $this->events->record(BillingEventType::NeedsAttention, $sub, ['reason' => mb_substr($e->getMessage(), 0, 255)]);
            }
        }
    }

    /** Whether an event of $type for $subject already carries payload[$key] = $value. */
    private function recorded(BillingEventType $type, \Illuminate\Database\Eloquent\Model $subject, string $key, string $value): bool
    {
        return BillingEvent::where('type', $type)->where('subject_type', $subject->getMorphClass())->where('subject_id', $subject->getKey())
            ->where('payload->'.$key, $value)->exists();
    }

    private function leadDays(Subscription $sub): int
    {
        $method = $sub->chargesAutomatically() ? $sub->paymentMethod() : null;

        return $method !== null ? (int) ceil($this->leadHours($method->gateway) / 24) : 0;
    }

    private function leadHours(string $gateway): int
    {
        $driver = $this->payments->manager()->has($gateway) ? $this->payments->manager()->gateway($gateway) : null;

        return $driver instanceof RecurringPaymentGateway ? $driver->recurringCapabilities()->chargeLeadHours : 0;
    }

    private function maxLeadDays(): int
    {
        $max = 1;
        foreach ($this->payments->manager()->recurring() as $name) {
            $max = max($max, (int) ceil($this->leadHours($name) / 24));
        }

        return $max + 1;
    }
}
