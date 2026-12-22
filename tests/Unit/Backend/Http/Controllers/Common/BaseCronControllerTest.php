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
    // get15DaysUsers / get1DaysUsers / get0DaysUsers / getPlus1Users
    // (all delegate to stub methods returning [])
    // -------------------------------------------------------------------------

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

    public function test_a_cloud_expiry_mail_says_when_the_site_is_deleted(): void
    {
        \App\Model\Common\Setting::where('id', 1)->update(['sending_status' => 1, 'company_email' => 'admin@test.local']);
        \App\Model\Mailjob\Condition::where('job', 'cloud')->update(['days' => '10']);
        \App\Model\Product\CloudProducts::create(['cloud_product' => $this->product->id, 'cloud_product_key' => 'k']);

        $this->cron->expiryMail('subscription_expired', $this->user, '2027-03-01', $this->product->id, $this->order);

        Queue::assertPushed(\App\Jobs\SendEmail::class, fn ($job): bool => ((fn () => $this->replace)->call($job)['deletionDate'] ?? '') === date('M j, Y', strtotime('2027-03-11'))
            || str_contains(serialize($job), 'Deletion Date'));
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

}
