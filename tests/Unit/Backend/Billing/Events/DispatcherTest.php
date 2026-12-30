<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing\Events;

use App\Billing\Events\BillingEvent;
use App\Billing\Events\BillingEventType;
use App\Billing\Events\Dispatcher;
use App\Billing\Events\EmailLog;
use App\Billing\Events\Recorder;
use App\User;
use RuntimeException;
use Tests\DBTestCase;

class DispatcherTest extends DBTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SpyListener::$handled = [];
        BillingEvent::query()->whereNull('dispatched_at')->update(['dispatched_at' => now()]); // only this test's events
    }

    public function test_dispatch_marks_dispatched_and_calls_each_listener_once(): void
    {
        $event = $this->recordWith([BillingEventType::PaymentSucceeded->value => [SpyListener::class]]);

        $this->assertSame(1, resolve(Dispatcher::class)->run());
        $this->assertSame(0, resolve(Dispatcher::class)->run());

        $this->assertSame([$event->id], SpyListener::$handled);
        $this->assertNotNull($event->fresh()->dispatched_at);
    }

    public function test_failing_listener_keeps_event_undispatched_and_increments_attempts(): void
    {
        $event = $this->recordWith([BillingEventType::PaymentSucceeded->value => [FailingListener::class]]);

        resolve(Dispatcher::class)->run();

        $fresh = $event->fresh();
        $this->assertNull($fresh->dispatched_at);
        $this->assertSame(1, $fresh->attempts);
    }

    public function test_email_log_claim_is_true_once_then_false(): void
    {
        $user = User::factory()->create();

        $this->assertTrue(EmailLog::claim('payment_failed', 'attempt:1', $user->id));
        $this->assertFalse(EmailLog::claim('payment_failed', 'attempt:1', $user->id));
        $this->assertTrue(EmailLog::claim('payment_failed', 'attempt:2', $user->id));
    }

    /** @param array<string, list<class-string>> $listeners */
    private function recordWith(array $listeners): BillingEvent
    {
        $this->app->instance(Dispatcher::class, new Dispatcher($listeners));

        return resolve(Recorder::class)->record(BillingEventType::PaymentSucceeded, User::factory()->create());
    }
}

class SpyListener
{
    /** @var list<string> */
    public static array $handled = [];

    public function handle(BillingEvent $event): void
    {
        self::$handled[] = $event->id;
    }
}

class FailingListener
{
    public function handle(BillingEvent $event): void
    {
        throw new RuntimeException('mail server down');
    }
}
