<?php

declare(strict_types=1);

namespace App\Billing\Events;

use Illuminate\Database\Eloquent\Model;

/**
 * Writes a billing fact to the outbox. Call it inside the same transaction as the change it
 * describes: if the change rolls back, so does the event. Delivery is `billing:dispatch-events`.
 */
class Recorder
{
    /** @param array<string, mixed> $payload */
    public function record(BillingEventType $type, Model $subject, array $payload = []): BillingEvent
    {
        return BillingEvent::create([
            'type' => $type,
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => (int) $subject->getKey(),
            'payload' => $payload,
            'occurred_at' => now(),
        ]);
    }
}
