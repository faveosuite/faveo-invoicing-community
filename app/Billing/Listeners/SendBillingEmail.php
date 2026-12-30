<?php

declare(strict_types=1);

namespace App\Billing\Listeners;

use App\Billing\Events\BillingEvent;
use App\Billing\Events\BillingEventType;
use App\Billing\Events\EmailLog;
use App\Billing\Payments\PaymentMethod;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\Payment;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\EmailLayout;
use App\Services\Notifier;
use App\Services\Payment\PaymentReceipt;
use App\User;
use Carbon\CarbonImmutable;

/**
 * The customer's email for each billing fact, sent once per fact (EmailLog), however often the
 * event is delivered. A customer's own failed "Pay now" sends nothing (they saw it on screen),
 * and an automatically collected invoice needs no "invoice ready" email (the reminder said it).
 */
class SendBillingEmail
{
    public function handle(BillingEvent $event): void
    {
        $subject = $this->subject($event);
        if ($subject === null) {
            return;
        }
        [$user, $sub, $invoice, $method] = $subject;
        $p = $event->payload;

        [$template, $data] = match ($event->type) {
            BillingEventType::RenewalUpcoming => ['renewal_upcoming', ['note' => isset($p['needs_customer']) ? e(__('message.billing_reason_'.$p['needs_customer'])) : '',
                'date' => $this->date($p['due_date'] ?? null),
                'total' => currencyFormat(\App\Plugins\Payment\Support\Money::fromMinor((int) ($p['total_minor'] ?? 0), (string) ($p['currency'] ?? 'USD')), (string) ($p['currency'] ?? '')),
                'method' => e((string) ($p['payment_method'] ?? '')) ?: __('message.billing_pay_link')]],
            BillingEventType::InvoiceIssued => ($p['auto'] ?? false) ? [null, []] : ['invoice_created', $this->invoiceData($invoice)],
            BillingEventType::PaymentSucceeded => [null, []],
            BillingEventType::SubscriptionRenewed => ['subscription_extended', ['expiry' => $this->date($p['period_end'] ?? null)]],
            BillingEventType::PaymentFailed => match (true) {
                ($p['trigger'] ?? null) === 'customer' => [null, []],
                ($p['reason'] ?? null) === 'no_usable_method' => ['invoice_created', $this->invoiceData($invoice)],
                default => ['renewal_payment_failed', ['reason' => e((string) ($p['reason'] ?? $p['decline_code'] ?? __('message.billing_declined'))),
                    'next_retry' => isset($p['next_retry_at']) ? e(__('message.billing_next_retry', ['date' => $this->date((string) $p['next_retry_at'])])) : '',
                    'update_url' => url('payment-methods')]],
            },
            BillingEventType::PaymentActionRequired => in_array($p['reason'] ?? null, ['above_mandate_max', 'approval_limit', 'auto_paused'], true)
                ? ['renewal_pay_manually', ['reason' => e(__('message.billing_reason_'.$p['reason']))]]
                : ['renewal_action_required', ['deadline' => $this->date($p['expires_at'] ?? null)]],
            BillingEventType::PaymentMethodExpiring => ['payment_method_expiring', ['date' => $this->date($p['expires'] ?? null), 'url' => url('payment-methods')]],
            BillingEventType::PaymentMethodInvalid => ['payment_method_invalid', ['reason' => e((string) ($p['reason'] ?? '')), 'url' => url('payment-methods')]],
            BillingEventType::SubscriptionPastDue => ['subscription_past_due', ['date' => $this->date($p['suspend_on'] ?? null)]],
            BillingEventType::SubscriptionSuspended => ['subscription_suspended', ['note' => e(__(Order::find($sub?->order_id)?->kind() === 'cloud'
                ? 'message.billing_suspended_cloud' : 'message.billing_suspended_self_hosted'))]],
            BillingEventType::CancelScheduled => ['subscription_cancel_scheduled', ['date' => $this->date($p['cancel_at'] ?? null)]],
            BillingEventType::CancelUndone => ['subscription_cancel_undone', ['date' => $this->date($sub?->current_period_end?->toDateString())]],
            BillingEventType::SubscriptionCancelled => ['subscription_cancelled', ['reason' => e(($p['reason'] ?? null) === 'non_payment' ? __('message.billing_ended_unpaid') : '')]],
            BillingEventType::AutoCollectEnabled => ['auto_renewal_on', ['method' => e((string) ($p['payment_method'] ?? '')),
                'date' => $this->date($sub?->current_period_end?->addDay()->toDateString())]],
            BillingEventType::AutoCollectDisabled => ['auto_renewal_off', ['reason' => e(__('message.billing_auto_off_'.($p['reason'] ?? 'customer'))),
                'date' => $this->date($sub?->current_period_end?->toDateString())]],
            default => [null, []],
        };

        if ($event->type === BillingEventType::PaymentSucceeded && $invoice instanceof Invoice && EmailLog::claim('payment_receipt', 'event:'.$event->id, $user->id)) {
            $payment = $invoice->payments()->latest('payments.id')->first();
            $payment instanceof Payment && PaymentReceipt::send($payment);

            return;
        }
        if ($template === null || ! EmailLog::claim($template, 'event:'.$event->id, $user->id)) {
            return;
        }

        $this->send($template, $user, $data + $this->common($sub, $invoice, $method));
    }

