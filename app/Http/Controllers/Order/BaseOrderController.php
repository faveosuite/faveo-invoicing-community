<?php

namespace App\Http\Controllers\Order;

use App\License\Services\LicenseService;
use App\Model\Common\Setting;
use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Order\Order;
use App\Model\Order\OrderEntitlement;
use App\Model\Order\OrderInvoiceRelation;
use App\Model\Payment\Plan;
use App\Model\Product\Price;
use App\Model\Product\Product;
use App\Model\Product\ProductUpload;
use App\Model\Product\Subscription;
use App\Services\EntitlementService;
use App\Services\LegacyDates;
use App\Services\Notifier;
use App\Traits\Order\UpdateDates;
use App\User;
use Carbon\Carbon;
use Crypt;
use Exception;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;

class BaseOrderController extends ExtendedOrderController
{
    protected mixed $sendMail = null;

    use UpdateDates;

    /**
     * inserting the values to orders table.
     *
     *
     * @return Collection<int|string, mixed>
     *
     * @throws Exception
     */
    public function executeOrder(int $invoiceId, bool $notify = true): Collection
    {
        $invoice = Invoice::findOrFail($invoiceId);
        $orders = InvoiceItem::where('invoice_id', $invoiceId)->get()
            ->map(fn (InvoiceItem $item): Order => $this->processInvoiceItem($item, $invoice->user_id));

        if ($notify && $orders->isNotEmpty()) {
            $this->sendOrderMail($invoice, $orders);
        }

        return $orders; // @phpstan-ignore return.type
    }

    private function processInvoiceItem(InvoiceItem $item, int $userId): Order
    {
        $productModel = Product::findOrFail($item->product_id);
        $product = $productModel->id;
        $version = ProductUpload::where('product_id', $product)->value('version') ?? '';

        $serialKey = $this->generateSerialKey($product, $item->agents); // @phpstan-ignore argument.type

        $order = Order::create([
            'invoice_item_id' => $item->id,
            'client' => $userId,
            'order_status' => 'executed',
            'serial_key' => Crypt::encrypt($serialKey),
            'product' => $product,
            'price_override' => $item->subtotal,
            'qty' => $item->quantity,
            'domain' => $item->domain,
            'number' => $this->generateNumber(),
        ]);

        OrderInvoiceRelation::create([
            'order_id' => $order->id, 'invoice_id' => $item->invoice_id]
        );

        if ($item->plan_id) {
            $this->addSubscription($order->id, $item->plan_id, $version, $product, $serialKey, $item->invoice_id);

            // Extras bought with the plan at checkout, at the price paid.
            foreach ($item->extras ?? [] as $extra) {
                OrderEntitlement::create([
                    'order_id' => $order->id,
                    'entitlement_id' => $extra['entitlement_id'],
                    'quantity' => $extra['quantity'],
                    'unit_price' => $extra['renew_price'] ?? $extra['unit_price'], // billed at each renewal
                    'currency' => (string) Invoice::whereKey($item->invoice_id)->value('currency'),
                    'period_id' => $extra['period_id'] ?? Plan::find($item->plan_id)?->periodId(),
                ]);
            }
        }

        return $order;
    }

