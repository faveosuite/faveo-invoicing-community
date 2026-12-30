<?php

declare(strict_types=1);

namespace App\Billing\Events;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property BillingEventType $type
 * @property string $subject_type
 * @property int $subject_id
 * @property array<string, mixed> $payload
 * @property \Illuminate\Support\Carbon $occurred_at
 * @property \Illuminate\Support\Carbon|null $dispatched_at
 * @property int $attempts
 */
class BillingEvent extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'billing_events';

    protected $fillable = ['type', 'subject_type', 'subject_id', 'payload', 'occurred_at', 'dispatched_at', 'attempts'];

    protected function casts(): array
    {
        return [
            'type' => BillingEventType::class,
            'payload' => 'array',
            'occurred_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'subject_id' => 'integer',
            'attempts' => 'integer',
        ];
    }
}
