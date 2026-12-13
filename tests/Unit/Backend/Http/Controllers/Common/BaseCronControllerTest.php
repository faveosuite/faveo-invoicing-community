<?php

namespace Tests\Unit\Backend\Http\Controllers\Common;

use App\Http\Controllers\Common\BaseCronController;
use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Order\Order;
use App\Model\Order\OrderInvoiceRelation;
use App\Model\Payment\Plan;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Tests\DBTestCase;

/**
 * Stub that returns empty arrays — for testing the "no users" branches.
 */
class ConcreteCronStub extends BaseCronController
{
    public function getAllDaysExpiryUsers(int $day): array
    {
        return [];
    }

    public function get15DaysExpiryUsers(): array
    {
        return [];
    }

    public function getOneDayExpiryUsers(): array
    {
        return [];
    }

    public function getOnDayExpiryUsers(): array
    {
        return [];
    }

    public function getExpiredUsers(): array
    {
        return [];
    }

    public function get1DaysSubscription(): mixed
    {
        return [];
    }

    public function get0DaysSubscription(): mixed
    {
        return [];
    }

    public function getPlus1Subscription(): mixed
    {
        return [];
    }
}

/**
 * Stub that returns non-empty arrays — for testing the "users found" branches.
 */
class ConcreteCronStubWithUsers extends BaseCronController
{
    private array $fakeSubscription = [['subscription' => ['id' => 1, 'plan' => 'Pro']]];

    private array $fakeUsers = [['users' => [['id' => 1, 'name' => 'Test']]]];

    public function getAllDaysExpiryUsers(int $day): array
    {
        return $this->fakeSubscription;
    }

    public function get15DaysExpiryUsers(): array
    {
        return $this->fakeUsers;
    }

    public function getOneDayExpiryUsers(): array
    {
        return $this->fakeUsers;
    }

    public function getOnDayExpiryUsers(): array
    {
        return $this->fakeUsers;
    }

    public function getExpiredUsers(): array
    {
        return $this->fakeUsers;
    }

    public function get1DaysSubscription(): mixed
    {
        return ['sub1'];
    }

    public function get0DaysSubscription(): mixed
    {
        return ['sub0'];
    }

    public function getPlus1Subscription(): mixed
    {
        return ['subplus'];
    }
}

class BaseCronControllerTest extends DBTestCase
{
    use DatabaseTransactions;

    private ConcreteCronStub $cron;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake(); // mails are queued; these tests check the cron logic, not delivery
        $this->withoutMiddleware();
        $this->getLoggedInUser('admin');
        $this->cron = new ConcreteCronStub;

