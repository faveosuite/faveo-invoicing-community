<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Services\Payment;

use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Payment\Plan;
use App\Model\Product\CloudProducts;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\Payment\FreeTrialService;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\DBTestCase;

class FreeTrialServiceTest extends DBTestCase
{
    private FreeTrialService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake(); // the order email is queued; these tests check the trial, not delivery
        $this->service = new FreeTrialService;
        $this->getLoggedInUser('user');
    }

    private function productWithTrial(int $days = 7, int $status = 1, int $hidden = 0): Product
    {
        $product = Product::factory()->create(['hidden' => $hidden]);
        Plan::create(['name' => 'Trial', 'product' => $product->id, 'days' => $days, 'status' => $status, 'is_trial' => true]);

        return $product;
    }

    // --- trialPlan() ---

    public function test_the_trial_is_the_products_active_trial_plan(): void
    {
        $product = $this->productWithTrial(7);
        Plan::create(['name' => 'Monthly', 'product' => $product->id, 'days' => 30, 'status' => 1]);

        $this->assertSame('7', $this->service->trialPlan($product)->days);
    }

    public function test_a_trial_switched_off_or_on_a_hidden_product_is_not_offered(): void
    {
        foreach ([$this->productWithTrial(status: 0), $this->productWithTrial(hidden: 1), Product::factory()->create()] as $product) {
            try {
                $this->service->trialPlan($product);
                $this->fail('No trial should be offered');
            } catch (RuntimeException $e) {
                $this->assertSame(__('message.cannot_find_product'), $e->getMessage());
            }
        }
    }

    // --- checkEligibility() ---

    public function test_a_customer_gets_one_trial_per_product(): void
    {
        $product = $this->productWithTrial();
        $other = $this->productWithTrial();
        DB::table('free_trial_allowed')->insert(['user_id' => $this->user->id, 'product_id' => $product->id, 'domain' => '']);
        DB::table('free_trial_allowed')->insert(['user_id' => User::factory()->create()->id, 'product_id' => $other->id, 'domain' => '']);

        $this->service->checkEligibility($this->user, $other); // another customer's trial doesn't count

        $this->expectExceptionMessage(__('message.limit_is_up'));
        $this->service->checkEligibility($this->user, $product);
    }

    // --- start() ---

    public function test_a_self_hosted_trial_is_a_free_order_ending_with_the_trial(): void
    {
        $product = $this->productWithTrial(7);

        $result = $this->service->start($this->user, $product);

        $this->assertNull($result['cloud']);
        $order = Order::findOrFail($result['order_id']);
        $this->assertSame($this->user->id, (int) $order->client);
        $this->assertSame(0.0, (float) $order->invoice()->value('grand_total'));
        $ends = Subscription::where('order_id', $order->id)->value('ends_at');
        $this->assertSame(now()->addDays(7)->toDateString(), substr((string) $ends, 0, 10));
        $this->assertTrue(FreeTrialService::used($this->user->id, $product->id));

        $this->expectExceptionMessage(__('message.limit_is_up')); // once only
        $this->service->start($this->user, $product);
    }

    public function test_a_cloud_trial_needs_its_site_name(): void
    {
        $product = $this->productWithTrial();
        CloudProducts::create(['cloud_product' => $product->id, 'cloud_product_key' => 'k']);

        $this->expectExceptionMessage(__('message.domain_required'));
        $this->service->start($this->user, $product, ' ');
    }

    public function test_a_trial_whose_site_failed_is_tried_again_on_the_same_order(): void
    {
        $product = $this->productWithTrial();
        $plan = $this->service->trialPlan($product);
        $order = Order::findOrFail($this->service->start($this->user, $product)['order_id']);
        $unused = fn (User $user): ?int => new \ReflectionMethod(FreeTrialService::class, 'unusedOrder')->invoke($this->service, $user, $plan)?->id;

        $this->assertSame($order->id, $unused($this->user));
        $this->assertNull($unused(User::factory()->create()));

        $this->travel(2)->days(); // most of that trial may be over: a new order
        $this->assertNull($unused($this->user));
    }

    public function test_trial_invoice_item_carries_no_domain_so_the_license_is_not_domain_locked(): void
    {
        $product = $this->productWithTrial();
        $plan = $this->service->trialPlan($product);
        $invoice = Invoice::factory()->create(['cloud_domain' => 'acme']);

        $item = new \ReflectionMethod(FreeTrialService::class, 'createInvoiceItem')->invoke($this->service, $invoice, $product, $plan);

        $this->assertSame('', $item->domain); // the site name stays on the invoice only
    }
}
