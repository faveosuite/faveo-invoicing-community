<?php

namespace App\Services\Payment;

use App\Events\OrderPlacedEvent;
use App\Http\Controllers\Order\OrderController;
use App\Http\Controllers\Order\RenewController;
use App\Http\Controllers\Tenancy\CloudExtraActivities;
use App\Http\Controllers\Tenancy\TenantController;
use App\Model\Cart\Cart;
use App\Model\Common\FaveoCloud;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\OrderInvoiceRelation;
use App\Model\Order\Payment;
use App\Model\Payment\AutoRenewal;
use App\Model\Payment\Plan;
use App\Services\Payment\AutoRenewal\AutoRenewalManager;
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
        $this->recordPayment($invoice, $gateway, $gatewayReference);

        $metadata = $invoice->metadata ?? [];

        $result = match ($invoice->type) {
            'agent_alteration' => $this->handleAgentAlteration($invoice, $metadata),
            'upgrade_downgrade' => $this->handleUpgradeDowngrade($invoice, $metadata),
            'renewal' => $this->handleRenewal($invoice),
            default => $this->handlePurchase($invoice, $gateway),
        };

        if ($invoice->grand_total && emailSendingStatus()) {
            /** @var User $user */
            $user = User::find($invoice->user_id);
            $productNames = $invoice->invoiceItem()->pluck('product_name')->implode(', ');
            self::sendPaymentSuccessMailtoAdmin($invoice, (float) $invoice->grand_total, $user, $productNames);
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
        new RenewController()->successRenew($invoice);

        return ['status' => 'success'];
    }

    /**
     * @param  array<mixed>  $metadata
     * @return array<mixed>
     */
    private function handleAgentAlteration(Invoice $invoice, array $metadata): array
    {
        $cloud = new CloudExtraActivities(new Client, new FaveoCloud);

        if ($metadata['agent_increase_date'] ?? false) {
            new RenewController()->successRenew($invoice);
        }

        // The tenant verifies the new license code against billing on a separate
        // connection, so the rewrite must be committed first — same reason as
        // provisionCloudTenantAfterCommit(). Otherwise it sees "license not found"
        // and the change is reverted.
        DB::afterCommit(fn () => $cloud->doTheAgentAltering(
            $metadata['new_agents'],
            $metadata['old_license'],
            $metadata['order_id'],
            $metadata['installation_path'],
            $metadata['product_id'],
        ));

        $this->updateSubscriptionPriceIfNeeded((int) $metadata['order_id']);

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

        $this->executeOrders($invoice);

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

    private function executeOrders(Invoice $invoice): void
    {
        $alreadyExecuted = Order::whereIn(
            'id',
            OrderInvoiceRelation::where('invoice_id', $invoice->id)->pluck('order_id')
        )->exists();

        if (! $alreadyExecuted) {
            new OrderController()->executeOrder($invoice->id);
        }
    }

    /** Record the invoice's outstanding amount as paid via $gateway and mark it paid. Also used by admin renew. */
    public function recordPayment(Invoice $invoice, string $gateway, ?string $gatewayReference = null): void
    {
        $outstanding = $invoice->outstanding();

        if ($outstanding > 0) {
            $amount = rounding($outstanding, $invoice->currency);

            Payment::create([
                'invoice_id' => 0,
                'parent_id' => 0,
                'user_id' => $invoice->user_id,
                'amount' => $amount,
                'payment_method' => $gateway,
                'payment_status' => 'success',
                'created_at' => Date::now(),
                'currency' => $invoice->currency,
                'gateway_reference' => $gatewayReference,
            ])->invoices()->attach($invoice->id, ['amount' => $amount]);
        }

        // Asserted, not derived: the gateway has been paid in full, and
        // rounding() may legitimately record a hair less than was owed (it
        // rounds to whole units when the tax rule says so), which would
        // otherwise leave a paid invoice reading as partially paid.
        $invoice->update(['status' => 'success']);
    }

    /** After an upgrade/downgrade the new order gets a replacement auto-renewal (design 11.1). */
    private function moveAutoRenewalToNewOrder(int $newActiveOrderId): void
    {
        $termOrderId = DB::table('terminated_order_upgrade')
            ->where('upgraded_order_id', $newActiveOrderId)->value('terminated_order_id');
        $terminatedOrder = Order::find($termOrderId);
        $newOrder = Order::find($newActiveOrderId);
        if ($terminatedOrder instanceof Order && $newOrder instanceof Order && AutoRenewal::liveFor($terminatedOrder->id)) {
            resolve(AutoRenewalManager::class)->replaceForPlanChange($terminatedOrder, $newOrder);
        }
    }

    /** An agent change moves the next charge: reprice the order's live auto-renewal now. */
    private function updateSubscriptionPriceIfNeeded(int $orderId): void
    {
        $row = AutoRenewal::liveFor($orderId);
        if ($row && $row->status?->isLive()) {
            resolve(AutoRenewalManager::class)->reprice($row);
        }
    }
}
