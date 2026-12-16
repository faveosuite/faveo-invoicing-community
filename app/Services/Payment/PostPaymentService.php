<?php

namespace App\Services\Payment;

use App\Billing\Subscriptions\SubscriptionActions;
use App\Model\Product\Subscription;
use App\Billing\Subscriptions\PeriodAdvancer;
use App\Events\OrderPlacedEvent;
use App\Http\Controllers\Order\OrderController;
use App\Http\Controllers\Order\RenewController;
use App\Http\Controllers\Tenancy\CloudExtraActivities;
use App\Http\Controllers\Tenancy\TenantController;
use App\License\Models\License;
use App\Model\Cart\Cart;
use App\Model\Common\FaveoCloud;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\OrderInvoiceRelation;
use App\Model\Order\Payment;
use App\Model\Payment\Plan;
use App\Services\EntitlementSalesService;
use App\Services\EntitlementService;
use App\Traits\Payment\PostPaymentHandle;
use App\Traits\TaxCalculation;
use App\User;
use DB;
use GuzzleHttp\Client;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Logger;
use RuntimeException;
use Throwable;

class PostPaymentService
{
    use PostPaymentHandle;
    use TaxCalculation;

    /**
     * @return array<mixed>
     */
    public function handle(Invoice $invoice, string $gateway, ?string $gatewayReference = null): array
    {
        $this->clearCart($invoice);
        $payment = $this->recordPayment($invoice, $gateway, $gatewayReference);

        $metadata = $invoice->metadata ?? [];

        $result = match ($invoice->type) {
            'agent_alteration' => $this->creditOldAgentChange($invoice, $metadata),
            'upgrade_downgrade' => $this->handleUpgradeDowngrade($invoice, $metadata),
            'renewal' => $this->handleRenewal($invoice),
            EntitlementSalesService::INVOICE_TYPE => $this->handleEntitlementPurchase($invoice, $metadata),
            default => $this->handlePurchase($invoice, $gateway),
        };

        // After fulfilment, so the receipt shows the new end dates.
        if ($payment) {
            PaymentReceipt::send($payment);
            $user = User::find($invoice->user_id);
            $user && self::sendPaymentSuccessMailtoAdmin($invoice, (float) $payment->amount, $user, $invoice->invoiceItem()->pluck('product_name')->implode(', '));
        }

        return $result;
    }

    private function clearCart(Invoice $invoice): void
    {
        // Only the cart that became THIS invoice. Paying anything else (a renewal, an agent
        // change, a webhook renewal in the background) emptied a cart the customer was still
        // building.
        $cart = Cart::where('user_id', $invoice->user_id)->where('invoice_id', $invoice->id)->first();
        if ($cart) {
            $cart->items()->delete();
            $cart->update(['coupon_code' => null, 'coupon_discount' => 0, 'invoice_id' => null]);
        }
    }

    /**
     * @return array<mixed>
     */
    private function handlePurchase(Invoice $invoice, string $gateway): array
    {
        $this->executeOrders($invoice);

        event(new OrderPlacedEvent($invoice));

        if (! empty($invoice->cloud_domain)) {
            $orderNumber = Order::whereIn(
                'id',
                OrderInvoiceRelation::where('invoice_id', $invoice->id)->pluck('order_id')
            )->whereIn('product', cloudPopupProducts())->value('number');

            if ($orderNumber) {
                $this->provisionCloudTenantAfterCommit($invoice, (string) $orderNumber);
            }
        }

        return ['status' => 'success'];
    }

    /**
     * Create the cloud tenant only once the order and its license are committed.
     *
     * InvoicePaymentService::confirm() runs fulfilment inside a DB transaction. The
     * cloud server provisions the tenant synchronously and the new instance calls
     * straight back to /api/licenseInstall on a separate DB connection, so a license
     * inserted in the still-open transaction is invisible to it ("License not found"),
     * the instance lands on its licence error page and no installation row is ever
     * written — which is what the Tenants page needs to map the tenant to its order.
     * afterCommit() runs the callback immediately when no transaction is open
     * (e.g. the credit-balance path), so both callers are covered.
     */
    private function provisionCloudTenantAfterCommit(Invoice $invoice, string $orderNumber): void
    {
        $domain = (string) $invoice->cloud_domain;

        DB::afterCommit(function () use ($orderNumber, $domain): void {
            try {
                new TenantController(new Client, new FaveoCloud)->createTenant(
                    new Request(['orderNo' => $orderNumber, 'domain' => $domain])
                );
            } catch (Throwable $throwable) {
                // The payment and order are already committed; a provisioning failure
                // must not surface as a failed payment. createTenant() logs its own
                // failures and posts to Google Chat; this only catches what escapes it.
                Logger::exception($throwable);
            }
        });
    }

