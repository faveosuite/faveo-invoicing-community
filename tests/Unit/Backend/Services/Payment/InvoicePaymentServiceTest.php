<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Services\Payment;

use App\Jobs\SendEmail;
use App\Model\Common\Setting;
use App\Model\Common\StatusSetting;
use App\Model\Order\CreditTransaction;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\OrderInvoiceRelation;
use App\Model\Order\Payment;
use App\Model\Payment\PaymentAttempt;
use App\Model\Payment\Plan;
use App\Model\Payment\Promotion;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Dto\PaymentResult;
use App\Plugins\Payment\Dto\PaymentSession;
use App\Plugins\Payment\Support\Money;
use App\Services\Payment\CreditBalanceService;
use App\Services\Payment\InvoicePaymentService;
use App\Services\Payment\PaymentService;
use App\Services\Payment\PostPaymentService;
use App\Services\Payment\UnappliedPaymentService;
use App\User;
use DB;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Mockery\MockInterface;
use Tests\DBTestCase;

class InvoicePaymentServiceTest extends DBTestCase
{
    use DatabaseTransactions;

    private InvoicePaymentService $service;

    /** @var PaymentService&MockInterface */
    private PaymentService $payments;

    /** @var PostPaymentService&MockInterface */
    private PostPaymentService $postPayment;