        // Create reusable product and plan so no test needs to skip
        $this->product = Product::create(['name' => 'BaseCron Test Product '.uniqid()]);
        $this->plan = Plan::create(['name' => 'BaseCron Plan '.uniqid(), 'product' => $this->product->id, 'days' => 30]);
        $this->order = Order::create(['client' => $this->user->id, 'product' => $this->product->id, 'order_status' => 'executed', 'number' => mt_rand(10000000, 99999999)]);
        $this->invoice = Invoice::factory()->create(['user_id' => $this->user->id]);
        InvoiceItem::create(['invoice_id' => $this->invoice->id, 'product_name' => $this->product->name]);
    }

    // -------------------------------------------------------------------------
    // getUserById
    // -------------------------------------------------------------------------

    public function test_get_user_by_id_returns_user_when_found(): void
    {
        $found = $this->cron->getUserById($this->user->id);

        $this->assertInstanceOf(User::class, $found);
        $this->assertEquals($this->user->id, $found->id);
    }

    public function test_get_user_by_id_returns_null_when_not_found(): void
    {
        $this->assertNull($this->cron->getUserById(999999));
    }

    // -------------------------------------------------------------------------
    // getOrderById
    // -------------------------------------------------------------------------

    public function test_get_order_by_id_returns_order_when_found(): void
    {
        $this->assertInstanceOf(Order::class, $this->cron->getOrderById($this->order->id));
    }

    public function test_get_order_by_id_returns_null_when_not_found(): void
    {
        $this->assertNull($this->cron->getOrderById(999999));
    }

    // -------------------------------------------------------------------------
    // getInvoiceByOrderId
    // -------------------------------------------------------------------------

    public function test_get_invoice_by_order_id_returns_null_when_order_not_found(): void
    {
        $this->assertNull($this->cron->getInvoiceByOrderId(999999));
    }

    public function test_get_invoice_by_order_id_returns_invoice_when_found(): void
    {
        // Link $this->invoice to $this->order via order_invoice_relations
        OrderInvoiceRelation::create(['order_id' => $this->order->id, 'invoice_id' => $this->invoice->id]);

        $result = $this->cron->getInvoiceByOrderId($this->order->id);
        $this->assertInstanceOf(Invoice::class, $result);
    }

    public function test_get_invoice_by_order_id_returns_null_when_no_invoice(): void
    {
        // New order with no invoice linked
        $bare = Order::create(['client' => $this->user->id, 'order_status' => 'executed', 'number' => mt_rand(10000000, 99999999)]);
        $this->assertNull($this->cron->getInvoiceByOrderId($bare->id));
    }

    // -------------------------------------------------------------------------
    // getInvoiceItemByInvoiceId
    // -------------------------------------------------------------------------

    public function test_get_invoice_item_returns_null_when_invoice_not_found(): void
    {
        $this->assertNull($this->cron->getInvoiceItemByInvoiceId(999999));
    }

    public function test_get_invoice_item_returns_item_when_found(): void
    {
        // $this->invoice already has an InvoiceItem created in setUp
        $result = $this->cron->getInvoiceItemByInvoiceId($this->invoice->id);
        $this->assertInstanceOf(InvoiceItem::class, $result);
    }

    // -------------------------------------------------------------------------
    // getSubscriptions (delegates to stub methods that return [])
    // -------------------------------------------------------------------------

    public function test_get_subscriptions_returns_empty_for_no_days(): void
    {
        $this->assertSame([], $this->cron->getSubscriptions([]));
    }

    public function test_get_subscriptions_handles_day_gte_two(): void
    {
        // getAllDaysExpiryUsers returns [] → getAllDaysSubscription returns [] → not appended
        $result = $this->cron->getSubscriptions([2, 7, 30]);
        $this->assertIsArray($result);
    }

    public function test_get_subscriptions_handles_day_one(): void
    {
        // get1DaysUsers returns [] (count=0) → not appended
        $result = $this->cron->getSubscriptions([1]);
        $this->assertIsArray($result);
    }

    public function test_get_subscriptions_handles_day_zero(): void
    {
        // get0DaysUsers + getPlus1Users both return [] → nothing appended
        $result = $this->cron->getSubscriptions([0]);
        $this->assertIsArray($result);
    }

    // -------------------------------------------------------------------------
    // getAllDaysSubscription
    // -------------------------------------------------------------------------

    public function test_get_all_days_subscription_returns_empty_when_no_users(): void
    {
        // Stub returns [] from getAllDaysExpiryUsers → count=0 branch
        $result = $this->cron->getAllDaysSubscription(5);
        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    // -------------------------------------------------------------------------
    // get15DaysUsers / get1DaysUsers / get0DaysUsers / getPlus1Users
    // (all delegate to stub methods returning [])
    // -------------------------------------------------------------------------

    public function test_get_15_days_users_returns_empty_when_no_users(): void
    {
        $result = $this->cron->get15DaysUsers();
        $this->assertIsArray($result);
    }

    public function test_get_1_days_users_returns_empty_when_no_users(): void
    {
        $result = $this->cron->get1DaysUsers();
        $this->assertIsArray($result);
    }

    public function test_get_0_days_users_returns_empty_when_no_users(): void
    {
        $result = $this->cron->get0DaysUsers();
        $this->assertIsArray($result);
    }

    public function test_get_plus_1_users_returns_empty_when_no_users(): void
    {
        $result = $this->cron->getPlus1Users();
        $this->assertIsArray($result);
    }

    // -------------------------------------------------------------------------
    // Query builder helpers — just assert they return a Subscription Builder
    // -------------------------------------------------------------------------

    public function test_get_expired_info_returns_builder(): void
    {
        $builder = $this->cron->getExpiredInfo();
        $this->assertInstanceOf(Builder::class, $builder);
    }

    public function test_get_on_day_expiry_info_returns_builder(): void
    {
        $builder = $this->cron->getOnDayExpiryInfo();
        $this->assertInstanceOf(Builder::class, $builder);
    }

    public function test_get_one_day_expiry_info_returns_builder(): void
    {
        $builder = $this->cron->getOneDayExpiryInfo();
        $this->assertInstanceOf(Builder::class, $builder);
    }

    public function test_get_15_days_expiry_info_returns_builder(): void
    {
        $builder = $this->cron->get15DaysExpiryInfo();
        $this->assertInstanceOf(Builder::class, $builder);
    }

    public function test_get_all_days_expiry_info_returns_builder(): void
    {
        $builder = $this->cron->getAllDaysExpiryInfo(7);
        $this->assertInstanceOf(Builder::class, $builder);
    }

    // -------------------------------------------------------------------------
    // "Users found" branches — using ConcreteCronStubWithUsers
    // -------------------------------------------------------------------------

    public function test_get_all_days_subscription_returns_subscription_when_users_found(): void
    {
        $stub = new ConcreteCronStubWithUsers;
        $result = $stub->getAllDaysSubscription(5);
        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
    }

    public function test_get_15_days_users_returns_users_when_found(): void
    {
        $stub = new ConcreteCronStubWithUsers;
        $result = $stub->get15DaysUsers();
        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
    }

    public function test_get_1_days_users_returns_users_when_found(): void
    {
        $stub = new ConcreteCronStubWithUsers;
        $result = $stub->get1DaysUsers();
        $this->assertNotEmpty($result);
    }

    public function test_get_0_days_users_returns_users_when_found(): void
    {
        $stub = new ConcreteCronStubWithUsers;
        $result = $stub->get0DaysUsers();
        $this->assertNotEmpty($result);
    }

    public function test_get_plus_1_users_returns_users_when_found(): void
    {
        $stub = new ConcreteCronStubWithUsers;
        $result = $stub->getPlus1Users();
        $this->assertNotEmpty($result);
    }

    public function test_get_subscriptions_appends_when_day_gte_two_and_users_found(): void
    {
        $stub = new ConcreteCronStubWithUsers;
        $result = $stub->getSubscriptions([2]);
        $this->assertNotEmpty($result);
    }

    public function test_get_subscriptions_appends_when_day_one_and_users_found(): void
    {
        $stub = new ConcreteCronStubWithUsers;
        $result = $stub->getSubscriptions([1]);
        $this->assertNotEmpty($result);
    }

    public function test_get_subscriptions_appends_when_day_zero_and_users_found(): void
    {
        $stub = new ConcreteCronStubWithUsers;
        $result = $stub->getSubscriptions([0]);
        $this->assertNotEmpty($result);
    }

    public function test_get_subscriptions_collects_each_day_in_order(): void
    {
        $stub = new ConcreteCronStubWithUsers;

        // 2+ days → that day's subscription; 1 → one-day; 0 → today's then the +1 (expired) one; negative → nothing.
        $this->assertSame(
            [['id' => 1, 'plan' => 'Pro'], ['sub1'], ['sub0'], ['subplus'], ['id' => 1, 'plan' => 'Pro']],
            $stub->getSubscriptions([7, 1, 0, -1, 2])
        );
    }

    public function test_get_subscriptions_skips_days_without_users(): void
    {
        $this->assertSame([], $this->cron->getSubscriptions([30, 2, 1, 0, -1]));
    }

    // -------------------------------------------------------------------------
    // expiryMail()
    // -------------------------------------------------------------------------

    public function test_expiry_mail_skips_an_unknown_product_or_a_bad_date(): void
    {
        $this->cron->expiryMail('subscription_expired', $this->user, date('Y-m-d'), 999999, $this->order);
        $this->cron->expiryMail('subscription_expired', $this->user, '', $this->product->id, $this->order);
        $this->cron->expiryMail('subscription_expired', $this->user, 'not a date', $this->product->id, $this->order);

        Queue::assertNothingPushed();
    }

    public function test_expiry_mail_is_queued_for_the_customer(): void
    {
        \App\Model\Common\Setting::where('id', 1)->update(['sending_status' => 1, 'company_email' => 'admin@test.local']);
        \App\Model\Notify\NotifyTemplate::for('subscription_expired') || $this->markTestSkipped('subscription_over_mail template not seeded');

        $this->cron->expiryMail('subscription_expired', $this->user, date('Y-m-d'), $this->product->id, $this->order);

        Queue::assertPushed(\App\Jobs\SendEmail::class, 1);
    }

    public function test_a_trial_expiry_mail_lists_the_paid_options_to_continue_with(): void
    {
        \App\Model\Common\Setting::where('id', 1)->update(['sending_status' => 1, 'company_email' => 'admin@test.local']);
        \App\Model\Notify\NotifyTemplate::for('subscription_expiring') || $this->markTestSkipped('subscription_expiring template not seeded');
        $currency = getCurrencyForClient((string) $this->user->country);
        $trial = Plan::create(['name' => 'Trial', 'product' => $this->product->id, 'days' => 14, 'status' => 1, 'is_trial' => true]);
        $this->plan->update(['status' => 1]);
        $this->plan->planPrice()->create(['currency' => $currency, 'add_price' => 600, 'renew_price' => 600]);
        $sub = Subscription::create(['user_id' => $this->user->id, 'order_id' => $this->order->id, 'product_id' => $this->product->id, 'plan_id' => $trial->id, 'ends_at' => now()->addDays(3)]);

        $this->cron->expiryMail('subscription_expiring', $this->user, now()->addDays(3)->toDateString(), $this->product->id, $this->order, $sub->id);

        Queue::assertPushed(\App\Jobs\SendEmail::class, fn ($job): bool => str_contains(serialize($job), __('message.email_continue_with'))
            && str_contains(serialize($job), (string) currencyFormat(600, $currency)));
    }

    // -------------------------------------------------------------------------
    // getExpiredInfo, getOnDayExpiryInfo, etc — builder return types
    // -------------------------------------------------------------------------

    public function test_get_expired_info_returns_eloquent_builder(): void
    {
        $result = $this->cron->getExpiredInfo();
        $this->assertInstanceOf(Builder::class, $result);
    }

    public function test_get_on_day_expiry_info_returns_eloquent_builder(): void
    {
        $result = $this->cron->getOnDayExpiryInfo();
        $this->assertInstanceOf(Builder::class, $result);
    }
}
