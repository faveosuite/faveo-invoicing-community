<?php

namespace Tests\Unit\Backend\Services;

use App\Http\Controllers\Order\OrderSearchController;
use App\Model\Order\Order;
use App\Model\Payment\Plan;
use App\Model\Product\Entitlement;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\EntitlementService;
use App\Services\OrderFeatures;
use App\Services\OrderListPresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\DBTestCase;

class OrderFeaturesTest extends DBTestCase
{
    private EntitlementService $service;

    private Entitlement $chat;

    private Entitlement $seats;

    private Entitlement $backups;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = resolve(EntitlementService::class);
        $id = uniqid();
        $this->chat = Entitlement::create(['code' => "chat_{$id}", 'label' => 'Chat', 'type' => 'boolean', 'is_active' => true]);
        $this->seats = Entitlement::create(['code' => "seats_{$id}", 'label' => 'Seats', 'type' => 'number', 'is_active' => true]);
        $this->backups = Entitlement::create(['code' => "backups_{$id}", 'label' => 'Backups', 'type' => 'date', 'is_active' => true]);
    }

    /** A service order (no license) on a plan with chat on and the given seats. */
    private function order(?string $seats): Subscription
    {
        $product = Product::factory()->create(['issues_license' => 0]);
        $plan = Plan::factory()->create(['product' => $product->id]);
        $plan->entitlements()->attach([$this->chat->id => ['value' => '1'], $this->seats->id => ['value' => $seats]]);
        $order = Order::factory()->create(['product' => $product->id, 'order_status' => 'executed']);
        $subscription = Subscription::factory()->create(['order_id' => $order->id, 'product_id' => $product->id, 'plan_id' => $plan->id]);
        $this->service->grant($subscription, $plan->id);

        return $subscription;
    }

    /** @return array<string, array{value: string|null, number: int|null, has: bool, ends_at: string|null}> */
    private function saved(Subscription $subscription): array
    {
        return DB::table('order_features')->where('order_id', $subscription->order_id)->get()
            ->mapWithKeys(fn ($r): array => [$r->code => ['value' => $r->value, 'number' => $r->number, 'has' => (bool) $r->has, 'ends_at' => $r->ends_at]])
            ->all();
    }

    public function test_a_feature_change_saves_the_orders_final_values(): void
    {
        $subscription = $this->order('5');

        // Saved by the purchase itself: no separate step.
        $this->assertSame(['value' => '1', 'number' => null, 'has' => true, 'ends_at' => null], $this->saved($subscription)[$this->chat->code]);
        $this->assertSame(['value' => '5', 'number' => 5, 'has' => true, 'ends_at' => null], $this->saved($subscription)[$this->seats->code]);

        // An admin change wins over the plan, and the copy follows it.
        $this->service->setOverride($subscription, $this->chat, '0', null);
        $this->service->setOverride($subscription, $this->seats, '20', null);
        $this->service->setDate($subscription, $this->backups->code, '2020-01-31');

        $saved = $this->saved($subscription);
        $this->assertFalse($saved[$this->chat->code]['has']);
        $this->assertSame(20, $saved[$this->seats->code]['number']);
        $this->assertSame('2020-01-31', $saved[$this->backups->code]['ends_at']);
    }

    public function test_refresh_rebuilds_an_order_from_its_features(): void
    {
        $subscription = $this->order(null); // unlimited seats
        DB::table('order_features')->where('order_id', $subscription->order_id)->delete();

        resolve(OrderFeatures::class)->refresh(Order::findOrFail($subscription->order_id));

        $this->assertSame(['value' => null, 'number' => null, 'has' => true, 'ends_at' => null], $this->saved($subscription)[$this->seats->code]);
    }

    public function test_feature_filter_matches_each_feature_type(): void
    {
        $five = $this->order('5');
        $twenty = $this->order('20');
        $none = $this->order('0');
        $this->service->setOverride($none, $this->chat, '0', null);
        $this->service->setDate($five, $this->backups->code, now()->addMonth()->toDateString());
        $this->service->setDate($twenty, $this->backups->code, now()->subDay()->toDateString()); // ended
        $orders = [$five->order_id, $twenty->order_id, $none->order_id];
        $ids = fn (array $filters): array => (new OrderSearchController)->advanceOrderSearch(new Request($filters))
            ->whereIn('orders.id', $orders)->orderBy('orders.id')->pluck('orders.id')->all();

        $by = fn (array $wanted): array => $ids(['feature_filter' => $wanted]);

        $this->assertSame([$five->order_id, $twenty->order_id], $by([$this->chat->code => 'yes']));
        $this->assertSame([$none->order_id], $by([$this->chat->code => 'no']));
        $this->assertSame([$five->order_id, $twenty->order_id], $by([$this->seats->code => 'yes'])); // 0 seats = doesn't have it
        $this->assertSame([$twenty->order_id], $by([$this->seats->code => ['min' => 10]]));
        $this->assertSame([$five->order_id], $by([$this->seats->code => ['max' => 10]]));
        $this->assertSame([$twenty->order_id], $by([$this->seats->code => ['min' => 6, 'max' => 20]]));
        $this->assertSame([$five->order_id], $by([$this->backups->code => 'yes'])); // ended = doesn't have it
        $this->assertCount(3, $by(['no_such_feature' => 'yes'])); // an unknown feature filters nothing

        // Several features: an order must match every one.
        $this->assertSame([$twenty->order_id], $by([$this->chat->code => 'yes', $this->seats->code => ['min' => 10]]));
        $this->assertSame([$twenty->order_id], $by([$this->chat->code => 'yes', $this->backups->code => 'no']));
        $this->assertSame([], $by([$this->chat->code => 'no', $this->seats->code => 'yes']));

        // A date feature ending between two days (ended or not); either day may be left open.
        $this->assertSame([$twenty->order_id], $by([$this->backups->code => ['from' => now()->subWeek()->toDateString(), 'till' => now()->toDateString()]]));
        $this->assertSame([$five->order_id], $by([$this->backups->code => ['from' => now()->toDateString()]]));
        $this->assertSame([$five->order_id, $twenty->order_id], $by([$this->backups->code => ['till' => now()->addYear()->toDateString()]]));
        $this->assertSame([$five->order_id], $by([$this->backups->code => ['from' => 'not-a-day']])); // no good day: just "has it" (not ended)

        // A choice: one of the picked options. Text: containing.
        $tier = Entitlement::create(['code' => uniqid('tier_'), 'label' => 'Tier', 'type' => 'select', 'options' => ['basic', 'pro'], 'is_active' => true]);
        $region = Entitlement::create(['code' => uniqid('region_'), 'label' => 'Region', 'type' => 'text', 'is_active' => true]);
        $this->service->setOverride($five, $tier, 'pro', null);
        $this->service->setOverride($twenty, $tier, 'basic', null);
        $this->service->setOverride($five, $region, 'eu-west', null);
        $this->assertSame([$five->order_id], $by([$tier->code => ['in' => ['pro']]]));
        $this->assertSame([$five->order_id, $twenty->order_id], $by([$tier->code => ['in' => ['pro', 'basic']]]));
        $this->assertSame([$five->order_id], $by([$region->code => ['contains' => 'west']]));
        $this->assertSame([], $by([$region->code => ['contains' => '%']])); // typed as text, not a wildcard
    }

    public function test_the_order_list_names_numbers_then_choices_then_dates_not_ended(): void
    {
        $list = fn (Subscription $s): array => (new OrderListPresenter)->featureList(Order::findOrFail($s->order_id));
        $region = Entitlement::create(['code' => uniqid('region_'), 'label' => 'Region', 'type' => 'text', 'is_active' => true]);
        $updates = Entitlement::create(['code' => uniqid('updates_'), 'label' => 'Updates', 'type' => 'date', 'is_active' => true]);

        $five = $this->order('5');
        $this->service->setOverride($five, $region, 'eu', null);
        $end = now()->addMonth()->toDateString();
        $this->service->writeDates($five, [$this->backups->code => $end, $updates->code => null]);
        $rows = $list($five);
        $this->assertSame(['label' => 'Seats', 'value' => '5'], $rows[0]);
        $this->assertEqualsCanonicalizing([['label' => 'Chat', 'value' => null], ['label' => 'Region', 'value' => 'eu']], array_slice($rows, 1, 2));
        $this->assertEqualsCanonicalizing([
            ['label' => 'Backups', 'value' => __('message.order_feature_until', ['date' => $end])],
            ['label' => 'Updates', 'value' => __('message.order_feature_no_end')],
        ], array_slice($rows, 3));

        // Nothing of a feature that is off, a number of 0, an empty text or a date that is over
        $none = $this->order('0');
        $this->service->setOverride($none, $this->chat, '0', null);
        $this->service->setOverride($none, $region, '', null);
        $this->service->writeDates($none, [$this->backups->code => now()->subDay()->toDateString()]);
        $this->assertSame([], $list($none));

        $this->assertSame(['label' => 'Seats', 'value' => __('message.unlimited')], $list($this->order(null))[0]);
        $this->assertSame([], (new OrderListPresenter)->featureList(Order::factory()->create())); // no license, no subscription
    }
}