    /**
     * @return array<mixed>
     */
    private function handleRenewal(Invoice $invoice): array
    {
        // Paid after its order was replaced (a cloud plan change): extending the dead order would
        // lose the money, so it goes to the customer's credit.
        if ($invoice->orders()->where('order_status', 'Terminated')->exists()) {
            resolve(EntitlementSalesService::class)->creditInstead($invoice, $invoice->metadata ?? [], 'message.renewal_order_terminated_credited');

            return ['status' => 'success'];
        }

        // A billing engine renewal invoice (any way it was paid: card on file, pay link, credit): its period is the renewal.
        $sub = $invoice->billing_reason === 'renewal' && $invoice->subscription_id !== null ? Subscription::find($invoice->subscription_id) : null;
        if ($sub instanceof Subscription) {
            resolve(PeriodAdvancer::class)->advance($sub, $invoice);

            return ['status' => 'success'];
        }

        new RenewController()->successRenew($invoice);

        return ['status' => 'success'];
    }

    /**
     * Extras bought for an existing order: add them, then update an active auto-renewal's amount.
     *
     * @param  array<mixed>  $metadata
     * @return array<mixed>
     */
    private function handleEntitlementPurchase(Invoice $invoice, array $metadata): array
    {
        resolve(EntitlementSalesService::class)->fulfil($invoice);
        // A gateway price change can't be rolled back: only once the payment is committed.
        DB::afterCommit(function () use ($metadata): void {
            try {
                $this->updateSubscriptionPriceIfNeeded((int) $metadata['order_id']);
            } catch (Throwable $throwable) {
                Logger::exception($throwable); // the extra is paid and applied; the next renewal charge is the one to check
            }
        });

        return ['status' => 'success'];
    }

    /**
     * An agent-change invoice raised before agents became an extra. That flow is gone (agents are
     * bought as an Agents extra now), so its payment goes to the customer's credit instead.
     *
     * @param  array<mixed>  $metadata
     * @return array<mixed>
     */
    private function creditOldAgentChange(Invoice $invoice, array $metadata): array
    {
        resolve(EntitlementSalesService::class)->creditInstead($invoice, $metadata, 'message.extra_invoice_stale_credited');

        return ['status' => 'success'];
    }