    /**
     * Seam for tests; delivery itself is Notifier's.
     *
     * @param  array<string, mixed>  $data
     */
    protected function send(string $template, mixed $to, array $data): void
    {
        Notifier::send($template, $to, $data);
    }

    /** @return array{User, Subscription|null, Invoice|null, PaymentMethod|null}|null */
    private function subject(BillingEvent $event): ?array
    {
        $invoice = $event->subject_type === (new Invoice)->getMorphClass() ? Invoice::find($event->subject_id) : null;
        $method = $event->subject_type === (new PaymentMethod)->getMorphClass() ? PaymentMethod::find($event->subject_id) : null;
        $subId = match (true) {
            $event->subject_type === (new Subscription)->getMorphClass() => $event->subject_id,
            $invoice !== null => $invoice->subscription_id,
            default => isset($event->payload['subscription_id']) ? (int) $event->payload['subscription_id'] : null,
        };
        $sub = $subId !== null ? Subscription::find($subId) : null;
        $userId = match (true) {
            $invoice !== null => $invoice->user_id,
            $method !== null => $method->user_id,
            default => $sub?->user_id,
        };
        $user = $userId !== null ? User::find($userId) : null;

        return $user instanceof User ? [$user, $sub, $invoice, $method] : null;
    }

    /** @return array<string, string> */
    private function common(?Subscription $sub, ?Invoice $invoice, ?PaymentMethod $method): array
    {
        $order = $sub !== null ? Order::find($sub->order_id) : null;
        $total = '';
        if ($invoice !== null) {
            $total = currencyFormat($invoice->outstanding() ?: (float) $invoice->grand_total, (string) $invoice->currency);
        }
        $url = match (true) {
            $invoice !== null && in_array(strtolower((string) $invoice->getRawOriginal('status')), ['pending', 'partially paid'], true) => url('my-invoice/'.$invoice->id),
            $order !== null => url('my-order/'.$order->id),
            default => url('payment-methods'),
        };

        return [
            'number' => (string) $order?->number,
            'product' => e((string) ($sub !== null ? Product::where('id', $sub->product_id)->value('name') : '')),
            'total' => $total,
            'method' => e($method?->label() ?? $sub?->paymentMethod()?->label() ?? ''),
            'url' => $url,
            'details' => EmailLayout::details(array_filter([
                __('message.order') => $order?->number,
                __('message.email_renewal_total') => $total ?: null,
                __('message.email_payment_method') => $sub?->paymentMethod()?->label(),
            ])),
        ];
    }

    /** @return array<string, string> */
    private function invoiceData(?Invoice $invoice): array
    {
        return $invoice === null ? [] : [
            'number' => (string) $invoice->number,
            'total' => currencyFormat($invoice->outstanding(), (string) $invoice->currency),
            'content' => '',
            'invoiceurl' => url('my-invoice/'.$invoice->id),
        ];
    }

    private function date(mixed $value): string
    {
        return $value !== null && $value !== '' ? getDateHtml(CarbonImmutable::parse((string) $value)->toDateTimeString()) : '';
    }
}
