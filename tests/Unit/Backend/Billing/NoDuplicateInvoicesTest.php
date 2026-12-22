<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing;

use App\Billing\Invoicing\NotRenewable;
use App\Billing\Invoicing\RenewalInvoiceGenerator;
use App\Http\Middleware\Install;
use App\Http\Middleware\VerifyCsrfToken;
use App\License\Models\Installation;
use App\License\Models\License;
use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Order\Order;
use App\Model\Order\Payment;
use App\Model\Payment\Plan;
use App\Model\Payment\PlanPrice;
use App\Model\Product\Subscription;
use App\Services\Payment\PostPaymentService;
use App\Services\Payment\ProcessingFee;
use App\Services\Tax\TaxService;
use App\User;
use Illuminate\Support\Collection;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\DBTestCase;

/** Issue 4338: doing the same thing twice must not bill or extend twice. */
class NoDuplicateInvoicesTest extends DBTestCase
{
    use BuildsBillingSubscriptions;

    private Subscription $sub;

    protected function setUp(): void
    {
        parent::setUp();
        $this->billingSetup();
        ProcessingFee::store('stripe', 2);
        $this->app->instance(TaxService::class, Mockery::mock(TaxService::class, ['legacyCondition' => ['name' => 'GST', 'value' => '0%']]));
        $this->sub = $this->billingSubscription('2027-01-30');
        $this->withoutMiddleware([Install::class, VerifyCsrfToken::class]); // SaveFormOnce stays on: it is under test
    }

    /** @return Collection<int, Invoice> */
    private function renewals(string $status = 'pending'): Collection
    {
        return Invoice::whereHas('orders', fn ($q) => $q->where('orders.id', $this->sub->order_id))->where('is_renewed', 1)->where('status', $status)->orderBy('id')->get();
    }

    /** @param array<string, mixed> $extra */
    private function adminRenew(string $key, array $extra = []): TestResponse
    {
        return $this->postJson("/admin/renew/{$this->sub->order_id}", $extra + ['plan' => $this->sub->plan_id, 'payment_method' => 'cash', 'cost' => 1000], ['X-Form-Key' => $key]);
    }

    private function clientRenews(?int $plan = null): int
    {
        $this->actingAs(User::findOrFail($this->sub->user_id));

        return (int) $this->postJson("/client/renew/{$this->sub->id}", ['plan' => $plan ?? $this->sub->plan_id])->assertOk()->json('data.invoice_id');
    }

    private function otherPlan(): Plan
    {
        $plan = Plan::factory()->create(['product' => $this->sub->product_id, 'days' => 30]);
        PlanPrice::create(['plan_id' => $plan->id, 'currency' => 'INR', 'add_price' => 5000, 'renew_price' => 5000, 'no_of_agents' => 0]);

        return $plan;
    }

    public function test_renew_clicked_twice_renews_once(): void
    {
        $this->getLoggedInUser('admin');
        $key = bin2hex(random_bytes(16));

        $this->adminRenew($key)->assertOk();
        $end = (string) $this->sub->fresh()->ends_at;
        $this->adminRenew($key)->assertOk();

        $this->assertCount(1, $this->renewals('success'));
        $this->assertSame(1, Payment::where('user_id', $this->sub->user_id)->count());
        $this->assertSame($end, (string) $this->sub->fresh()->ends_at);
    }

    public function test_renewing_again_from_a_new_page_asks_first_then_allows_it(): void
    {
        $this->getLoggedInUser('admin');
        $this->adminRenew(bin2hex(random_bytes(16)))->assertOk();

        $key = bin2hex(random_bytes(16));
        $asked = $this->adminRenew($key)->assertStatus(409)->assertJsonPath('data.confirm_renew_again', true);
        $this->assertStringContainsString((string) $this->renewals('success')->sole()->number, $asked->json('message'));

        $this->adminRenew($key, ['renew_again' => true])->assertOk();
        $this->assertCount(2, $this->renewals('success'));
    }

    public function test_an_older_renewal_does_not_ask(): void
    {
        $this->getLoggedInUser('admin');
        $this->adminRenew(bin2hex(random_bytes(16)))->assertOk();
        $old = $this->renewals('success')->sole();
        Invoice::whereKey($old->id)->update(['created_at' => now()->subDays(2)]);
        Payment::where('user_id', $this->sub->user_id)->update(['created_at' => now()->subDays(2)]);

        $this->adminRenew(bin2hex(random_bytes(16)))->assertOk();
    }

    public function test_a_payment_with_no_invoice_saved_twice_is_one_payment(): void
    {
        $this->getLoggedInUser('admin');
        $key = ['X-Form-Key' => bin2hex(random_bytes(16))];
        $data = ['payment_date' => '2026-12-20', 'payment_method' => 'cash', 'totalAmt' => 100, 'currency' => 'INR', 'invoiceChecked' => [], 'invoiceAmount' => []];

        $this->postJson("/newMultiplePayment/receive/{$this->sub->user_id}", $data, $key)->assertOk();
        $this->postJson("/newMultiplePayment/receive/{$this->sub->user_id}", $data, $key)->assertOk();

        $this->assertSame(1, Payment::where('user_id', $this->sub->user_id)->count());
    }

