<?php

namespace App\Http\Controllers\Common;

use App\Http\Controllers\Controller;
use App\Model\Mailjob\Condition;
use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Order\Order;
use App\Model\Payment\Plan;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\EmailLayout;
use App\Services\Notifier;
use App\User;

class BaseCronController extends Controller
{
    /** Date format used in expiry reminder mails. */
    private const DATE_FORMAT = 'l, F j, Y';

    public function getUserById(int $id): ?User
    {
        return User::find($id);
    }

    public function getOrderById(int $id): ?Order
    {
        return Order::find($id);
    }

    public function getInvoiceByOrderId(int $orderid): ?Invoice
    {
        $order = Order::find($orderid);
        if (! $order) {
            return null;
        }

        // The order's original plan invoice: renewals and extras are linked too, so say which one.
        $invoice = $order->planInvoices()->oldest('invoices.id')->first();

        return $invoice instanceof Invoice ? $invoice : null;
    }

    public function getInvoiceItemByInvoiceId(int $invoiceid): ?InvoiceItem
    {
        $invoice = Invoice::find($invoiceid);

        return $invoice ? $invoice->invoiceItem()->first() : null;
    }

    /**
     * The expiry reminders: subscription_expiring (before) and subscription_expired (after).
     *
     * @param  list<string>  $coverage  what ends that day: the subscription and/or date features, by label
     */
    public function expiryMail(string $template, User $user, string $end, int $productId, Order $order, ?int $sub = null, array $coverage = []): void
    {
        $product = Product::find($productId);
        $endTime = strtotime($end);
        if (! $product instanceof Product || $end === '' || $endTime === false) {
            return;
        }

        $subscription = $sub !== null ? Subscription::find($sub) : null;
        $isCloud = in_array((int) $product->id, array_map(intval(...), cloudPopupProducts()), true);
        $data = [
            'expiry' => date(self::DATE_FORMAT, $endTime),
            'deletionDate' => $isCloud ? date(self::DATE_FORMAT, (int) strtotime('+'.(Condition::dayCount('cloud') ?? 0).' days', $endTime)) : '',
            'product_type' => $isCloud ? 'Deletion Date' : '',
            'product' => e((string) $product->name),
            'number' => (string) $order->number,
            'url' => url('my-order/'.$order->id),
            'details' => EmailLayout::details([
                __('message.order') => $order->number,
                __('message.email_coverage_type') => implode(', ', $coverage) ?: null,
                __('message.email_coverage_ends') => date(self::DATE_FORMAT, $endTime),
            ]),
        ];

        // A free trial: what it takes to continue, the paid options the renew page offers.
        if ($subscription?->plan?->is_trial) {
            $currency = getCurrencyForClient((string) $user->country);
            $options = Plan::query()->renewableFor($productId, false, $currency)
                ->with(['periods', 'planPrice' => fn ($q) => $q->where('currency', $currency)])->get()
                ->map(fn (Plan $p): string => currencyFormat($p->planPrice->first()?->renew_price, $currency).' / '.$p->periodLabel());
            $data['details'] = EmailLayout::details([
                __('message.order') => $order->number,
                __('message.email_trial_ends') => date(self::DATE_FORMAT, $endTime),
                __('message.email_continue_with') => $options->implode(', ') ?: null,
            ]);
        }

        Notifier::send($template, $user, $data);
    }
}
