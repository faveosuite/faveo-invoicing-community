<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Billing\Payments\PaymentMethod;
use App\Model\Common\Setting;
use App\Model\Common\StatusSetting;
use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Order\Order;
use App\Model\Order\OrderInvoiceRelation;
use App\Model\Payment\Plan;
use App\Model\Payment\PlanPrice;
use App\Model\Payment\TaxOption;
use App\Model\Plugin;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\User;
use Carbon\CarbonImmutable;

/** A subscription the billing engine manages: Indian customer, INR price, paid through $periodEnd. */
trait BuildsBillingSubscriptions
{
    protected function billingSetup(): void
    {
        Setting::where('id', 1)->update(['autorenewal_status' => 1, 'default_currency' => 'INR']);
        StatusSetting::query()->update(['stripe_auto_renewal' => 1, 'razorpay_auto_renewal' => 1, 'billing_reminder_days' => 7,
            'billing_retry_days' => '1,3,5', 'billing_max_attempts' => 8, 'billing_cancel_days' => 14, 'auto_renewal_grace_days' => 8]);
        Plugin::whereIn('name', ['Stripe', 'Razorpay'])->update(['status' => 1]);
        TaxOption::where('id', 1)->update(['inclusive' => 0, 'rounding' => 0]);
    }

    protected function billingSubscription(string $periodEnd = '+30 days', int $days = 30, float $price = 1000, ?User $user = null, string $collection = 'manual'): Subscription
    {
        $user ??= User::factory()->create(['country' => 'IN', 'role' => 'user', 'email' => 'c'.uniqid().'@example.com', 'mobile' => '9876543210', 'mobile_code' => '91']);
        $product = Product::factory()->create(['name' => 'Helpdesk '.uniqid()]);
        $plan = Plan::factory()->create(['product' => $product->id, 'days' => $days]);
        PlanPrice::create(['plan_id' => $plan->id, 'currency' => 'INR', 'add_price' => $price, 'renew_price' => $price, 'no_of_agents' => 0]);
        $order = Order::create(['client' => $user->id, 'product' => $product->id, 'order_status' => 'executed', 'number' => mt_rand(10000000, 99999999)]);
        $end = CarbonImmutable::parse($periodEnd)->startOfDay();
        $sub = Subscription::create(['order_id' => $order->id, 'product_id' => $product->id, 'plan_id' => $plan->id, 'user_id' => $user->id,
            'ends_at' => $end->endOfDay(), 'update_ends_at' => $end->endOfDay(), 'support_ends_at' => $end->endOfDay(),
            'billing_status' => 'active', 'collection' => $collection, 'current_period_start' => $end->subDays($days - 1)->toDateString(),
            'current_period_end' => $end->toDateString(), 'billing_anchor_day' => $end->addDay()->day]);
        $invoice = Invoice::factory()->create(['user_id' => $user->id, 'status' => 'success', 'currency' => 'INR']);
        InvoiceItem::create(['invoice_id' => $invoice->id, 'product_name' => $product->name, 'product_id' => $product->id]);
        OrderInvoiceRelation::create(['order_id' => $order->id, 'invoice_id' => $invoice->id]);

        return $sub->fresh();
    }

    /** A saved card (or mandate) on the subscription, collected automatically. */
    protected function autoCollect(Subscription $sub, string $gateway = 'stripe', array $extra = []): PaymentMethod
    {
        $method = PaymentMethod::create($extra + ['user_id' => $sub->user_id, 'gateway' => $gateway, 'type' => 'card',
            'gateway_customer_ref' => 'cus_'.uniqid(), 'gateway_method_ref' => 'pm_'.uniqid(), 'brand' => 'visa', 'last4' => '4242',
            'exp_month' => 12, 'exp_year' => (int) date('Y') + 3, 'status' => 'active', 'is_default' => true, 'off_session_capable' => true]);
        $sub->update(['collection' => 'auto', 'payment_method_id' => $method->id]);

        return $method;
    }

    /** An unpaid renewal invoice for the subscription's next period. */
    protected function renewalInvoice(Subscription $sub, float $total = 1180, ?string $due = null): Invoice
    {
        $start = $sub->current_period_end?->addDay() ?? CarbonImmutable::today();
        $invoice = Invoice::factory()->create(['user_id' => $sub->user_id, 'status' => 'pending', 'currency' => 'INR', 'grand_total' => $total,
            'is_renewed' => 1, 'subscription_id' => $sub->id, 'billing_reason' => 'renewal', 'period_start' => $start->toDateString(),
            'period_end' => $start->addDays(29)->toDateString(), 'due_date' => $due ?? $start->toDateString()]);
        InvoiceItem::create(['invoice_id' => $invoice->id, 'product_name' => 'Renewal', 'product_id' => $sub->product_id, 'plan_id' => $sub->plan_id,
            'regular_price' => $total, 'quantity' => 1, 'subtotal' => $total]);
        OrderInvoiceRelation::create(['order_id' => $sub->order_id, 'invoice_id' => $invoice->id]);

        return $invoice;
    }
}
