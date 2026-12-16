<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing\Events;

use App\Billing\Events\BillingEvent;
use App\Billing\Events\BillingEventType;
use App\Billing\Events\Recorder;
use App\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\DBTestCase;

class RecorderTest extends DBTestCase
{
    public function test_record_saves_type_subject_and_payload(): void
    {
        $user = User::factory()->create();

        $event = resolve(Recorder::class)->record(BillingEventType::PaymentSucceeded, $user, ['amount_minor' => 500]);

        $this->assertSame('payment.succeeded', $event->fresh()->type->value);
        $this->assertSame($user->getMorphClass(), $event->subject_type);
        $this->assertSame($user->id, $event->subject_id);
        $this->assertSame(['amount_minor' => 500], $event->payload);
        $this->assertNull($event->dispatched_at);
    }

    public function test_record_inside_rolled_back_transaction_leaves_no_row(): void
    {
        $user = User::factory()->create();
        $before = BillingEvent::count();

        try {
            DB::transaction(function () use ($user): void {
                resolve(Recorder::class)->record(BillingEventType::PaymentFailed, $user);

                throw new RuntimeException('roll back');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame($before, BillingEvent::count());
    }
}
