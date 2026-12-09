<?php

declare(strict_types=1);

namespace App\Services\Payment\AutoRenewal;

use App\Enums\AutoRenewalStatus;
use App\Model\Common\StatusSetting;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Payment\AutoRenewal;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Payment_log;
use App\Services\EmailLayout;
use App\Services\Notifier;
use App\Services\Payment\PaymentReceipt;
use App\Services\Payment\PostPaymentService;
use App\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Emails for auto-renewal state changes (design 8). Never throws: a mail problem must not undo a renewal. */
class AutoRenewalNotifier
{
    public function stateChanged(AutoRenewal $row, ?AutoRenewalStatus $from): void
    {
        match ($row->status) {
            AutoRenewalStatus::Active => in_array($from, [null, AutoRenewalStatus::SettingUp], true) ? $this->customer($row, 'auto_renewal_on') : null,
            AutoRenewalStatus::ActionRequired => $this->customer($row, 'auto_renewal_action_required', [
                'url' => $row->action_url ?: $this->orderUrl($row->order_id),
                'guidance' => e(match (true) {
                    filled($row->action_url) => __('message.email_renewal_approve_provider'),
                    $row->status_reason === AutoRenewalManager::CARD_CONFIRMATION_REASON => __('message.email_renewal_confirm_card'),
                    default => __('message.email_renewal_check_order'),
                }),
            ]),
            AutoRenewalStatus::PastDue => $this->pastDue($row),
            AutoRenewalStatus::Cancelled => $this->cancelled($row),
            default => null,
        };
    }

    public function finishSetup(AutoRenewal $row, string $url): void
    {
        $this->customer($row, 'auto_renewal_finish_setup', ['url' => $url]);
    }

    public function renewed(AutoRenewal $row, Invoice $invoice): void
    {
        $this->safely('renewed', function () use ($row, $invoice): void {
            $order = Order::find($row->order_id);
            $user = User::find($row->user_id);
            $sub = Subscription::where('order_id', $row->order_id)->first();
            if (! $order instanceof Order || ! $user instanceof User || ! $sub instanceof Subscription) {
                return;
            }
            $product = (string) Product::where('id', $sub->product_id)->value('name');
            $payment = $invoice->payments()->latest('payments.id')->first();
            $payment && PaymentReceipt::send($payment);
            $total = currencyFormat((float) $invoice->grand_total, (string) $invoice->currency);
            PostPaymentService::adminPaymentAlert('Auto-renewal payment received', $invoice, (float) $invoice->grand_total, $user, null, $product);
            Payment_log::record($user->email, (string) $row->gateway, 'success', (string) $order->number, amount: $total, payment_type: 'Product renew');
        });
    }

    /**
     * The renewal amount changed. With $approvalUrl the gateway needs the customer to approve the new amount once
     * (Razorpay before its first charge); without it nothing is asked of them.
     */
    public function amountChanged(AutoRenewal $row, RenewalQuote $before, ?string $approvalUrl = null): void
    {
        $extra = ['old_total' => currencyFormat($before->total, $before->currency)];
        $approvalUrl === null
            ? $this->customer($row, 'auto_renewal_amount_changed', $extra)
            : $this->customer($row, 'auto_renewal_amount_approve', $extra + ['url' => $approvalUrl]);
    }

    /** Auto-renewal could not be turned on (e.g. at checkout): tell the order's customer why. */
    public function notStarted(Order $order, string $reason): void
    {
        $user = User::find($order->client);
        if ($user instanceof User) {
            Notifier::send('auto_renewal_cancelled', $user, [
                ...$this->placeholders($order, null),
                'reason' => e(trim(__('message.email_renewal_setup_incomplete').' '.$reason)),
            ]);
        }
    }

