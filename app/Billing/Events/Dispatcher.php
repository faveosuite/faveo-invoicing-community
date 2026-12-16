<?php

declare(strict_types=1);

namespace App\Billing\Events;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Delivers undispatched outbox rows, oldest first, to each listener of their type. A row is
 * marked dispatched only when every listener handled it; otherwise it is retried on the next
 * run (listeners must therefore be safe to run twice, e.g. emails go through EmailLog::claim).
 */
class Dispatcher
{
    public const int MAX_ATTEMPTS = 10;

    /** @var array<string, list<class-string>> event type value => listener classes with handle(BillingEvent) */
    public const array LISTENERS = [
        'subscription.renewal_upcoming' => [\App\Billing\Listeners\SendBillingEmail::class],
        'invoice.issued' => [\App\Billing\Listeners\SendBillingEmail::class],
        'payment.succeeded' => [\App\Billing\Listeners\SendBillingEmail::class],
        'payment.failed' => [\App\Billing\Listeners\SendBillingEmail::class],
        'payment.action_required' => [\App\Billing\Listeners\SendBillingEmail::class],
        'payment_method.expiring' => [\App\Billing\Listeners\SendBillingEmail::class],
        'payment_method.invalid' => [\App\Billing\Listeners\SendBillingEmail::class],
        'subscription.renewed' => [\App\Billing\Listeners\SyncEntitlement::class, \App\Billing\Listeners\SendBillingEmail::class],
        'subscription.past_due' => [\App\Billing\Listeners\SendBillingEmail::class],
        'subscription.suspended' => [\App\Billing\Listeners\SyncEntitlement::class, \App\Billing\Listeners\SendBillingEmail::class],
        'subscription.resumed' => [\App\Billing\Listeners\SyncEntitlement::class],
        'subscription.cancel_scheduled' => [\App\Billing\Listeners\SendBillingEmail::class],
        'subscription.cancel_undone' => [\App\Billing\Listeners\SendBillingEmail::class],
        'subscription.cancelled' => [\App\Billing\Listeners\SyncEntitlement::class, \App\Billing\Listeners\SendBillingEmail::class],
        'subscription.auto_collect_enabled' => [\App\Billing\Listeners\SendBillingEmail::class],
        'subscription.auto_collect_disabled' => [\App\Billing\Listeners\SendBillingEmail::class],
        'payment.unknown_unresolved' => [\App\Billing\Listeners\AlertAdmin::class],
        'billing.needs_attention' => [\App\Billing\Listeners\AlertAdmin::class],
    ];

    /** @param array<string, list<class-string>> $listeners */
    public function __construct(private readonly array $listeners = self::LISTENERS)
    {
    }

    /** @return list<class-string> */
    public function listenersFor(BillingEventType $type): array
    {
        return $this->listeners[$type->value] ?? [];
    }

    /** Returns how many events were fully dispatched. */
    public function run(int $limit = 200): int
    {
        $done = 0;
        $events = BillingEvent::whereNull('dispatched_at')->where('attempts', '<', self::MAX_ATTEMPTS)
            ->orderBy('occurred_at')->limit($limit)->get();

        foreach ($events as $event) {
            try {
                foreach ($this->listenersFor($event->type) as $listener) {
                    app($listener)->handle($event);
                }
                $event->update(['dispatched_at' => now()]);
                $done++;
            } catch (Throwable $e) {
                $event->increment('attempts');
                Log::error('Billing event listener failed', ['event' => $event->id, 'type' => $event->type->value, 'error' => $e->getMessage()]);
            }
        }

        return $done;
    }
}
