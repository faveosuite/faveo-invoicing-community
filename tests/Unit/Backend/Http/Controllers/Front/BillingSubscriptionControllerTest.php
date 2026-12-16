<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Http\Controllers\Front;

use App\Model\Product\Subscription;
use App\Services\Payment\ProcessingFee;
use App\Services\Tax\TaxService;
use App\User;
use Carbon\CarbonImmutable;
use Mockery;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\DBTestCase;
use Tests\Fakes\FakeRecurringGateway;

class BillingSubscriptionControllerTest extends DBTestCase
{
    use BuildsBillingSubscriptions;

    private Subscription $sub;

    protected function setUp(): void
    {
        parent::setUp();
        $this->billingSetup();
        $this->app->instance(TaxService::class, Mockery::mock(TaxService::class, ['legacyCondition' => ['name' => 'GST', 'value' => '18%']]));
        ProcessingFee::store('stripe', 0);
        FakeRecurringGateway::install('Stripe');
        $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00:00'));
        $this->sub = $this->billingSubscription('2027-01-30');
        $this->withoutMiddleware([\App\Http\Middleware\VerifyCsrfToken::class, \App\Http\Middleware\Install::class]);
    }

    private function url(string $path = 'billing'): string
    {
        return '/client/orders/'.$this->sub->order_id.'/'.$path;
    }

    public function test_guest_json_401(): void
    {
        $this->getJson($this->url())->assertStatus(401);
    }

    public function test_other_users_order_403(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'user']));

        $this->getJson($this->url())->assertStatus(403);
    }

    public function test_billing_payload_shape(): void
    {
        $method = $this->autoCollect($this->sub);
        $this->actingAs($this->sub->user);

        $data = $this->getJson($this->url())->assertOk()->json('data');

        $this->assertSame('active', $data['status']);
        $this->assertSame('auto', $data['collection']);
        $this->assertSame('2027-01-30', $data['current_period_end']);
        $this->assertSame('2027-01-31', $data['next_charge']['date']);
        $this->assertNotEmpty($data['next_charge']['total']);
        $this->assertSame($method->id, $data['payment_method']['id']);
        $this->assertSame('Visa •••• 4242', $data['payment_method']['label']);
        $this->assertNull($data['cancel_at']);
        $this->assertNull($data['open_invoice']);
        $this->assertSame(['enable_auto' => false, 'disable_auto' => true], $data['can']); // one switch: no separate cancel
    }

    public function test_enable_and_disable_auto_renew(): void
    {
        $method = $this->autoCollect($this->sub);
        $this->sub->update(['collection' => 'manual', 'payment_method_id' => null]);
        $this->actingAs($this->sub->user);

        $this->postJson($this->url('auto-renew'), ['payment_method_id' => $method->id])->assertOk();
        $this->assertSame('auto', $this->sub->fresh()->collection);

        $this->deleteJson($this->url('auto-renew'))->assertOk();
        $this->assertSame('manual', $this->sub->fresh()->collection);
    }

    public function test_enable_with_unusable_method_is_422(): void
    {
        $method = $this->autoCollect($this->sub, extra: ['off_session_capable' => false]);
        $this->sub->update(['collection' => 'manual']);
        $this->actingAs($this->sub->user);

        $this->postJson($this->url('auto-renew'), ['payment_method_id' => $method->id])->assertStatus(422);
    }

    public function test_turning_auto_renew_on_again_takes_back_an_earlier_cancel(): void
    {
        $method = $this->autoCollect($this->sub);
        $this->sub->update(['collection' => 'manual', 'payment_method_id' => null, 'cancel_at' => '2027-01-30', 'cancel_reason' => 'customer']);
        $this->actingAs($this->sub->user);

        $this->assertTrue($this->getJson($this->url())->json('data.can.enable_auto'));
        $this->postJson($this->url('auto-renew'), ['payment_method_id' => $method->id])->assertOk();

        $this->assertSame(['auto', null], [$this->sub->fresh()->collection, $this->sub->fresh()->cancel_at]);
    }

    public function test_cancel_endpoints_are_gone(): void
    {
        $this->actingAs($this->sub->user);

        $this->postJson($this->url('cancel'))->assertStatus(405);
    }

    public function test_pay_is_not_offered_while_a_charge_is_in_flight(): void
    {
        $method = $this->autoCollect($this->sub);
        $invoice = $this->renewalInvoice($this->sub);
        \Tests\Fakes\FakeRecurringGateway::install('Stripe')->willReturn(\App\Plugins\Payment\Dto\ChargeOutcome::Pending);
        resolve(\App\Billing\Payments\Collector::class)->collect($invoice, $method, 'auto');
        $this->actingAs($this->sub->user);

        $data = $this->getJson($this->url())->assertOk()->json('data');

        $this->assertFalse($data['open_invoice']['can_pay']);
    }
}