    public function test_an_admin_invoice_saved_twice_is_one_invoice(): void
    {
        $this->getLoggedInUser('admin');
        $key = ['X-Form-Key' => bin2hex(random_bytes(16))];
        $before = Invoice::where('user_id', $this->sub->user_id)->count();
        $data = ['user' => $this->sub->user_id, 'product' => $this->sub->product_id, 'plan' => $this->sub->plan_id, 'price' => '1000', 'quantity' => 1, 'date' => '2026-12-22'];

        $this->postJson('/generate/invoice', $data, $key)->assertOk();
        $this->postJson('/generate/invoice', $data, $key)->assertOk();

        $this->assertSame($before + 1, Invoice::where('user_id', $this->sub->user_id)->count());
    }

    public function test_billing_run_uses_the_invoice_the_customer_already_made(): void
    {
        $id = $this->clientRenews();

        $invoice = resolve(RenewalInvoiceGenerator::class)->createFor($this->sub->fresh());

        $this->assertSame($id, $invoice->id);
        $this->assertSame([$this->sub->id, 'renewal', '2027-01-31'], [$invoice->subscription_id, $invoice->billing_reason, $invoice->period_start->toDateString()]);
        $this->assertCount(1, $this->renewals());

        resolve(PostPaymentService::class)->handle($invoice, 'Stripe', 'ref1');
        $this->assertCount(0, $this->renewals());
        $this->assertSame($invoice->period_end->toDateString(), $this->sub->fresh()->current_period_end->toDateString());
    }

    public function test_the_customers_invoice_carries_the_gateway_fee_when_charged_automatically(): void
    {
        $this->clientRenews();
        $this->autoCollect($this->sub);

        $invoice = resolve(RenewalInvoiceGenerator::class)->createFor($this->sub->fresh());

        $this->assertSame([1020.0, '2%'], [(float) $invoice->grand_total, $invoice->processing_fee]);
    }

    public function test_an_unpaid_renewal_for_another_plan_is_cancelled(): void
    {
        $id = $this->clientRenews($this->otherPlan()->id);

        $invoice = resolve(RenewalInvoiceGenerator::class)->createFor($this->sub->fresh());

        $this->assertNotSame($id, $invoice->id);
        $this->assertSame('void', Invoice::findOrFail($id)->getRawOriginal('status'));
        $this->assertSame([$invoice->id], $this->renewals()->pluck('id')->all());
    }

    public function test_another_plans_invoice_with_money_on_it_is_left_alone(): void
    {
        $invoice = Invoice::findOrFail($this->clientRenews($this->otherPlan()->id));
        $payment = Payment::create(['invoice_id' => 0, 'parent_id' => 0, 'user_id' => $this->sub->user_id, 'amount' => 10, 'amt_to_credit' => 0, 'payment_method' => 'cash', 'payment_status' => 'success', 'currency' => 'INR']);
        $payment->invoices()->attach($invoice->id, ['amount' => 10]);
        $invoice->refreshStatus();

        try {
            resolve(RenewalInvoiceGenerator::class)->createFor($this->sub->fresh());
            $this->fail('A second invoice was made.');
        } catch (NotRenewable) {
            $this->assertNotSame('void', strtolower((string) $invoice->fresh()->getRawOriginal('status')));
        }
    }

    public function test_a_cancelled_invoice_does_not_block_renewing(): void
    {
        $invoice = Invoice::findOrFail($this->clientRenews());
        $order = Order::findOrFail($this->sub->order_id);
        $this->assertNotNull($order->latestUnpaidInvoice());

        $invoice->update(['status' => 'void']);

        $this->assertNull($order->latestUnpaidInvoice());
        $this->assertNotSame($invoice->id, $this->clientRenews());
    }

    public function test_the_renew_link_makes_one_unpaid_invoice(): void
    {
        $order = Order::findOrFail($this->sub->order_id);
        $domain = 'zq'.uniqid().'.example.com';
        $code = strtoupper(bin2hex(random_bytes(8)));
        (new License)->forceFill(['license_code' => $code, 'license_order_number' => $order->number, 'product_id' => $this->sub->product_id, 'user_id' => $this->sub->user_id])->save();
        (new Installation)->forceFill(['license_code' => $code, 'product_id' => $this->sub->product_id, 'installation_path' => $domain, 'installation_domain' => $domain])->save();
        InvoiceItem::whereHas('invoice', fn ($q) => $q->where('user_id', $this->sub->user_id))->update(['plan_id' => $this->sub->plan_id]);

        foreach ([1, 2, 3] as $_) {
            $this->assertStringContainsString('my-invoices', (string) $this->postJson('/renewurl', ['domain' => $domain])->assertOk()->getContent());
        }

        $this->assertCount(1, $this->renewals());
    }
}
