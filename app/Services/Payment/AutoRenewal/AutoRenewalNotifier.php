<?php

declare(strict_types=1);

namespace App\Services\Payment\AutoRenewal;

use App\Enums\AutoRenewalStatus;
use App\Http\Controllers\Common\PhpMailController;
use App\Http\Controllers\ConcretePostSubscriptionHandleController;
use App\Model\Common\Setting;
use App\Model\Common\StatusSetting;
use App\Model\Common\TemplateType;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Payment\AutoRenewal;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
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
            AutoRenewalStatus::ActionRequired => $this->customer($row, 'auto_renewal_action_required', ['url' => $row->action_url ?: $this->orderUrl($row->order_id)]),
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
            $mails = resolve(ConcretePostSubscriptionHandleController::class);
            $mails->sendPaymentSuccessMail($sub->id, (string) $invoice->currency, (float) $invoice->grand_total, $user, $product, (string) $order->number);
            $mails->PaymentSuccessMailtoAdmin($invoice, (float) $invoice->grand_total, $user, $product, $order, (string) $row->gateway);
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
            $this->mail($user, 'auto_renewal_cancelled', $this->placeholders($order, null) + ['reason' => $reason]);
        }
    }

    public function admin(?AutoRenewal $row, string $subject, string $detail): void
    {
        $this->safely('admin', function () use ($row, $subject, $detail): void {
            $setting = Setting::find(1);
            if (! emailSendingStatus() || ! $setting instanceof Setting) {
                return;
            }
            $context = $row === null ? '' : sprintf(' Order %s, customer %s, gateway %s, subscription %s.',
                (string) Order::where('id', $row->order_id)->value('number'), (string) User::where('id', $row->user_id)->value('email'),
                ucfirst((string) $row->gateway), (string) $row->gateway_subscription_id);
            (new PhpMailController)->SendEmail((string) $setting->email, (string) $setting->company_email, "{$subject}: {$detail}{$context}", $subject, 'payment-failed');
        });
    }

    private function pastDue(AutoRenewal $row): void
    {
        $this->customer($row, 'auto_renewal_payment_failed', ['reason' => (string) $row->status_reason]);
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
            'gateway_gave_up' => 'The payment did not go through after several tries.',
            'setup_expired' => 'It was not approved in time.',
            'gateway_disabled' => 'This payment method is no longer available.',
            'price_zero' => 'There is nothing to charge for the next period.',
            'order_closed' => 'The order was closed.',
            default => (string) $row->status_reason,
        };
        $this->customer($row, 'auto_renewal_cancelled', ['reason' => $reason]);
        $this->admin($row, 'Auto-renewal turned off', 'Reason: '.($row->cancel_reason ?? 'unknown').'.');
    }

    /** @param array<string, string> $extra */
    private function customer(AutoRenewal $row, string $type, array $extra = []): void
    {
        $user = User::find($row->user_id);
        $order = Order::find($row->order_id);
        if ($user instanceof User && $order instanceof Order) {
            $this->mail($user, $type, $extra + $this->placeholders($order, $row));
        }
    }

    /** @return array<string, string> */
    private function placeholders(Order $order, ?AutoRenewal $row): array
    {
        $quote = $row?->quote !== null ? RenewalQuote::fromArray($row->quote) : null;
        $date = $row?->current_period_end;

        return [
            'number' => (string) $order->number,
            'product' => (string) Product::where('id', $order->product)->value('name'),
            'date' => $date !== null ? getDateHtml($date->toDateTimeString()) : '',
            'deadline' => $date !== null ? getDateHtml($date->copy()->addDays(StatusSetting::autoRenewalGraceDays())->toDateTimeString()) : '',
            'total' => $quote !== null ? currencyFormat($quote->total, $quote->currency) : '',
            'method' => (string) ($row->payment_method_label ?? ucfirst((string) $row?->gateway)),
            'url' => $this->orderUrl($order->id),
            'reason' => '',
        ];
    }

    private function orderUrl(int $orderId): string
    {
        return url('my-order/'.$orderId);
    }

    /** @param array<string, string> $replace */
    private function mail(User $user, string $type, array $replace): void
    {
        $this->safely($type, function () use ($user, $type, $replace): void {
            $setting = Setting::find(1);
            $template = TemplateType::where('name', $type)->with('templates')->first()?->templates?->first();
            if (! emailSendingStatus() || ! $setting instanceof Setting || ! $template) {
                return;
            }
            $contact = getContactData();
            (new PhpMailController)->SendEmail((string) $setting->email, (string) $user->email, $template->data, $template->name, $type, $replace + [
                'name' => ucfirst((string) $user->first_name).' '.ucfirst((string) $user->last_name),
                'contact' => $contact['contact'],
                'logo' => $contact['logo'],
            ], $type);
        });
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