    /**
     * What a real gateway returns for a payment on $invoice: the invoice_id we stamped (Stripe
     * `metadata`, Razorpay `notes`) plus the amount captured in minor units and its currency.
     * Defaults to a generous amount (covers any processing fee).
     *
     * @param  array<string, mixed>  $stamp
     */
    private function captured(Invoice $invoice, string $where = 'metadata', ?int $minor = null, ?string $currency = null, array $stamp = []): array
    {
        return [
            $where => ['invoice_id' => (string) $invoice->id] + $stamp,
            'amount_received' => $minor ?? Money::toMinor((float) $invoice->grand_total * 1.1, (string) $invoice->currency),
            'currency' => strtolower($currency ?? (string) $invoice->currency),
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->payments = Mockery::mock(PaymentService::class);
        $this->payments->shouldReceive('checkoutFlow')->andReturnUsing(fn (string $g): string => strtolower($g) === 'stripe' ? 'card_element' : 'hosted_checkout');
        $this->postPayment = Mockery::mock(PostPaymentService::class);
        $this->service = new InvoicePaymentService(
            $this->payments,
            $this->postPayment,
        );
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_publishable_key_delegates_to_payment_service(): void
    {
        $this->payments->shouldReceive('publishableKey')->once()->andReturn('pk_test_123');

        $this->assertSame('pk_test_123', $this->service->publishableKey());
    }

    private function couponInvoices(): array
    {
        $promo = Promotion::create([
            'code' => 'T'.strtoupper(uniqid()), 'type' => 2, 'uses' => 1, 'value' => '10',
            'start' => now()->subDay()->toDateTimeString(), 'expiry' => now()->addDay()->toDateTimeString(),
        ]);

        return [
            $promo,
            Invoice::factory()->create(['grand_total' => 90.0, 'status' => 'pending', 'coupon_code' => $promo->code]),
            Invoice::factory()->create(['grand_total' => 90.0, 'status' => 'pending', 'coupon_code' => $promo->code]),
        ];
    }

    public function test_an_unpaid_invoice_does_not_use_up_a_coupon(): void
    {
        // QA case: coupon applied, checkout started, never paid — the code must still be usable.
        [$promo] = $this->couponInvoices();

        $this->assertFalse($promo->isUsedUp());
    }

    public function test_paying_stops_once_another_invoice_has_used_the_coupon(): void
    {
        // Two unpaid invoices hold a 1-use code; the first is paid, so the second can't start.
        [$promo, $first, $second] = $this->couponInvoices();
        $first->update(['status' => 'success']);
        $this->payments->shouldNotReceive('start', 'startCardPayment');

        $this->assertTrue($promo->isUsedUp());
        $this->expectExceptionMessageIsOrContains(__('message.usage-of-code-completed'));

        $this->service->start($second, 'Razorpay');
    }

    public function test_outstanding_returns_grand_total_when_no_payments(): void
    {
        $invoice = Invoice::factory()->create(['grand_total' => 150.0]);

        $outstanding = $this->service->outstanding($invoice);

        $this->assertEqualsWithDelta(150.0, $outstanding, 0.01);
    }

    public function test_outstanding_returns_zero_when_fully_paid(): void
    {
        $invoice = Invoice::factory()->create(['grand_total' => 100.0]);

        // A payment for the full amount, allocated to this invoice.
        Payment::create([
            'user_id' => $invoice->user_id,
            'amount' => 100.0,
            'payment_method' => 'Stripe',
            'payment_status' => 'success',
            'currency' => $invoice->currency,
        ])->invoices()->attach($invoice->id, ['amount' => 100.0]);

        $outstanding = $this->service->outstanding($invoice);

        $this->assertEqualsWithDelta(0.0, $outstanding, 0.01);
    }

    public function test_apply_credit_fulfils_free_invoice_with_no_credit_needed(): void
    {
        $invoice = Invoice::factory()->create(['grand_total' => 0.0, 'status' => 'pending']);

        $this->postPayment->shouldReceive('handle')->once()->with(Mockery::on(
            fn ($arg): bool => $arg->id === $invoice->id
        ), 'Credit Balance')->andReturn([]);

        $result = $this->service->applyCredit($invoice);

        $this->assertTrue($result['paid_in_full']);
    }

    public function test_a_failed_fulfilment_after_paying_with_credit_can_be_retried(): void
    {
        // It was marked paid before fulfilment ran, so a failure left a "paid" invoice with
        // nothing delivered and every retry skipped it as already paid.
        $user = User::factory()->create();
        $invoice = Invoice::factory()->create(['user_id' => $user->id, 'grand_total' => 90.0, 'currency' => 'USD', 'status' => 'pending']);
        resolve(CreditBalanceService::class)->grant($user->id, 'USD', 90.0, CreditTransaction::TYPE_DOWNGRADE_PRORATION);
        $this->postPayment->shouldReceive('handle')->once()->andThrow(new \Exception('cloud API down'));
        $this->postPayment->shouldReceive('handle')->once()->andReturn([]);

        try {
            $this->service->applyCredit($invoice);
            $this->fail('The fulfilment failure was swallowed.');
        } catch (\Exception $e) {
            $this->assertSame('cloud API down', $e->getMessage());
        }
        $this->assertSame('pending', strtolower((string) $invoice->fresh()->status)); // not stuck as paid
        $this->assertSame(90.0, $this->service->availableCredit($user->id, 'USD'));     // credit not spent

        $this->assertTrue($this->service->applyCredit($invoice->fresh())['paid_in_full']); // the retry fulfils
        $this->assertSame('success', strtolower((string) $invoice->fresh()->status));
    }

    public function test_apply_credit_throws_when_outstanding_and_no_credit(): void
    {
        $invoice = Invoice::factory()->create(['grand_total' => 100.0, 'status' => 'pending']);

        $this->postPayment->shouldNotReceive('handle');
        $this->expectException(\Exception::class);

        $this->service->applyCredit($invoice);
    }

    public function test_available_credit_reads_from_the_ledger_for_the_given_currency(): void
    {
        $user = User::factory()->create();
        resolve(CreditBalanceService::class)->grant(
            $user->id, 'USD', 75.0, CreditTransaction::TYPE_OVERPAYMENT
        );

        $this->assertSame(75.0, $this->service->availableCredit($user->id, 'USD'));
    }

    public function test_available_credit_does_not_leak_across_currencies(): void
    {
        $user = User::factory()->create();
        resolve(CreditBalanceService::class)->grant(
            $user->id, 'INR', 5000.0, CreditTransaction::TYPE_OVERPAYMENT
        );

        $this->assertSame(0.0, $this->service->availableCredit($user->id, 'USD'));
    }

    public function test_available_credit_excludes_unapplied_payment(): void
    {
        $user = User::factory()->create();
        resolve(UnappliedPaymentService::class)->record($user->id, 'USD', 60.0, 'cash');
        resolve(CreditBalanceService::class)->grant(
            $user->id, 'USD', 90.0, CreditTransaction::TYPE_DOWNGRADE_PRORATION
        );

        // Unapplied payment is the client's own unallocated money, not credit
        // we granted — client-facing checkout must only ever offer the real
        // ledger balance (90), never the unapplied payment on top of it.
        $this->assertSame(90.0, $this->service->availableCredit($user->id, 'USD'));
    }

    public function test_apply_credit_only_spends_ledger_credit_never_unapplied_payment(): void
    {
        $user = User::factory()->create(['role' => 'user', 'email' => 'spend-order-'.uniqid().'@test.local']);
        $invoice = Invoice::factory()->create([
            'user_id' => $user->id, 'grand_total' => 90.0, 'currency' => 'USD', 'status' => 'pending',
        ]);

        $unapplied = resolve(UnappliedPaymentService::class);
        $credit = resolve(CreditBalanceService::class);
        $unapplied->record($user->id, 'USD', 60.0, 'cash');
        $credit->grant($user->id, 'USD', 90.0, CreditTransaction::TYPE_DOWNGRADE_PRORATION);

        $this->postPayment->shouldReceive('handle')->once()->andReturn([]);

        $result = $this->service->applyCredit($invoice);

        $this->assertTrue($result['paid_in_full']);
        $this->assertSame(90.0, $invoice->fresh()->paidTotal());
        // Checkout only ever spends the real credit ledger — unapplied
        // payment is the client's own unallocated money and is never touched
        // by this flow (only admins allocate it, elsewhere).
        $this->assertSame(60.0, $unapplied->balance($user->id, 'USD'));
        $this->assertSame(0.0, $credit->balance($user->id, 'USD'));
    }

    public function test_gateways_for_returns_array(): void
    {
        $result = $this->service->gatewaysFor('USD');

        $this->assertIsArray($result);
    }

    public function test_gateways_for_returns_mapped_array_when_gateways_active(): void
    {
        // checkPaymentGateway returns an array of names → covers lines 70-71
        // This hits the real SettingsController::checkPaymentGateway which queries Plugin table
        $result = $this->service->gatewaysFor('USD');

        // Either returns an array (with or without items) — both paths are valid
        $this->assertIsArray($result);

        // If non-empty, each entry must have 'name' key (line 70-71 covered)
        foreach ($result as $gateway) {
            $this->assertArrayHasKey('name', $gateway);
        }
    }

    public function test_confirm_returns_true_for_already_paid_invoice(): void
    {
        $invoice = Invoice::factory()->create(['grand_total' => 0.0]);
        $this->payments->shouldReceive('capture')->once()->andReturn(new PaymentResult(paid: false, gateway: 'Stripe'));

        $result = $this->service->confirm($invoice, 'Stripe', []);

        $this->assertTrue($result);
    }

    public function test_confirm_returns_false_when_capture_not_paid(): void
    {
        $invoice = Invoice::factory()->create(['grand_total' => 100.0]);

        $result = new PaymentResult(paid: false, gateway: 'Stripe');
        $this->payments->shouldReceive('capture')->once()->andReturn($result);

        $outcome = $this->service->confirm($invoice, 'Stripe', []);

        $this->assertFalse($outcome);
    }

    public function test_confirm_fulfils_order_when_capture_succeeds(): void
    {
        // status explicit — the factory's default is a random pick including
        // 'success', which would make confirm()'s atomic claim (status !=
        // 'success') skip fulfilment even though no payment was ever recorded;
        // a real freshly-created invoice always starts 'pending' (CartService).
        $invoice = Invoice::factory()->create(['grand_total' => 100.0, 'processing_fee' => null, 'status' => 'pending']);

        // 'NoFeeGateway' has no DB table → ProcessingFee::percent returns 0 → covers line 155
        $result = new PaymentResult(paid: true, gateway: 'NoFeeGateway', raw: $this->captured($invoice));
        $this->payments->shouldReceive('capture')->once()->andReturn($result);
        $this->postPayment->shouldReceive('handle')->once();

        $outcome = $this->service->confirm($invoice, 'NoFeeGateway', []);

        $this->assertTrue($outcome);
    }

    /**
     * Regression test for the redirect-vs-webhook race: both call confirm()
     * independently for the same payment and can arrive close enough together
     * that both would pass every check (outstanding(), capture(),
     * referenceBelongsToInvoice()) before either had actually fulfilled
     * anything. Simulates the second (losing) caller by marking the invoice
     * 'success' directly — exactly what the first caller's atomic claim would
     * have already done by the time this one reaches it — and asserts
     * fulfilment does not run a second time.
     */
    public function test_confirm_does_not_refulfil_when_another_caller_already_claimed_it(): void
    {
        $invoice = Invoice::factory()->create(['grand_total' => 100.0, 'processing_fee' => null, 'status' => 'pending']);

        $result = new PaymentResult(paid: true, gateway: 'NoFeeGateway', raw: $this->captured($invoice));
        $this->payments->shouldReceive('capture')->once()->andReturn($result);
        $this->postPayment->shouldNotReceive('handle');

        // The "other caller" (redirect or webhook, whichever wins the real
        // race) claims the invoice first.
        DB::table('invoices')->where('id', $invoice->id)->update(['status' => 'success']);

        $outcome = $this->service->confirm($invoice, 'NoFeeGateway', []);

        $this->assertTrue($outcome);
    }

    /**
     * Regression test: a captured payment only proves the reference is real —
     * not that it was ever meant for THIS invoice. Without checking the
     * invoice_id stamped into the gateway metadata at creation time, a
     * completed payment for a cheap invoice could be replayed to fulfil a
     * different, more expensive invoice the same user owns.
     */
    public function test_confirm_rejects_payment_for_a_different_invoice(): void
    {
        // status explicit — the factory's default is a random pick including
        // 'success', which would make confirm()'s atomic claim (status !=
        // 'success') skip fulfilment even though no payment was ever recorded;
        // a real freshly-created invoice always starts 'pending' (CartService).
        $invoice = Invoice::factory()->create(['grand_total' => 100.0, 'processing_fee' => null, 'status' => 'pending']);
        $otherInvoiceId = $invoice->id + 1;

        $result = new PaymentResult(paid: true, gateway: 'NoFeeGateway', raw: ['metadata' => ['invoice_id' => (string) $otherInvoiceId]]);
        $this->payments->shouldReceive('capture')->once()->andReturn($result);
        $this->postPayment->shouldNotReceive('handle');

        $this->assertUnderReview(fn () => $this->service->confirm($invoice, 'NoFeeGateway', []));
    }

    public function test_confirm_rejects_payment_with_no_invoice_metadata_at_all(): void
    {
        // status explicit — the factory's default is a random pick including
        // 'success', which would make confirm()'s atomic claim (status !=
        // 'success') skip fulfilment even though no payment was ever recorded;
        // a real freshly-created invoice always starts 'pending' (CartService).
        $invoice = Invoice::factory()->create(['grand_total' => 100.0, 'processing_fee' => null, 'status' => 'pending']);

        $result = new PaymentResult(paid: true, gateway: 'NoFeeGateway', raw: []);
        $this->payments->shouldReceive('capture')->once()->andReturn($result);
        $this->postPayment->shouldNotReceive('handle');

        $this->assertUnderReview(fn () => $this->service->confirm($invoice, 'NoFeeGateway', []));
    }

    public function test_confirm_accepts_razorpay_notes_style_metadata(): void
    {
        // status explicit — the factory's default is a random pick including
        // 'success', which would make confirm()'s atomic claim (status !=
        // 'success') skip fulfilment even though no payment was ever recorded;
        // a real freshly-created invoice always starts 'pending' (CartService).
        $invoice = Invoice::factory()->create(['grand_total' => 100.0, 'processing_fee' => null, 'status' => 'pending']);

        $result = new PaymentResult(paid: true, gateway: 'NoFeeGateway', raw: $this->captured($invoice, 'notes'));
        $this->payments->shouldReceive('capture')->once()->andReturn($result);
        $this->postPayment->shouldReceive('handle')->once();

        $outcome = $this->service->confirm($invoice, 'NoFeeGateway', []);

        $this->assertTrue($outcome);
    }

    public function test_start_records_a_started_attempt(): void
    {
        $invoice = Invoice::factory()->create(['grand_total' => 100.0, 'currency' => 'USD']);
        $reference = 'pi_'.uniqid();
        $sent = null;
        $this->payments->shouldReceive('startCardPayment')->once()
            ->withArgs(function ($gateway, $request) use (&$sent): bool {
                $sent = $request;

                return true;
            })
            ->andReturn(new PaymentSession(gateway: 'Stripe', id: $reference, clientConfig: [], raw: []));

        $this->service->start($invoice, 'Stripe');

        // What the gateway was asked to charge (fees included), in minor units.
        $this->assertSame((int) round($sent->amount * 100), PaymentAttempt::where('gateway_reference', $reference)->value('amount_minor'));

        $this->assertDatabaseHas('payment_attempts', [
            'payable_type' => Invoice::class, 'payable_id' => $invoice->id, 'user_id' => $invoice->user_id,
            'gateway' => 'stripe', 'gateway_reference' => $reference, 'currency' => 'USD', 'status' => 'started',
        ]);
    }

    public function test_asking_stripe_twice_for_the_same_payment_keeps_one_attempt(): void
    {
        // Stripe's idempotency key returns the same PaymentIntent the second time (a second click, a reload)
        $invoice = Invoice::factory()->create(['grand_total' => 100.0, 'currency' => 'USD']);
        $reference = 'pi_'.uniqid();
        $this->payments->shouldReceive('startCardPayment')->twice()
            ->andReturn(new PaymentSession(gateway: 'Stripe', id: $reference, clientConfig: [], raw: []));

        $this->assertSame($reference, $this->service->start($invoice, 'Stripe')->id);
        $this->assertSame($reference, $this->service->start($invoice, 'Stripe')->id);

        $this->assertSame(1, PaymentAttempt::where('gateway_reference', $reference)->count());
    }

    public function test_start_delegates_to_start_card_payment_for_stripe(): void
    {
        $invoice = Invoice::factory()->create(['grand_total' => 100.0, 'currency' => 'USD']);
        $session = new PaymentSession(gateway: 'Stripe', id: 'pi_test', clientConfig: [], raw: []);

        $this->payments->shouldReceive('startCardPayment')->once()->andReturn($session);

        $result = $this->service->start($invoice, 'Stripe');

        $this->assertSame($session, $result);
    }

    public function test_confirm_applies_processing_fee_when_stripe_has_fee(): void
    {
        // Stripe has processing_fee = 2.5 in DB → covers lines 158-160
        // status explicit — the factory's default is a random pick including
        // 'success', which would make confirm()'s atomic claim (status !=
        // 'success') skip fulfilment even though no payment was ever recorded;
        // a real freshly-created invoice always starts 'pending' (CartService).
        $invoice = Invoice::factory()->create(['grand_total' => 100.0, 'processing_fee' => null, 'status' => 'pending']);

        $result = new PaymentResult(paid: true, gateway: 'Stripe', raw: $this->captured($invoice));
        $this->payments->shouldReceive('capture')->once()->andReturn($result);
        $this->postPayment->shouldReceive('handle')->once();

        $outcome = $this->service->confirm($invoice, 'Stripe', []);

        $this->assertTrue($outcome);
        // Processing fee should have been applied
        $this->assertNotNull($invoice->fresh()->processing_fee);
    }

    public function test_confirm_skips_processing_fee_when_already_applied(): void
    {
        // invoice has processing_fee already set → applyProcessingFee returns early (line 150)
        $invoice = Invoice::factory()->create(['grand_total' => 100.0, 'processing_fee' => '2%', 'status' => 'pending']);

        $result = new PaymentResult(paid: true, gateway: 'Stripe', raw: $this->captured($invoice));
        $this->payments->shouldReceive('capture')->once()->andReturn($result);
        $this->postPayment->shouldReceive('handle')->once();

        $outcome = $this->service->confirm($invoice, 'Stripe', []);

        $this->assertTrue($outcome);
    }

    /**
     * Regression test: activateAutoRenewalOptIn() used to pick only the
     * invoice's FIRST order-with-a-subscription (whereHas(...)->first()),
     * so a multi-product cart purchase only ever got auto-renewal activated
     * (and its email sent) for one product.
     */
    public function test_activate_auto_renewal_opt_in_activates_every_order_on_invoice(): void
    {
        Setting::where('id', 1)->update(['autorenewal_status' => 1]);
        StatusSetting::where('id', 1)->update(['stripe_auto_renewal' => 1]);

        $invoice = Invoice::factory()->create(['grand_total' => 100.0]);

        $product = Product::first() ?? Product::create(['name' => 'PPSvc '.uniqid()]);
        $plan = Plan::where('product', $product->id)->first() ?? Plan::create(['name' => 'PPPlan '.uniqid(), 'product' => $product->id, 'days' => 30]);

        $orderIds = [];
        foreach (range(1, 2) as $i) {
            $order = Order::create([
                'client' => $invoice->user_id,
                'product' => $product->id,
                'order_status' => 'executed',
                'number' => mt_rand(100000, 999999),
            ]);
            OrderInvoiceRelation::create(['order_id' => $order->id, 'invoice_id' => $invoice->id]);
            Subscription::create([
                'order_id' => $order->id,
                'product_id' => $product->id,
                'plan_id' => $plan->id,
                'is_subscribed' => 0,
            ]);
            $orderIds[] = $order->id;
        }

        $method = new \App\Billing\Payments\PaymentMethod(['user_id' => $invoice->user_id, 'gateway' => 'stripe']);
        $methods = Mockery::mock(\App\Billing\Payments\PaymentMethodService::class);
        $methods->shouldReceive('complete')->once()->withArgs(fn ($user, $gateway, $reference): bool => $gateway === 'Stripe' && $reference === 'pi_test_123')->andReturn($method);
        $this->app->instance(\App\Billing\Payments\PaymentMethodService::class, $methods);
        $actions = Mockery::mock(\App\Billing\Subscriptions\SubscriptionActions::class);
        $activatedOrderIds = [];
        $actions->shouldReceive('enableAuto')->times(2)->withArgs(function ($sub, $m) use (&$activatedOrderIds, $method): bool {
            $activatedOrderIds[] = $sub->order_id;

            return $m === $method;
        });
        $this->app->instance(\App\Billing\Subscriptions\SubscriptionActions::class, $actions);

        $service = new InvoicePaymentService($this->payments, $this->postPayment);

        $result = new PaymentResult(paid: true, gateway: 'Stripe', reference: 'pi_test_123');
        $this->getPrivateMethod($service, 'activateAutoRenewalOptIn', [$invoice, 'Stripe', $result]);

        sort($orderIds);
        sort($activatedOrderIds);
        $this->assertSame($orderIds, $activatedOrderIds);
    }

    public function test_mandate_covers_the_largest_renewing_product_not_the_whole_purchase(): void
    {
        $invoice = Invoice::factory()->create(['grand_total' => 26000.0, 'currency' => 'INR', 'metadata' => ['auto_renew_opt_in' => true]]);
        $product = Product::first() ?? Product::create(['name' => 'PPSvc '.uniqid()]);
        $yearly = Plan::create(['name' => 'Yearly '.uniqid(), 'product' => $product->id, 'days' => 365]);
        $perpetual = Plan::create(['name' => 'Perpetual '.uniqid(), 'product' => $product->id, 'days' => 365]);
        $perpetual->periods()->attach(\App\Model\Payment\Period::create(['name' => 'Lifetime '.uniqid(), 'days' => 365, 'kind' => \App\Model\Payment\Period::ONE_TIME])->id);
        foreach ([[$yearly, 10000], [$perpetual, 16000]] as [$plan, $subtotal]) {
            $invoice->invoiceItem()->create(['product_name' => 'X', 'regular_price' => $subtotal, 'quantity' => 1, 'subtotal' => $subtotal, 'plan_id' => $plan->id,
                'tax_name' => '', 'tax_percentage' => '', 'domain' => '']);
        }

        $request = $this->getPrivateMethod($this->service, 'invoiceRequest', [$invoice->fresh(), 'Razorpay']);

        $this->assertSame(2000000, $request->mandateMaxMinor); // ₹10,000 renews: × 2 = ₹20,000 (the ₹16,000 perpetual line never renews)
    }

    public function test_start_delegates_to_start_for_non_stripe(): void
    {
        $invoice = Invoice::factory()->create(['grand_total' => 100.0, 'currency' => 'USD']);
        $session = new PaymentSession(gateway: 'Razorpay', id: 'order_test', clientConfig: [], raw: []);

        $this->payments->shouldReceive('start')->once()->andReturn($session);

        $result = $this->service->start($invoice, 'Razorpay');

        $this->assertSame($session, $result);
    }

    public function test_paying_again_with_razorpay_reuses_the_open_order(): void
    {
        // A second Razorpay order for the same invoice is how one invoice gets paid twice.
        $invoice = $this->pendingInvoice(100.0);
        $order = 'order_'.uniqid();
        $this->payments->shouldReceive('start')->once()->andReturn(new PaymentSession('Razorpay', $order, ['order_id' => $order]));
        $this->payments->shouldReceive('resumePayment')->once()->with('Razorpay', $order, Mockery::type(\App\Plugins\Payment\Dto\PaymentRequest::class))
            ->andReturn(new PaymentSession('Razorpay', $order, ['order_id' => $order]));

        $this->service->start($invoice, 'Razorpay');
        $second = $this->service->start($invoice, 'Razorpay');

        $this->assertSame($order, $second->id);
        $this->assertSame(1, PaymentAttempt::where('payable_id', $invoice->id)->where('payable_type', Invoice::class)->count());
    }

    public function test_a_changed_amount_gets_a_new_razorpay_order(): void
    {
        $invoice = $this->pendingInvoice(100.0);
        $this->payments->shouldReceive('start')->twice()->andReturn(
            new PaymentSession('Razorpay', 'order_a_'.uniqid(), []),
            new PaymentSession('Razorpay', 'order_b_'.uniqid(), []),
        );
        $this->payments->shouldNotReceive('resumePayment');

        $this->service->start($invoice, 'Razorpay');
        $invoice->update(['grand_total' => 150.0]);
        $this->service->start($invoice->fresh(), 'Razorpay');

        $this->assertSame(2, PaymentAttempt::where('payable_id', $invoice->id)->where('payable_type', Invoice::class)->count());
    }

    // ── C3/C4: fulfil only what was actually paid; Razorpay credit really spent ──

    private function pendingInvoice(float $total, ?int $userId = null): Invoice
    {
        return Invoice::factory()->create(array_filter([
            'grand_total' => $total, 'currency' => 'USD', 'processing_fee' => null, 'status' => 'pending', 'user_id' => $userId,
        ], fn (float|int|string|null $v): bool => $v !== null));
    }

    /** The money was taken but not applied: never answered as "declined", or the customer pays again. */
    private function assertUnderReview(\Closure $confirm): void
    {
        try {
            $confirm();
        } catch (\App\Services\Payment\PaymentUnderReview) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('The payment was not held for review.');
    }

    private function refusesWith(Invoice $invoice, array $raw, array $payload = []): void
    {
        $this->payments->shouldReceive('capture')->once()->andReturn(new PaymentResult(paid: true, gateway: 'NoFeeGateway', raw: $raw));
        $this->postPayment->shouldNotReceive('handle');

        $this->assertUnderReview(fn () => $this->service->confirm($invoice, 'NoFeeGateway', $payload));
        $this->assertNotSame('success', $invoice->fresh()->status);
    }

    public function test_confirm_refuses_an_underpayment(): void
    {
        $invoice = $this->pendingInvoice(100.0);
        $this->refusesWith($invoice, $this->captured($invoice, minor: 9999)); // $99.99 of $100
    }

    public function test_confirm_refuses_a_payment_in_another_currency(): void
    {
        $invoice = $this->pendingInvoice(100.0);
        $this->refusesWith($invoice, $this->captured($invoice, minor: 1_000_000, currency: 'INR'));
    }

    public function test_confirm_refuses_when_the_gateway_reports_no_amount(): void
    {
        $invoice = $this->pendingInvoice(100.0);
        $this->refusesWith($invoice, ['metadata' => ['invoice_id' => (string) $invoice->id]]);
    }

    public function test_confirm_refuses_a_payment_opened_before_the_invoice_grew(): void
    {
        // A $10 payment opened, then the same pending invoice rebuilt at $1000 in another tab.
        $invoice = $this->pendingInvoice(10.0);
        $raw = $this->captured($invoice, minor: 1000);
        $invoice->update(['grand_total' => 1000.0]);

        $this->refusesWith($invoice->fresh(), $raw);
    }

    public function test_confirm_checks_the_invoice_as_it_is_now_not_as_loaded(): void
    {
        // The request loaded the $10 invoice, then "Place order" rebuilt it at $1000 before the
        // check ran. The check must use the locked, current row — not the stale copy.
        $loaded = $this->pendingInvoice(10.0);
        Invoice::whereKey($loaded->id)->update(['grand_total' => 1000.0]);

        $this->refusesWith($loaded, $this->captured($loaded, minor: 1000)); // the stale copy, not ->fresh()
    }

    public function test_confirm_accepts_an_exact_payment(): void
    {
        $invoice = $this->pendingInvoice(100.0);
        $this->payments->shouldReceive('capture')->once()->andReturn(new PaymentResult(paid: true, gateway: 'NoFeeGateway', raw: $this->captured($invoice, minor: 10000)));
        $this->postPayment->shouldReceive('handle')->once();

        $this->assertTrue($this->service->confirm($invoice, 'NoFeeGateway', []));
    }

    public function test_confirm_spends_razorpay_credit_stamped_in_notes(): void
    {
        $user = User::factory()->create(['email' => 'rzp-credit-'.uniqid().'@test.local']);
        resolve(CreditBalanceService::class)->grant($user->id, 'USD', 50.0, CreditTransaction::TYPE_OVERPAYMENT);
        $invoice = $this->pendingInvoice(100.0, $user->id);

        // Razorpay returns our metadata as `notes`, values stringified; it charged the other $50.
        $raw = $this->captured($invoice, 'notes', minor: 5000, stamp: ['credit_applied' => '50']);
        $this->payments->shouldReceive('capture')->once()->andReturn(new PaymentResult(paid: true, gateway: 'NoFeeGateway', raw: $raw));
        $this->postPayment->shouldReceive('handle')->once();

        $this->assertTrue($this->service->confirm($invoice, 'NoFeeGateway', []));
        $this->assertSame(0.0, $this->service->availableCredit($user->id, 'USD')); // the 50 was really spent
    }

    public function test_confirm_ignores_a_credit_amount_sent_by_the_browser(): void
    {
        $user = User::factory()->create(['email' => 'rzp-credit-'.uniqid().'@test.local']);
        resolve(CreditBalanceService::class)->grant($user->id, 'USD', 50.0, CreditTransaction::TYPE_OVERPAYMENT);
        $invoice = $this->pendingInvoice(100.0, $user->id);

        // Payment opened WITHOUT credit, only $50 paid, browser claims credit_applied=50.
        $this->refusesWith($invoice, $this->captured($invoice, minor: 5000), ['credit_applied' => 50]);
        $this->assertSame(50.0, $this->service->availableCredit($user->id, 'USD'));
    }

    // ── One "charge succeeded" path: duplicates and mismatches are held for review ──

    private function paidWith(Invoice $invoice, string $reference): void
    {
        app(PostPaymentService::class)->recordPayment($invoice, 'Stripe', $reference);
    }

    private function attemptFor(Invoice $invoice, string $reference): PaymentAttempt
    {
        return PaymentAttempt::create([
            'payable_type' => Invoice::class, 'payable_id' => $invoice->id, 'user_id' => $invoice->user_id,
            'gateway' => 'nofeegateway', 'gateway_reference' => $reference, 'amount_minor' => 10000, 'currency' => 'USD',
        ]);
    }

    private function reviewMailsOn(): void
    {
        Queue::fake();
        Setting::where('id', 1)->update(['sending_status' => 1, 'company_email' => 'admin@test.local']);
        \App\Model\Notify\NotifyTemplate::for('payment_under_review')
            || (new \Database\Seeders\v4_0_2_8_RC_1\DatabaseSeeder)->paymentUnderReviewEmailTemplate();
    }

    public function test_second_charge_for_paid_invoice_goes_to_review_not_fulfilment(): void
    {
        $this->reviewMailsOn();
        $invoice = $this->pendingInvoice(100.0);
        $this->paidWith($invoice, 'pi_1');
        $attempt = $this->attemptFor($invoice, 'pi_2');
        $this->payments->shouldReceive('capture')->once()->andReturn(new PaymentResult(paid: true, gateway: 'NoFeeGateway', reference: 'pi_2', raw: $this->captured($invoice, minor: 10000)));
        $this->postPayment->shouldNotReceive('handle');

        $this->assertUnderReview(fn () => $this->service->confirm($invoice, 'NoFeeGateway', ['payment_intent' => 'pi_2']));

        $this->assertSame([PaymentAttempt::NEEDS_REVIEW, 'duplicate_payment'], [$attempt->fresh()->status, $attempt->fresh()->status_reason]);
        Queue::assertPushed(SendEmail::class, 2); // admin + customer
    }

    public function test_a_review_already_flagged_is_not_emailed_again(): void
    {
        $this->reviewMailsOn();
        $invoice = $this->pendingInvoice(100.0);
        $this->paidWith($invoice, 'pi_1');
        $this->attemptFor($invoice, 'pi_2');
        $this->payments->shouldReceive('capture')->twice()->andReturn(new PaymentResult(paid: true, gateway: 'NoFeeGateway', reference: 'pi_2', raw: $this->captured($invoice, minor: 10000)));
        $this->postPayment->shouldNotReceive('handle');

        $this->assertUnderReview(fn () => $this->service->confirm($invoice, 'NoFeeGateway', []));
        $this->assertUnderReview(fn () => $this->service->confirm($invoice, 'NoFeeGateway', [], verifiedWebhook: true));

        Queue::assertPushed(SendEmail::class, 2);
    }

    public function test_invoice_paid_before_charge_ids_were_stored_is_not_flagged(): void
    {
        $this->reviewMailsOn();
        $invoice = $this->pendingInvoice(100.0);
        app(PostPaymentService::class)->recordPayment($invoice, 'NoFeeGateway'); // pre-deploy row: no gateway_reference
        $this->payments->shouldReceive('capture')->once()->andReturn(new PaymentResult(paid: true, gateway: 'NoFeeGateway', reference: 'pi_old', raw: $this->captured($invoice, minor: 10000)));
        $this->postPayment->shouldNotReceive('handle');

        $this->assertTrue($this->service->confirm($invoice, 'NoFeeGateway', []));
        Queue::assertNotPushed(SendEmail::class);
    }

    public function test_reconfirming_the_charge_that_paid_returns_true_without_review(): void
    {
        $this->reviewMailsOn();
        $invoice = $this->pendingInvoice(100.0);
        $this->paidWith($invoice, 'pi_1');
        $this->payments->shouldReceive('capture')->once()->andReturn(new PaymentResult(paid: true, gateway: 'NoFeeGateway', reference: 'pi_1', raw: $this->captured($invoice, minor: 10000)));
        $this->postPayment->shouldNotReceive('handle');

        $this->assertTrue($this->service->confirm($invoice, 'NoFeeGateway', []));
        Queue::assertNotPushed(SendEmail::class);
    }

    public function test_short_amount_goes_to_review_and_alerts(): void
    {
        $this->reviewMailsOn();
        $invoice = $this->pendingInvoice(100.0);
        $attempt = $this->attemptFor($invoice, 'pi_short');
        $this->refusesWith($invoice, $this->captured($invoice, minor: 9999) + ['id' => 'pi_short']);

        $this->assertSame('amount_short', $attempt->fresh()->status_reason);
        Queue::assertPushed(SendEmail::class, 2);
    }

    public function test_wrong_currency_goes_to_review(): void
    {
        $invoice = $this->pendingInvoice(100.0);
        $attempt = $this->attemptFor($invoice, 'pi_inr');
        $this->refusesWith($invoice, $this->captured($invoice, minor: 1_000_000, currency: 'INR') + ['id' => 'pi_inr']);

        $this->assertSame('currency_mismatch', $attempt->fresh()->status_reason);
    }

    public function test_foreign_reference_goes_to_review(): void
    {
        $invoice = $this->pendingInvoice(100.0);
        $attempt = $this->attemptFor($invoice, 'pi_other');
        $this->refusesWith($invoice, ['id' => 'pi_other', 'metadata' => ['invoice_id' => (string) ($invoice->id + 1)], 'amount_received' => 10000, 'currency' => 'usd']);

        $this->assertSame('reference_mismatch', $attempt->fresh()->status_reason);
    }

    public function test_partial_credit_plus_gateway_is_fulfilled_not_short(): void
    {
        $user = \App\User::factory()->create(['email' => 'credit-'.uniqid().'@test.local']);
        app(\App\Services\Payment\CreditBalanceService::class)->grant($user->id, 'USD', 40.0, \App\Model\Order\CreditTransaction::TYPE_OVERPAYMENT);
        $invoice = $this->pendingInvoice(100.0, $user->id);
        $this->payments->shouldReceive('capture')->once()->andReturn(new PaymentResult(paid: true, gateway: 'NoFeeGateway', reference: 'pi_c', raw: $this->captured($invoice, minor: 6000, stamp: ['credit_applied' => '40'])));
        $this->postPayment->shouldReceive('handle')->once();

        $this->assertSame('fulfilled', $this->service->applyPayment($invoice, 'NoFeeGateway', $this->payments->capture('NoFeeGateway', []), 'browser'));
    }

    public function test_success_marks_attempt_succeeded_and_passes_reference_to_fulfilment(): void
    {
        $invoice = $this->pendingInvoice(100.0);
        $attempt = $this->attemptFor($invoice, 'order_9');
        $this->payments->shouldReceive('capture')->once()->andReturn(new PaymentResult(paid: true, gateway: 'NoFeeGateway', reference: 'pay_9', raw: $this->captured($invoice, minor: 10000) + ['id' => 'order_9']));
        $this->postPayment->shouldReceive('handle')->once()->with(Mockery::type(Invoice::class), 'NoFeeGateway', 'pay_9');

        $this->assertTrue($this->service->confirm($invoice, 'NoFeeGateway', []));

        $this->assertSame([PaymentAttempt::SUCCEEDED, 'pay_9'], [$attempt->fresh()->status, $attempt->fresh()->gateway_charge_id]);
    }

    // ── The gateway's webhook mode (no signature check) can't be switched on by request data ──

    public function test_request_data_cannot_switch_on_webhook_mode(): void
    {
        $invoice = $this->pendingInvoice(100.0);
        $this->payments->shouldReceive('capture')->once()
            ->withArgs(fn ($gateway, $payload): bool => $payload['is_webhook'] === false)
            ->andReturn(new PaymentResult(paid: false, gateway: 'Razorpay'));

        $this->assertFalse($this->service->confirm($invoice, 'Razorpay', ['razorpay_payment_id' => 'pay_x', 'is_webhook' => true]));
    }

    public function test_only_the_verified_webhook_runs_in_webhook_mode(): void
    {
        $invoice = $this->pendingInvoice(100.0);
        $this->payments->shouldReceive('capture')->once()
            ->withArgs(fn ($gateway, $payload): bool => $payload['is_webhook'] === true)
            ->andReturn(new PaymentResult(paid: false, gateway: 'Razorpay'));

        $this->assertFalse($this->service->confirm($invoice, 'Razorpay', ['razorpay_payment_id' => 'pay_x'], verifiedWebhook: true));
    }
}
