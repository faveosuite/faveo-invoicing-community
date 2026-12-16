<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing\Payments;

use App\Billing\Events\BillingEvent;
use App\Billing\Events\BillingEventType;
use App\Billing\Payments\PaymentMethod;
use App\Billing\Payments\PaymentMethodService;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Dto\SavedMethod;
use App\Plugins\Payment\Dto\SetupOptions;
use App\User;
use Carbon\CarbonImmutable;
use Tests\DBTestCase;
use Tests\Fakes\FakeRecurringGateway;

class PaymentMethodServiceTest extends DBTestCase
{
    private FakeRecurringGateway $stripe;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stripe = FakeRecurringGateway::install('Stripe');
        $this->customer = User::factory()->create();
    }

    private function service(): PaymentMethodService
    {
        return resolve(PaymentMethodService::class);
    }

    private function save(string $ref = 'seti_1', ?SavedMethod $method = null): PaymentMethod
    {
        $this->stripe->nextSavedMethod = $method;

        $this->service()->start($this->customer, 'Stripe', new SetupOptions('USD', null, null, 'https://billing.test'));

        return $this->service()->complete($this->customer, 'Stripe', $ref);
    }

    public function test_start_returns_gateway_session(): void
    {
        $session = $this->service()->start($this->customer, 'Stripe', new SetupOptions('USD', null, 12, 'https://billing.test'));

        $this->assertSame('setup_1', $session->reference);
    }

    public function test_complete_creates_default_method_once(): void
    {
        $first = $this->save();
        $again = $this->save();

        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, PaymentMethod::where('user_id', $this->customer->id)->count());
        $this->assertTrue($first->fresh()->is_default);
        $this->assertSame('stripe', $first->gateway);
        $this->assertSame('pm_seti_1', $first->gateway_method_ref);
        $this->assertSame('4242', $first->last4);
    }

    public function test_second_method_is_not_default_until_set(): void
    {
        $first = $this->save('seti_1');
        $second = $this->save('seti_2');

        $this->assertFalse($second->fresh()->is_default);

        $this->service()->setDefault($second);

        $this->assertTrue($second->fresh()->is_default);
        $this->assertFalse($first->fresh()->is_default);
    }

    public function test_saving_the_same_card_again_replaces_the_old_copy_and_moves_its_orders(): void
    {
        $old = $this->save('seti_1', new SavedMethod('cus_1', 'pm_old', 'card', 'visa', '4242', 4, 2030, fingerprint: 'fp_same'));
        $sub = Subscription::factory()->create(['user_id' => $this->customer->id]);
        $sub->update(['collection' => 'auto', 'payment_method_id' => $old->id]);

        $new = $this->save('seti_2', new SavedMethod('cus_1', 'pm_new', 'card', 'visa', '4242', 4, 2031, fingerprint: 'fp_same'));

        $this->assertSame(PaymentMethod::REMOVED, $old->fresh()->status);
        $this->assertFalse($old->fresh()->is_default);
        $this->assertSame([PaymentMethod::ACTIVE, true], [$new->fresh()->status, $new->fresh()->is_default]);
        $sub->refresh();
        $this->assertSame([$new->id, 'auto'], [$sub->payment_method_id, $sub->collection]);
        $this->assertSame([], $this->stripe->removed); // only forgotten here: a charge already sent on it still completes
    }

    public function test_a_different_card_or_one_without_identity_is_kept_alongside(): void
    {
        $first = $this->save('seti_1', new SavedMethod('cus_1', 'pm_a', 'card', 'visa', '4242', 4, 2030, fingerprint: 'fp_a'));
        $this->save('seti_2', new SavedMethod('cus_1', 'pm_b', 'card', 'visa', '1111', 4, 2030, fingerprint: 'fp_b'));
        $this->save('seti_3', new SavedMethod('cus_1', 'pm_c', 'upi'));
        $this->save('seti_4', new SavedMethod('cus_1', 'pm_d', 'upi'));

        $this->assertSame(4, PaymentMethod::where('user_id', $this->customer->id)->where('status', PaymentMethod::ACTIVE)->count());
        $this->assertTrue($first->fresh()->is_default);
    }

    public function test_remove_default_switches_auto_subscription_to_manual_and_records_event(): void
    {
        $method = $this->save();
        $sub = Subscription::factory()->create(['user_id' => $this->customer->id]);
        $sub->update(['collection' => 'auto', 'payment_method_id' => $method->id]);

        $this->service()->remove($method);

        $this->assertSame('removed', $method->fresh()->status);
        $this->assertSame(['pm_seti_1'], $this->stripe->removed);
        $sub->refresh();
        $this->assertSame('manual', $sub->collection);
        $this->assertNull($sub->payment_method_id);
        $event = BillingEvent::where('subject_id', $sub->id)->where('type', BillingEventType::AutoCollectDisabled)->sole();
        $this->assertSame('method_removed', $event->payload['reason']);
    }

    public function test_invalidate_records_event(): void
    {
        $method = $this->save();

        $this->service()->invalidate('stripe', 'pm_seti_1', 'expired_card');

        $this->assertSame('invalid', $method->fresh()->status);
        $this->assertTrue(BillingEvent::where('subject_id', $method->id)->where('type', BillingEventType::PaymentMethodInvalid)->exists());
    }

    public function test_invalidate_unknown_method_does_nothing(): void
    {
        $this->service()->invalidate('stripe', 'pm_nope', 'expired_card');

        $this->assertSame(0, PaymentMethod::where('gateway_method_ref', 'pm_nope')->count());
    }

    public function test_is_usable_respects_mandate_max_and_currency(): void
    {
        $method = $this->save('mandate', new SavedMethod('cust_1', 'token_1', 'card', mandateMaxMinor: 500000, mandateCurrency: 'INR', mandateStatus: 'active'));

        $this->assertTrue($method->isUsableFor('INR', 500000));
        $this->assertFalse($method->isUsableFor('INR', 500001));
        $this->assertFalse($method->isUsableFor('USD', 1000));
    }

    public function test_pending_mandate_not_usable(): void
    {
        $method = $this->save('mandate', new SavedMethod('cust_1', 'token_1', 'card', mandateMaxMinor: 500000, mandateCurrency: 'INR', mandateStatus: 'pending'));

        $this->assertFalse($method->isUsableFor('INR', 1000));
    }

    public function test_indian_stripe_card_not_usable(): void
    {
        $method = $this->save('in', new SavedMethod('cus_1', 'pm_in', 'card', 'visa', '1111', 4, 2030, offSessionCapable: false));

        $this->assertFalse($method->isUsableFor('INR', 1000));
    }

    public function test_expiring_before_finds_cards_and_mandates(): void
    {
        $card = $this->save('card', new SavedMethod('cus_1', 'pm_exp', 'card', 'visa', '4242', 2, 2027));
        $mandate = $this->save('mandate', new SavedMethod('cust_1', 'token_exp', 'card', mandateStatus: 'active',
            mandateExpiresAt: CarbonImmutable::parse('2027-01-15')));
        $this->save('later', new SavedMethod('cus_1', 'pm_later', 'card', 'visa', '4242', 12, 2030));

        $ids = $this->service()->expiringBefore(CarbonImmutable::parse('2027-03-01'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$card->id, $mandate->id], $ids);
    }

    public function test_mandate_maximum_is_two_renewals_rounded_up_with_the_rupee_floor(): void
    {
        $this->assertSame(6500000, PaymentMethodService::mandateMaxFor(3094522, 'INR'));  // ₹30,945.22 × 2 = ₹61,890.44 → ₹65,000
        $this->assertSame(2500000, PaymentMethodService::mandateMaxFor(1040000, 'INR'));  // ₹20,800 → ₹25,000
        $this->assertSame(2000000, PaymentMethodService::mandateMaxFor(1000000, 'INR'));  // ₹20,000 stays
        $this->assertSame(1500000, PaymentMethodService::mandateMaxFor(200000, 'INR'));   // ₹4,000 → at least ₹15,000
        $this->assertSame(70000, PaymentMethodService::mandateMaxFor(34500, 'USD'));      // $690 → $700
        $this->assertSame(1_000_000_000, PaymentMethodService::mandateMaxFor(900_000_000, 'INR')); // capped at ₹1 crore
    }

    public function test_label(): void
    {
        $this->assertSame('Visa •••• 4242', $this->save()->label());
    }
}
