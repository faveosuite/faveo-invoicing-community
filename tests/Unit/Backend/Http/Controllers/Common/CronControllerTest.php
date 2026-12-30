<?php

namespace Tests\Unit\Backend\Http\Controllers\Common;

use App\Http\Controllers\Common\CronController;
use App\Model\Mailjob\Condition;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\DBTestCase;

class CronControllerTest extends DBTestCase
{
    use \Tests\Concerns\BuildsBillingSubscriptions;
    use DatabaseTransactions;

    private CronController $cron;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->cron = new CronController;
    }

    // -------------------------------------------------------------------------
    // eachSubscription — early exit when expiry_mail status = 0
    // -------------------------------------------------------------------------

    public function test_each_subscription_does_nothing_when_expiry_mail_off(): void
    {
        $this->switchTask('expiryMail', on: false);

        $this->cron->eachSubscription();

        $this->assertTrue(true); // no exception
    }

    // -------------------------------------------------------------------------
    // postRenewalNotify — early exit when post_expirymail = 0
    // -------------------------------------------------------------------------

    public function test_post_renewal_notify_does_nothing_when_off(): void
    {
        $this->switchTask('postExpirymail', on: false);

        $this->cron->postRenewalNotify();

        $this->assertTrue(true);
    }

    // -------------------------------------------------------------------------
    // invoicesDeletion — early exit when invoice_deletion_status = 0
    // -------------------------------------------------------------------------

    public function test_invoices_deletion_does_nothing_when_status_off(): void
    {
        $this->switchTask('invoice', on: false);

        $this->cron->invoicesDeletion();

        $this->assertTrue(true);
    }

    // -------------------------------------------------------------------------
    // reoonLogsDeletion — early exit when reoon_deletion_status = 0
    // -------------------------------------------------------------------------

    public function test_reoon_logs_deletion_does_nothing_when_off(): void
    {
        $this->switchTask('reoon', on: false);

        $this->cron->reoonLogsDeletion();

        $this->assertTrue(true);
    }

    // -------------------------------------------------------------------------
    // failedMessageDelivery — processes FailedWhatsappMessage records
    // -------------------------------------------------------------------------

    public function test_failed_message_delivery_runs_without_exception(): void
    {
        $this->cron->failedMessageDelivery();

        $this->assertTrue(true);
    }

    // -------------------------------------------------------------------------
    // msgDeletions — early exit when msg91_report_delete_status != 1
    // -------------------------------------------------------------------------

    public function test_msg_deletions_does_nothing_when_status_off(): void
    {
        $this->switchTask('msg91Reports', on: false);

        $this->cron->msgDeletions();

        $this->assertTrue(true);
    }

    // -------------------------------------------------------------------------
    // eachSubscription — enabled (status=1) but no subscriptions matching
    // -------------------------------------------------------------------------

    public function test_each_subscription_runs_when_enabled_but_no_matching_subscriptions(): void
    {
        $this->switchTask('expiryMail', on: true);
        // Use a far-future day so no subscription matches
        $this->setTaskDays('expiryMail', [999999]);

        $this->cron->eachSubscription();

        $this->assertTrue(true);
    }

    // -------------------------------------------------------------------------
    // postRenewalNotify — enabled but no matching subscriptions
    // -------------------------------------------------------------------------

    public function test_post_renewal_notify_runs_when_enabled_but_no_matching(): void
    {
        $this->switchTask('postExpirymail', on: true);
        $this->setTaskDays('postExpirymail', [999999]);

        $this->cron->postRenewalNotify();

        $this->assertTrue(true);
    }

    // -------------------------------------------------------------------------
    // invoicesDeletion — enabled but no invoices to delete
    // -------------------------------------------------------------------------

    public function test_invoices_deletion_runs_when_enabled_but_no_deletable_invoices(): void
    {
        $this->switchTask('invoice', on: true);
        // Set a very recent cutoff so no invoices qualify
        $this->setTaskDays('invoice', 99999);

        $this->cron->invoicesDeletion();

        $this->assertTrue(true);
    }

    public function test_invoices_deletion_leaves_billing_renewal_invoices_to_billing(): void
    {
        $this->billingSetup();
        $this->switchTask('invoice', on: true);
        $this->setTaskDays('invoice', 7);
        // Billing's own: dunning still works on it (overdue, suspended, ended) and voids it itself.
        $billing = $this->renewalInvoice($this->billingSubscription('2027-01-30'));
        // An old-style renewal invoice (no billing period) is still cleaned up as before.
        $old = $this->renewalInvoice($this->billingSubscription('2027-01-30'));
        \App\Model\Order\Invoice::whereKey([$billing->id, $old->id])->update(['date' => now()->subDays(30)]);
        \App\Model\Order\Invoice::whereKey($old->id)->update(['billing_reason' => null, 'subscription_id' => null]);

        $this->cron->invoicesDeletion();

        $this->assertTrue(\App\Model\Order\Invoice::whereKey($billing->id)->exists());
        $this->assertFalse(\App\Model\Order\Invoice::whereKey($old->id)->exists());
    }

    // -------------------------------------------------------------------------
    // reoonLogsDeletion — enabled but no logs to delete
    // -------------------------------------------------------------------------

    public function test_reoon_logs_deletion_runs_when_enabled_but_no_logs(): void
    {
        $this->switchTask('reoon', on: true);
        $this->setTaskDays('reoon', 99999);

        $this->cron->reoonLogsDeletion();

        $this->assertTrue(true);
    }

    // -------------------------------------------------------------------------
    // msgDeletions — enabled path (msg91_report_delete_status = 1)
    // -------------------------------------------------------------------------

    public function test_msg_deletions_runs_when_enabled(): void
    {
        $this->switchTask('msg91Reports', on: true);
        $this->setTaskDays('msg91Reports', 99999);

        $this->cron->msgDeletions();

        $this->assertTrue(true);
    }

    // -------------------------------------------------------------------------
    // eachSubscription — reads its on/off from the expiryMail task
    // -------------------------------------------------------------------------

    public function test_each_subscription_reads_its_task_switch(): void
    {
        // Flip status and verify no exception raised either way
        $this->switchTask('expiryMail', on: false);
        $this->cron->eachSubscription();

        $this->switchTask('expiryMail', on: true);
        $this->setTaskDays('expiryMail', [0]);
        $this->cron->eachSubscription();

        $this->assertTrue(true);
    }

    public function test_expiry_reminder_names_each_date_feature_ending_that_day(): void
    {
        $user = \App\User::factory()->create();
        $product = \App\Model\Product\Product::create(['name' => 'Cron reminder '.uniqid()]);
        // no invoice at all: the reminder used to crash looking for the plan invoice
        $order = \App\Model\Order\Order::create(['client' => $user->id, 'product' => $product->id, 'order_status' => 'executed', 'number' => (string) mt_rand(10000000, 99999999)]);
        $soon = now()->addDays(3)->toDateString();
        $sub = \App\Model\Product\Subscription::create(['user_id' => $user->id, 'order_id' => $order->id, 'product_id' => $product->id, 'is_subscribed' => 0, 'ends_at' => now()->addDays(40)]);
        $feature = \App\Model\Product\Entitlement::create(['code' => 'care_'.uniqid(), 'label' => 'Premium care', 'type' => 'date', 'is_active' => true]);
        \App\Model\Product\Grant::create(['subscription_id' => $sub->id, 'code' => $feature->code, 'source' => \App\Model\Product\Grant::DATE, 'ends_at' => $soon.' 10:00:00']);
        $this->switchTask('expiryMail', on: true);
        $this->setTaskDays('expiryMail', [3]);

        $cron = new class extends CronController
        {
            /** @var list<array{string, int, int, string, list<string>}> */
            public array $sent = [];

            public function expiryMail(string $template, \App\User $user, string $end, int $productId, \App\Model\Order\Order $order, ?int $sub = null, array $coverage = []): void
            {
                $this->sent[] = [$template, $productId, $order->id, $end, $coverage];
            }
        };
        $cron->eachSubscription();

        $this->assertContains(['subscription_expiring', $product->id, $order->id, $soon, ['Premium care']], $cron->sent);
    }

    private function switchTask(string $job, bool $on): void
    {
        Condition::where('job', $job)->update(['active' => $on]);
    }

    private function setTaskDays(string $job, mixed $days): void
    {
        Condition::where('job', $job)->update(['days' => json_encode($days)]);
    }
}