    /**
     * inserting the values to subscription table.
     *
     *
     * @throws Exception
     *
     * @author Ashutosh Pathak <ashutosh.pathak@ladybirdweb.com>
     */
    public function addSubscription(int $orderid, int $planid, string $version, int $product, string $serial_key, ?int $invoiceId = null): void
    {
        $version ??= ''; // @phpstan-ignore nullCoalesce.variable

        $plan = Plan::findOrFail($planid);
        $order = Order::findOrFail($orderid);

        $meta = $invoiceId ? (Invoice::find($invoiceId)->metadata ?? []) : [];

        // The subscription term; every date feature (updates, support, …) ends as the plan sets it.
        if (isset($meta['increase-decrease-days'])) {
            $licenseExpiry = $this->getLicenseExpiryDate((int) $meta['increase-decrease-days']);
        } elseif (isset($meta['increase-decrease-days-dont-cloud'])) {
            $licenseExpiry = Subscription::where('order_id', $meta['increase-decrease-days-dont-cloud'])->value('ends_at');
        } else {
            $isOneTime = $plan->isOneTime();
            // plans.days is a varchar column; some plans (per-issue support,
            // non-expiring add-ons) store it as '' rather than '0', which can't
            // weakly-coerce to int and crashed here (QA bug #42) — cast like
            // every other caller of $plan->days already does.
            $licenseExpiry = $isOneTime ? null : $this->getLicenseExpiryDate((int) $plan->days);
        }
        $subscriptionEnd = $licenseExpiry !== null ? Date::parse($licenseExpiry)->toDateTimeString() : null;
        $entitlements = resolve(EntitlementService::class);
        $planChange = isset($meta['increase-decrease-days']) || isset($meta['increase-decrease-days-dont-cloud']);
        $dates = $entitlements->dateEnds($plan->id, $planChange ? 'change' : 'purchase', $subscriptionEnd);

        $subscription = Subscription::create([
            'user_id' => $order->client,
            'plan_id' => $plan->id,
            'order_id' => $orderid,
            'ends_at' => $subscriptionEnd,
            ...LegacyDates::forSubscription($dates),
            'version' => $version,
            'product_id' => $product,
            'is_subscribed' => '0',
            ...\App\Billing\Subscriptions\BillingPeriod::firstPeriodColumns($subscriptionEnd, $plan->intervalMonths()), // the billing engine renews it from here
        ]);

        // A product that issues no license (a service): its rights stay on the subscription.
        if (! Product::whereKey($product)->value('issues_license')) {
            $entitlements->grant($subscription, $plan->id);
            $entitlements->writeDates($subscription, $dates);

            return;
        }

        $ipAndDomain = LicenseService::parseIpAndDomain($order->domain ?? '');
        $license = resolve(LicenseService::class)->create([
            'product_id' => $product,
            'user_id' => $order->client,
            'license_code' => $serial_key,
            'license_order_number' => $order->number,
            'license_domain' => $ipAndDomain['domain'],
            'license_ip' => $ipAndDomain['ip'],
            'license_require_domain' => $ipAndDomain['requireDomain'],
            'license_limit' => 1,
            'license_expire_date' => EntitlementService::day($subscriptionEnd),
            ...array_map(EntitlementService::day(...), LegacyDates::forLicense($dates)),
            'license_status' => 1,
        ]);

        $entitlements->grant($license, $plan->id);
        $entitlements->writeDates($license, $dates);
    }

    /** The subscription end: the plan's days from now, or null (never) for 0 days. */
    protected function getLicenseExpiryDate(int $days): ?Carbon
    {
        return $days > 0 ? Date::now()->addDays($days) : null;
    }

    /**
     * One email per purchase, listing every order it created.
     *
     * @param  Collection<int, Order>  $orders
     */
    public function sendOrderMail(Invoice $invoice, Collection $orders): void
    {
        $user = User::find($invoice->user_id);
        if (! $user instanceof User) {
            return;
        }

        $rows = $orders->map(function (Order $order): array {
            $end = resolve(OrderController::class)->expiry($order->id);

            return [
                'product' => '<td>'.e((string) Product::whereKey($order->product)->value('name')).'</td>',
                'order' => '<td><a href="'.e(url('my-order/'.$order->id)).'">'.e((string) $order->number).'</a></td>',
                'license' => '<td>'.e((string) $order->serial_key).'</td>',
                'end' => '<td>'.($end ? getDateHtml($end) : __('message.email_no_expiry')).'</td>',
            ];
        });
        $orderDetails = $rows->map(fn (array $row): string => '<tr>'.$row['product'].$row['order'].'</tr>')->implode('');

        $knowledgeBase = Setting::where('id', 1)->value('knowledge_base_url');

        Notifier::send('order_confirmed', $user, [
            'orders' => $rows->map(fn (array $row): string => '<tr>'.implode('', $row).'</tr>')->implode(''), // existing custom templates
            'order_details' => '<table class="details"><thead><tr><th scope="col">'.e(__('message.product')).'</th>'
                .'<th scope="col">'.e(__('message.order')).'</th></tr></thead><tbody>'.$orderDetails.'</tbody></table>',
            'url' => url($orders->count() === 1 ? 'my-order/'.$orders->first()?->id : 'my-orders'),
            'invoiceurl' => url('my-invoice/'.$invoice->id),
            'number' => $invoice->number,
            'knowledge_base' => $knowledgeBase
                ? '<p>'.__('message.email_knowledge_base', ['url' => e($knowledgeBase)]).'</p>'
                : '',
        ]);
    }

    public function invoiceUrl(int $orderid): string
    {
        $invoiceid = OrderInvoiceRelation::where('order_id', $orderid)->value('invoice_id');

        return url('my-invoice/'.$invoiceid);
    }

    /**
     * get the price of a product by id.
     *
     *
     * @throws Exception
     */
    public function getPrice(int $product_id): ?Price
    {
        try {
            return Price::where('product_id', $product_id)->first();
        } catch (Exception $exception) {
            throw new Exception($exception->getMessage(), $exception->getCode(), $exception);
        }
    }

    public function downloadUrl(string $userid, int $orderid): UrlGenerator|string
    {
        $invoiceId = OrderInvoiceRelation::where('order_id', $orderid)->value('invoice_id');
        /** @var Invoice|null $invoice */
        $invoice = Invoice::find($invoiceId);
        $number = $invoice?->number;

        return url('download/'.$userid.'/'.$number);
    }
}