    /**
     * @param  array<mixed>  $metadata
     * @return array<mixed>
     */
    private function handleUpgradeDowngrade(Invoice $invoice, array $metadata): array
    {
        $terminatedOrderId = (int) $metadata['old_order_id'];

        // Safety net behind upgradeDowngradeCloud's one-change-per-order check: if the old
        // order was already replaced, a second paid plan-change invoice must not create another
        // order or bank the old plan's credit again. Payment is recorded; reconcile by hand.
        if (Order::whereKey($terminatedOrderId)->value('order_status') === 'Terminated') {
            Logger::exception(new RuntimeException(sprintf(
                'Plan-change invoice #%s paid for order %d, which is already Terminated — not fulfilled again; refund or apply manually.',
                $invoice->number, $terminatedOrderId
            )));

            return [];
        }

        $oldLicense = (string) $metadata['old_license'];
        $installationPath = (string) $metadata['installation_path'];
        $discount = isset($metadata['discount']) ? (float) $metadata['discount'] : null;

        $this->executeOrders($invoice, notify: false); // the plan-change email goes out instead

        $newActiveOrderId = (int) OrderInvoiceRelation::where('invoice_id', $invoice->id)
            ->latest()->value('order_id');
        $newOrder = Order::find($newActiveOrderId);
        if (! $newOrder) {
            throw new RuntimeException(sprintf('New order not found for invoice #%s after checkoutAction.', $invoice->id));
        }

        // Order::$serial_key already decrypts on access (see Order::serialKey()) —
        // decrypting it again here threw DecryptException("The payload is invalid")
        // on every upgrade/downgrade whose new order's license this loaded.
        $licenseCode = $newOrder->serial_key;
        $productId = (int) $newOrder->product;

        // Admin overrides on the old order carry over to the new one.
        $fromLicense = License::where('license_code', $oldLicense)->first();
        $toLicense = License::where('license_order_number', $newOrder->number)->first();
        if ($fromLicense && $toLicense) {
            resolve(EntitlementService::class)->carryOverrides($fromLicense, $toLicense);
        }
        // Bought extras move too (except on/off ones the new plan already includes).
        $terminatedOrder = Order::find($terminatedOrderId);
        if ($terminatedOrder) {
            resolve(EntitlementSalesService::class)->carryExtras($terminatedOrder, $newOrder, resolve(EntitlementService::class));
        }

        $cloud = new CloudExtraActivities(new Client, new FaveoCloud);
        $cloud->doTheProductUpgradeDowngrade(
            $licenseCode,
            $installationPath,
            $productId,
            $oldLicense,
            $terminatedOrderId,
            $newActiveOrderId,
            $discount,
            $invoice->currency,
        );

        $this->moveAutoRenewalToNewOrder($newActiveOrderId);

        return ['status' => 'success'];
    }

    private function executeOrders(Invoice $invoice, bool $notify = true): void
    {
        $alreadyExecuted = Order::whereIn(
            'id',
            OrderInvoiceRelation::where('invoice_id', $invoice->id)->pluck('order_id')
        )->exists();

        if (! $alreadyExecuted) {
            new OrderController()->executeOrder($invoice->id, $notify);
        }
    }

    /** Record the invoice's outstanding amount as paid via $gateway and mark it paid. Also used by admin renew. */
    public function recordPayment(Invoice $invoice, string $gateway, ?string $gatewayReference = null): ?Payment
    {
        $outstanding = $invoice->outstanding();
        $payment = null;

        if ($outstanding > 0) {
            $amount = rounding($outstanding, $invoice->currency);

            $payment = Payment::create([
                'invoice_id' => 0,
                'parent_id' => 0,
                'user_id' => $invoice->user_id,
                'amount' => $amount,
                'payment_method' => $gateway,
                'payment_status' => 'success',
                'created_at' => Date::now(),
                'currency' => $invoice->currency,
                'gateway_reference' => $gatewayReference,
            ]);
            $payment->invoices()->attach($invoice->id, ['amount' => $amount]);
        }

        // Asserted, not derived: the gateway has been paid in full, and
        // rounding() may legitimately record a hair less than was owed (it
        // rounds to whole units when the tax rule says so), which would
        // otherwise leave a paid invoice reading as partially paid.
        $invoice->update(['status' => 'success']);

        return $payment;
    }

    /**
     * After an upgrade/downgrade the new order renews the way the old one did: a customer who was
     * charged automatically stays so, with the same saved method. The old order stops billing.
     */
    private function moveAutoRenewalToNewOrder(int $newActiveOrderId): void
    {
        $termOrderId = DB::table('terminated_order_upgrade')
            ->where('upgraded_order_id', $newActiveOrderId)->value('terminated_order_id');
        $old = Subscription::where('order_id', $termOrderId)->first();
        $new = Subscription::where('order_id', $newActiveOrderId)->first();
        if (! $old instanceof Subscription || ! $new instanceof Subscription) {
            return;
        }
        if ($old->collection === 'auto' && $old->payment_method_id !== null && $new->current_period_end !== null) {
            $new->update(['collection' => 'auto', 'payment_method_id' => $old->payment_method_id]);
        }
        $order = Order::find($termOrderId);
        $order instanceof Order && resolve(SubscriptionActions::class)->closeForOrder($order);
    }

    /** The renewal price is worked out when each renewal is invoiced, so an agent change needs nothing here. */
    public function updateSubscriptionPriceIfNeeded(int $orderId): void
    {
    }
}
