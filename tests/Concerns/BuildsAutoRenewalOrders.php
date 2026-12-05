<?php

namespace Tests\Concerns;

use App\Model\Common\Setting;
use App\Model\Common\StatusSetting;
use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Order\Order;
use App\Model\Order\OrderInvoiceRelation;
use App\Model\Payment\AutoRenewal;
use App\Model\Payment\Plan;
use App\Model\Payment\PlanPrice;
use App\Model\Payment\TaxOption;
use App\Model\Plugin;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\Payment\AutoRenewal\RenewalQuote;
use App\User;

/** An order that can auto-renew: Indian customer, INR price, both gateways switched on. */
trait BuildsAutoRenewalOrders
{
    protected function offerAutoRenewal(): void
    {
        Setting::where('id', 1)->update(['autorenewal_status' => 1, 'default_currency' => 'INR']);
        StatusSetting::query()->update(['stripe_auto_renewal' => 1, 'razorpay_auto_renewal' => 1]);
        Plugin::whereIn('name', ['Stripe', 'Razorpay'])->update(['status' => 1]);
        TaxOption::where('id', 1)->update(['inclusive' => 0, 'rounding' => 0]);
    }

    protected function renewableOrder(int $days = 365, float $price = 1000, ?\DateTimeInterface $expiry = null, ?User $user = null): Order
    {
        $user ??= User::factory()->create(['country' => 'IN', 'role' => 'user']);
        $product = Product::factory()->create(['name' => 'Helpdesk '.uniqid()]);
        $plan = Plan::factory()->create(['product' => $product->id, 'days' => $days]);
        PlanPrice::create(['plan_id' => $plan->id, 'currency' => 'INR', 'add_price' => $price, 'renew_price' => $price, 'no_of_agents' => 0]);
        $order = Order::create(['client' => $user->id, 'product' => $product->id, 'order_status' => 'executed', 'number' => mt_rand(10000000, 99999999)]);
        $expiry ??= now()->addMonth();
        Subscription::create(['order_id' => $order->id, 'product_id' => $product->id, 'plan_id' => $plan->id, 'user_id' => $user->id,
            'ends_at' => $expiry, 'update_ends_at' => $expiry, 'support_ends_at' => $expiry]);
        $invoice = Invoice::factory()->create(['user_id' => $user->id, 'status' => 'success', 'currency' => 'INR']);
        InvoiceItem::create(['invoice_id' => $invoice->id, 'product_name' => $product->name, 'product_id' => $product->id]);
        OrderInvoiceRelation::create(['order_id' => $order->id, 'invoice_id' => $invoice->id]);

        return $order;
    }

    /** @param array<string, mixed> $extra */
    protected function autoRenewalRow(Order $order, string $status = 'active', string $gateway = 'stripe', array $extra = []): AutoRenewal
    {
        return AutoRenewal::create($extra + ['order_id' => $order->id, 'user_id' => $order->client, 'gateway' => $gateway, 'status' => $status,
            'gateway_subscription_id' => 'sub_'.uniqid(), 'current_period_end' => now()->addMonth(),
            'quote' => (new RenewalQuote(1000, 18, 180, 0, 0, 1180, 'INR', 12, 'GST', '18%'))->toArray()]);
    }
}
