<?php

namespace Tests\Unit\Backend\Services\Payment\AutoRenewal;

use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\OrderInvoiceRelation;
use App\Plugins\Payment\Dto\PaymentResult;
use App\Services\Payment\AutoRenewal\AutoRenewalManager;
use App\Services\Payment\InvoicePaymentService;
use App\Services\Payment\PostPaymentService;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Concerns\BuildsAutoRenewalOrders;
use Tests\DBTestCase;

/** Checkout opt-in, plan change and agent change reach the Manager. */
class AutoRenewalPurchasePathsTest extends DBTestCase
{
    use BuildsAutoRenewalOrders;

    private \Mockery\MockInterface $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->manager = Mockery::mock(AutoRenewalManager::class);
        $this->app->instance(AutoRenewalManager::class, $this->manager);
    }

    private function optInInvoice(Order $order): Invoice
    {
        $invoice = Invoice::factory()->create(['user_id' => $order->client, 'metadata' => ['auto_renew_opt_in' => true]]);
        OrderInvoiceRelation::create(['order_id' => $order->id, 'invoice_id' => $invoice->id]);

        return $invoice;
    }

    public function test_opt_in_goes_to_manager_for_both_gateways(): void
    {
        $this->offerAutoRenewal();
        $order = $this->renewableOrder();
        $this->manager->shouldReceive('optIn')->once()->with(Mockery::on(fn ($o) => $o->id === $order->id), Mockery::any(), 'stripe', 'pi_1');
        $this->manager->shouldReceive('optIn')->once()->with(Mockery::on(fn ($o) => $o->id === $order->id), Mockery::any(), 'razorpay', 'pay_1');
        $service = resolve(InvoicePaymentService::class);

        $this->getPrivateMethod($service, 'activateAutoRenewalOptIn', [$this->optInInvoice($order), 'Stripe', new PaymentResult(true, 'Stripe', 'pi_1')]);
        $this->getPrivateMethod($service, 'activateAutoRenewalOptIn', [$this->optInInvoice($order), 'Razorpay', new PaymentResult(true, 'Razorpay', 'pay_1')]);
    }

    public function test_plan_change_replaces_the_auto_renewal(): void
    {
        $this->offerAutoRenewal();
        $old = $this->renewableOrder();
        $this->autoRenewalRow($old, 'active')->mirrorToSubscription();
        $old->update(['order_status' => 'Terminated']);
        $new = $this->renewableOrder(user: \App\User::find($old->client));
        DB::table('terminated_order_upgrade')->insert(['terminated_order_id' => $old->id, 'upgraded_order_id' => $new->id]);
        $this->manager->shouldReceive('replaceForPlanChange')->once()->with(Mockery::on(fn ($o) => $o->id === $old->id), Mockery::on(fn ($o) => $o->id === $new->id));

        $post = resolve(PostPaymentService::class);
        $this->getPrivateMethod($post, 'moveAutoRenewalToNewOrder', [$new->id]);
    }

    public function test_agent_change_reprices_through_the_manager(): void
    {
        $this->offerAutoRenewal();
        $order = $this->renewableOrder();
        $row = $this->autoRenewalRow($order, 'active');
        $this->manager->shouldReceive('reprice')->once()->with(Mockery::on(fn ($r) => $r->id === $row->id));

        $post = resolve(PostPaymentService::class);
        $this->getPrivateMethod($post, 'updateSubscriptionPriceIfNeeded', [$order->id]);
    }
}
