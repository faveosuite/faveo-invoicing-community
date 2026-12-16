<?php

namespace Tests\Unit\Backend\Services\Payment\AutoRenewal;

use App\Enums\AutoRenewalStatus;
use App\Model\Order\Order;
use App\Model\Payment\AutoRenewal;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Dto\SubscriptionRequest;
use App\Plugins\Payment\Dto\SubscriptionResult;
use App\Plugins\Payment\Dto\SubscriptionSnapshot;
use App\Plugins\Payment\Exceptions\PaymentException;
use App\Services\Payment\AutoRenewal\AutoRenewalManager;
use App\Services\Payment\AutoRenewal\AutoRenewalNotifier;
use App\Services\Payment\AutoRenewal\RenewalReconciler;
use App\User;
use InvalidArgumentException;
use Mockery;
use Tests\Concerns\BuildsAutoRenewalOrders;
use Tests\DBTestCase;
use Tests\Fakes\FakeSubscriptionGateway;

class AutoRenewalManagerEnableTest extends DBTestCase
{
    use BuildsAutoRenewalOrders;

    private FakeSubscriptionGateway $stripe;

    private \Mockery\MockInterface $notifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->offerAutoRenewal();
        $this->stripe = FakeSubscriptionGateway::install('Stripe');
        $this->notifier = Mockery::spy(AutoRenewalNotifier::class);
        $this->app->instance(AutoRenewalNotifier::class, $this->notifier);
    }

    private function manager(): AutoRenewalManager
    {
        return resolve(AutoRenewalManager::class);
    }

    private function owner(Order $order): User
    {
        return User::findOrFail($order->client);
    }

    private function row(Order $order): AutoRenewal
    {
        return AutoRenewal::where('order_id', $order->id)->latest('id')->firstOrFail();
    }

    private function expiryTs(Order $order): int
    {
        return (int) AutoRenewalManager::expiry(Subscription::where('order_id', $order->id)->first())?->getTimestamp();
    }

    public function test_expiry_is_the_subscription_end_not_an_earlier_updates_end(): void
    {
        $sub = new Subscription(['ends_at' => '2027-12-01 00:00:00', 'update_ends_at' => '2027-03-01 00:00:00']);
        $this->assertSame('2027-12-01', AutoRenewalManager::expiry($sub)?->toDateString());

        $lifetime = new Subscription(['ends_at' => null, 'update_ends_at' => '2027-03-01 00:00:00']);
        $this->assertSame('2027-03-01', AutoRenewalManager::expiry($lifetime)?->toDateString());
    }

    public function test_enable_with_approval_creates_setting_up_row_and_returns_approval(): void
    {
        $order = $this->renewableOrder();

        $approval = $this->manager()->enable($order, $this->owner($order), 'stripe');

        $this->assertSame('stripe_setup_intent', $approval?->type);
        $row = $this->row($order);
        $this->assertSame(AutoRenewalStatus::SettingUp, $row->status);
        $this->assertNotNull($row->gateway_subscription_id);
        $this->assertNotNull($row->quote);
        /** @var SubscriptionRequest $request */
        $request = $this->stripe->callsTo('createSubscription')[0][0];
        $this->assertSame($this->expiryTs($order), $request->firstChargeAt);
        $this->assertSame(12, $request->intervalMonths);
        $this->assertSame((string) $row->id, (string) $request->metadata['auto_renewal_id']);
        $this->assertSame((int) round($row->quote['total'] * 100), $request->amountMinor);
    }

    public function test_enable_without_approval_is_active_at_once(): void
    {
        $order = $this->renewableOrder();
        $this->stripe->createResults = [new SubscriptionResult('Stripe', 'sub_ok', 'active', [], null, $this->expiryTs($order), 'cus_1', 'price_1')];

        $this->assertNull($this->manager()->enable($order, $this->owner($order), 'stripe'));

        $this->assertSame(AutoRenewalStatus::Active, $this->row($order)->status);
        $this->assertSame(1, (int) Subscription::where('order_id', $order->id)->value('is_subscribed'));
    }

    public function test_enable_twice_resumes_the_same_setup(): void
    {
        $order = $this->renewableOrder();
        $first = $this->manager()->enable($order, $this->owner($order), 'stripe');

        $second = $this->manager()->enable($order, $this->owner($order), 'stripe');

        $this->assertSame($first?->reference, $second?->reference);
        $this->assertCount(1, $this->stripe->callsTo('createSubscription'));
        $this->assertSame(1, AutoRenewal::where('order_id', $order->id)->count());
    }

    public function test_enable_refused_within_two_days_of_expiry(): void
    {
        $order = $this->renewableOrder(expiry: now()->addDay());

        $this->expectException(InvalidArgumentException::class);
        $this->manager()->enable($order, $this->owner($order), 'stripe');
    }

    public function test_confirm_applies_the_snapshot_without_waiting_for_the_webhook(): void
    {
        $order = $this->renewableOrder();
        $this->manager()->enable($order, $this->owner($order), 'stripe');
        $subId = (string) $this->row($order)->gateway_subscription_id;
        $this->stripe->snapshots[$subId] = new SubscriptionSnapshot($subId, 'active', $this->expiryTs($order), 'Visa •••• 4242');

        $row = $this->manager()->confirm($order);

        $this->assertSame(AutoRenewalStatus::Active, $row->status);
    }

    public function test_confirm_after_the_webhook_already_activated_succeeds(): void
    {
        // The webhook can win the race with the browser's confirm call; the customer must not see an error.
        $order = $this->renewableOrder();
        $this->manager()->enable($order, $this->owner($order), 'stripe');
        $this->row($order)->update(['status' => AutoRenewalStatus::Active]);

        $this->assertSame(AutoRenewalStatus::Active, $this->manager()->confirm($order)->status);
    }

    public function test_opt_in_needing_approval_emails_finish_setup_link(): void
    {
        $order = $this->renewableOrder();

        $this->manager()->optIn($order, $this->owner($order), 'stripe', 'pi_123');

        $this->assertSame('pi_123', $this->stripe->callsTo('createSubscription')[0][0]->paymentMethodReference);
        $this->notifier->shouldHaveReceived('finishSetup')->once();
        $this->assertSame(AutoRenewalStatus::SettingUp, $this->row($order)->status);
    }

    public function test_opt_in_for_ineligible_plan_emails_why(): void
    {
        $order = $this->renewableOrder(days: 45);

        $this->manager()->optIn($order, $this->owner($order), 'stripe', 'pi_123');

        $this->notifier->shouldHaveReceived('notStarted')->with(Mockery::any(), "This plan's length can't renew automatically.")->once();
        $this->assertSame([], $this->stripe->callsTo('createSubscription'));
    }

    public function test_opt_in_never_throws(): void
    {
        $order = $this->renewableOrder();
        $this->stripe->failNext = new PaymentException('Stripe is down');

        $this->manager()->optIn($order, $this->owner($order), 'stripe', 'pi_123');

        $this->assertSame(0, AutoRenewal::where('order_id', $order->id)->count());
        $this->notifier->shouldHaveReceived('admin')->once();
    }

    public function test_three_year_plan_saves_method_now_and_reconciler_creates_later(): void
    {
        $order = $this->renewableOrder(days: 1095, expiry: now()->addDays(1095));

        $approval = $this->manager()->enable($order, $this->owner($order), 'stripe');

        $this->assertSame('seti_change', $approval?->reference);
        $this->assertSame([], $this->stripe->callsTo('createSubscription'));

        $row = $this->manager()->confirm($order, ['setup_intent' => 'seti_change']);
        $this->assertSame(AutoRenewalStatus::Active, $row->status);
        $this->assertSame('pm_new', $row->gateway_payment_method_id);
        $this->assertNull($row->gateway_subscription_id);

        $this->travelTo(now()->addDays(1095 - 700));
        $this->stripe->createResults = [new SubscriptionResult('Stripe', 'sub_late', 'active', [], null, $this->expiryTs($order), 'cus_fake', 'price_1')];
        resolve(RenewalReconciler::class)->run();

        $this->assertCount(1, $this->stripe->callsTo('createSubscription'));
        $this->assertSame('pm_new', $this->stripe->callsTo('createSubscription')[0][0]->paymentMethodReference);
        $this->assertSame('sub_late', $row->fresh()->gateway_subscription_id);
        $this->assertSame(AutoRenewalStatus::Active, $row->fresh()->status);
    }

    public function test_three_year_plan_opt_in_reuses_the_checkout_card(): void
    {
        $order = $this->renewableOrder(days: 1095, expiry: now()->addDays(1095));

        $this->manager()->optIn($order, $this->owner($order), 'stripe', 'pi_checkout');

        $this->assertSame([], $this->stripe->callsTo('startPaymentMethodChange')); // not asked for the card again
        $this->assertSame([AutoRenewalStatus::Active, 'pi_checkout'], [$this->row($order)->status, $this->row($order)->gateway_payment_method_id]);
        $this->notifier->shouldNotHaveReceived('finishSetup');
    }

    public function test_three_year_setup_left_unconfirmed_by_the_browser_is_finished_by_the_reconciler(): void
    {
        $order = $this->renewableOrder(days: 1095, expiry: now()->addDays(1095));
        $this->manager()->enable($order, $this->owner($order), 'stripe'); // card saved at Stripe, then the tab closed

        $this->travel(11)->minutes();
        resolve(RenewalReconciler::class)->run();

        $this->assertSame([AutoRenewalStatus::Active, 'pm_new'], [$this->row($order)->status, $this->row($order)->gateway_payment_method_id]);
        $this->assertSame('seti_change', $this->stripe->callsTo('completePaymentMethodChange')[0][0]);
    }

    public function test_long_plan_card_needing_the_bank_again_is_fixed_by_changing_the_card(): void
    {
        $order = $this->renewableOrder(days: 1095, expiry: now()->addDays(1095));
        $this->manager()->enable($order, $this->owner($order), 'stripe');
        $row = $this->manager()->confirm($order, ['setup_intent' => 'seti_change']);
        $this->stripe->createResults = [new SubscriptionResult('Stripe', 'sub_late', 'active', [], new \App\Plugins\Payment\Dto\SubscriptionApproval('stripe_setup_intent', 'seti_pending', []), $this->expiryTs($order), 'cus_fake', 'price_1')];

        $this->manager()->createDeferredSubscription($row->fresh());
        $this->assertSame([AutoRenewalStatus::ActionRequired, null], [$row->fresh()->status, $row->fresh()->action_url]);

        $this->manager()->startPaymentMethodChange($order, $this->owner($order));
        $this->manager()->completePaymentMethodChange($order, 'seti_change');
        $this->assertSame([AutoRenewalStatus::Active, null], [$row->fresh()->status, $row->fresh()->status_reason]);
    }

    public function test_gateway_error_leaves_no_row(): void
    {
        $order = $this->renewableOrder();
        $this->stripe->failNext = new PaymentException('card_declined');

        try {
            $this->manager()->enable($order, $this->owner($order), 'stripe');
            $this->fail('Expected the gateway error.');
        } catch (PaymentException) {
        }

        $this->assertSame(0, AutoRenewal::where('order_id', $order->id)->count());
    }
}