    public function admin(?AutoRenewal $row, string $subject, string $detail): void
    {
        $this->safely('admin', function () use ($row, $subject, $detail): void {
            $context = $row === null ? '' : sprintf(' Order %s, customer %s, gateway %s, subscription %s.',
                (string) Order::where('id', $row->order_id)->value('number'), (string) User::where('id', $row->user_id)->value('email'),
                ucfirst((string) $row->gateway), (string) $row->gateway_subscription_id);
            Notifier::send('admin_payment_alert', null, ['heading' => $subject, 'message' => '<p>'.e($detail.$context).'</p>'], ['category' => 'payment-failed']);
        });
    }

    private function pastDue(AutoRenewal $row): void
    {
        $this->customer($row, 'auto_renewal_payment_failed', ['reason' => e((string) $row->status_reason)]);
        $this->admin($row, 'Auto-renewal payment failed', (string) ($row->status_reason ?: 'The gateway will retry.'));
    }

    private function cancelled(AutoRenewal $row): void
    {
        if ($row->cancel_reason === 'replaced') {
            return; // the new auto-renewal is on; nothing changed for the customer
        }
        $reason = match ($row->cancel_reason) {
            'customer' => 'You turned it off.',
            'admin' => 'Our team turned it off.',
            'gateway_gave_up' => 'The renewal payment didn’t go through after several attempts.',
            'setup_expired' => 'The payment approval expired before setup was completed.',
            'gateway_disabled' => 'The selected payment method is no longer available for auto-renewal.',
            'price_zero' => 'There is nothing to charge for the next period.',
            'order_closed' => 'The order was closed.',
            default => (string) $row->status_reason,
        };
        $this->customer($row, 'auto_renewal_cancelled', ['reason' => e($reason)]);
        $this->admin($row, 'Auto-renewal turned off', 'Reason: '.($row->cancel_reason ?? 'unknown').'.');
    }

    /** @param array<string, string> $extra */
    private function customer(AutoRenewal $row, string $type, array $extra = []): void
    {
        $user = User::find($row->user_id);
        $order = Order::find($row->order_id);
        if ($user instanceof User && $order instanceof Order) {
            Notifier::send($type, $user, $extra + $this->placeholders($order, $row));
        }
    }

    /** @return array<string, string> */
    private function placeholders(Order $order, ?AutoRenewal $row): array
    {
        $quote = $row?->quote !== null ? RenewalQuote::fromArray($row->quote) : null;
        $date = $row?->current_period_end;
        $formattedDate = $date !== null ? getDateHtml($date->toDateTimeString()) : '';
        $total = $quote !== null ? currencyFormat($quote->total, $quote->currency) : '';
        $method = (string) ($row->payment_method_label ?? ucfirst((string) $row?->gateway));

        return [
            'number' => (string) $order->number,
            'product' => e((string) Product::where('id', $order->product)->value('name')),
            'date' => $formattedDate,
            'deadline' => $date !== null ? getDateHtml($date->copy()->addDays(StatusSetting::autoRenewalGraceDays())->toDateTimeString()) : '',
            'total' => $total,
            'method' => e($method),
            'url' => $this->orderUrl($order->id),
            'reason' => '',
            'details' => EmailLayout::details([
                __('message.order') => $order->number,
                __('message.email_expected_renewal_date') => $formattedDate,
                __('message.email_renewal_total') => $total,
                __('message.email_renewal_tax') => $quote !== null && $quote->taxAmount > 0 ? currencyFormat($quote->taxAmount, $quote->currency) : null,
                __('message.email_renewal_fee') => $quote !== null && $quote->feeAmount > 0 ? currencyFormat($quote->feeAmount, $quote->currency) : null,
                __('message.email_payment_method') => $method,
            ]),
        ];
    }

    private function orderUrl(int $orderId): string
    {
        return url('my-order/'.$orderId);
    }

    private function safely(string $what, \Closure $send): void
    {
        try {
            $send();
        } catch (Throwable $e) {
            Log::error('Auto-renewal email failed', ['email' => $what, 'error' => $e->getMessage()]);
        }
    }
}
