<?php

namespace App\Http\Controllers\Common;

use App\Http\Controllers\Controller;
use App\Model\Mailjob\Condition;
use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Order\Order;
use App\Model\Payment\AutoRenewal;
use App\Model\Payment\Plan;
use App\Model\Payment\PlanPrice;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\EmailLayout;
use App\Services\Notifier;
use App\Services\Payment\AutoRenewal\RenewalQuote;
use App\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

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
     * @param  array<mixed>  $allDays
     * @return mixed[]
     */
    public function getSubscriptions(array $allDays): array
    {
        $sub = [];
        foreach ($allDays as $allDay) {
            array_push($sub, ...$this->subscriptionsForDay($allDay));
        }

        return $sub;
    }

    /**
     * @return list<mixed>
     */
    private function subscriptionsForDay(mixed $day): array
    {
        if ($day >= 2) {
            $subscription = $this->getAllDaysSubscription($day);

            return $subscription != [] ? [$subscription] : [];
        }

        if ($day == 1) {
            return count($this->get1DaysUsers()) > 0 ? [$this->get1DaysSubscription()] : []; // @phpstan-ignore method.notFound
        }

        if ($day == 0) {
            return array_merge(
                count($this->get0DaysUsers()) > 0 ? [$this->get0DaysSubscription()] : [], // @phpstan-ignore method.notFound
                count($this->getPlus1Users()) > 0 ? [$this->getPlus1Subscription()] : [], // @phpstan-ignore method.notFound
            );
        }

        return [];
    }

    public function getAllDaysSubscription(int $day): mixed
    {
        $users = $this->getAllDaysExpiryUsers($day); // @phpstan-ignore method.notFound
        if (count($users) > 0) {
            return $users[0]['subscription'];
        }

        return $users;
    }

    public function get15DaysUsers(): mixed
    {
        $users = $this->get15DaysExpiryUsers(); // @phpstan-ignore method.notFound
        if (count($users) > 0) {
            return $users[0]['users'];
        }

        return $users;
    }

    public function get1DaysUsers(): mixed
    {
        $users = $this->getOneDayExpiryUsers(); // @phpstan-ignore method.notFound
        if (count($users) > 0) {
            return $users[0]['users'];
        }

        return $users;
    }

    public function get0DaysUsers(): mixed
    {
        $users = $this->getOnDayExpiryUsers(); // @phpstan-ignore method.notFound
        if (count($users) > 0) {
            return $users[0]['users'];
        }

        return $users;
    }

    public function getPlus1Users(): mixed
    {
        $users = $this->getExpiredUsers(); // @phpstan-ignore method.notFound
        if (count($users) > 0) {
            return $users[0]['users'];
        }

        return $users;
    }

    /**
     * @return Builder<Subscription>
     */
    public function getExpiredInfo(): Builder
    {
        $yesterday = new Carbon('today');
        $tomorrow = new Carbon('+2 days');

        return Subscription::whereNotNull('update_ends_at')
            ->where('is_subscribed', 0)
            ->where('is_deleted', 0) // no expiry/renew reminders for a deleted cloud instance
            ->whereBetween('update_ends_at', [$yesterday, $tomorrow]);
    }

    /**
     * @return Builder<Subscription>
     */
    public function getOnDayExpiryInfo(): Builder
    {
        $yesterday = new Carbon('yesterday');
        $tomorrow = new Carbon('tomorrow');

        return Subscription::whereNotNull('update_ends_at')
            ->where('is_subscribed', 0)
            ->where('is_deleted', 0) // no expiry/renew reminders for a deleted cloud instance
            ->whereBetween('update_ends_at', [$yesterday, $tomorrow]);
    }

    /**
     * @return Builder<Subscription>
     */
    public function getOneDayExpiryInfo(): Builder
    {
        $yesterday = new Carbon('-2 days');
        $today = new Carbon('today');

        return Subscription::whereNotNull('update_ends_at')
            ->where('is_subscribed', 0)
            ->where('is_deleted', 0) // no expiry/renew reminders for a deleted cloud instance
            ->whereBetween('update_ends_at', [$yesterday, $today]);
    }

    /**
     * @return Builder<Subscription>
     */
    public function get15DaysExpiryInfo(): Builder
    {
        $plus14days = new Carbon('+14 days');
        $plus16days = new Carbon('+16 days');

        return Subscription::whereNotNull('update_ends_at')
            ->where('is_subscribed', 0)
            ->where('is_deleted', 0) // no expiry/renew reminders for a deleted cloud instance
            ->whereBetween('update_ends_at', [$plus14days, $plus16days]);
    }

    /**
     * @return Builder<Subscription>
     */
    public function getAllDaysExpiryInfo(int $day): Builder
    {
        $minus1day = new Carbon('+'.($day - 1).' days');
        $plus1day = new Carbon('+'.($day + 1).' days');

        return Subscription::whereNotNull('update_ends_at')
            ->where('is_subscribed', 0)
            ->where('is_deleted', 0) // no expiry/renew reminders for a deleted cloud instance
            ->whereBetween('update_ends_at', [$minus1day, $plus1day]);
    }

    /**
     * The expiry reminders: subscription_expiring (before expiry), auto_subscription_going_to_end
     * (before an auto-renewal, with the renewal price) and subscription_expired (after expiry).
     */
    public function expiryMail(string $template, User $user, string $end, int $productId, Order $order, ?int $sub = null): void
    {
        $product = Product::find($productId);
        $endTime = strtotime($end);
        if (! $product instanceof Product || $end === '' || $endTime === false) {
            return;
        }

        $subscription = $sub !== null ? Subscription::find($sub) : null;
        $coverage = array_keys(array_filter([
            __('message.email_subscription_access') => $subscription?->ends_at,
            __('message.email_software_updates') => $subscription?->update_ends_at,
            __('message.email_product_support') => $subscription?->support_ends_at,
        ], fn ($date): bool => $date && date('Y-m-d', (int) strtotime((string) $date)) === date('Y-m-d', $endTime)));
        $isCloud = $product->type == '4';
        $data = [
            'expiry' => date(self::DATE_FORMAT, $endTime),
            'deletionDate' => $isCloud ? date(self::DATE_FORMAT, (int) strtotime('+'.(Condition::dayCount('cloud') ?? 0).' days', $endTime)) : '',
            'product_type' => $isCloud ? 'Deletion Date' : '',
            'product' => e((string) $product->name),
            'number' => (string) $order->number,
            'url' => url('my-order/'.$order->id),
            'details' => EmailLayout::details([
                __('message.order') => $order->number,
                __('message.email_coverage_type') => implode(', ', $coverage),
                __('message.email_coverage_ends') => date(self::DATE_FORMAT, $endTime),
            ]),
        ];

        // A free trial: what it takes to continue, the paid options the renew page offers.
        if ($subscription?->plan?->is_trial) {
            $currency = getCurrencyForClient((string) $user->country);
            $options = Plan::renewableFor($productId, false, $currency)
                ->with(['periods', 'planPrice' => fn ($q) => $q->where('currency', $currency)])->get()
                ->map(fn (Plan $p): string => currencyFormat($p->planPrice->first()?->renew_price, $currency).' / '.$p->periodLabel());
            $data['details'] = EmailLayout::details([
                __('message.order') => $order->number,
                __('message.email_trial_ends') => date(self::DATE_FORMAT, $endTime),
                __('message.email_continue_with') => $options->implode(', ') ?: null,
            ]);
        }

        if ($template === 'auto_subscription_going_to_end') {
            // What the gateway will actually charge (agents, tax and fee included), when auto-renewal has priced it.
            $renewal = AutoRenewal::liveFor($order->id);
            $quote = $renewal?->quote !== null ? RenewalQuote::fromArray($renewal->quote) : null;
            $currency = $quote?->currency ?? getCurrencyForClient((string) $user->country);
            $price = $quote?->total ?? PlanPrice::where('plan_id', $subscription?->plan_id)->where('currency', $currency)->value('renew_price');
            $data['renewPrice'] = $price !== null ? currencyFormat($price, $currency) : '';
            $data['details'] = EmailLayout::details([
                __('message.order') => $order->number,
                __('message.email_expected_renewal_date') => $renewal?->current_period_end?->format(self::DATE_FORMAT),
                ($quote !== null ? __('message.email_renewal_total') : __('message.email_estimated_renewal_total')) => $data['renewPrice'],
                __('message.email_renewal_tax') => $quote !== null && $quote->taxAmount > 0 ? currencyFormat($quote->taxAmount, $currency) : null,
                __('message.email_renewal_fee') => $quote !== null && $quote->feeAmount > 0 ? currencyFormat($quote->feeAmount, $currency) : null,
                __('message.email_payment_method') => $renewal?->payment_method_label,
            ]);
        }

        Notifier::send($template, $user, $data);
    }
}
