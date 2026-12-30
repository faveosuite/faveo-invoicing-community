<?php

declare(strict_types=1);

namespace App\Model\Payment;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The webhook inbox: one row per gateway event, keyed on the gateway's own
 * event id. The unique constraint makes storing an event atomic, so a
 * redelivery is recognised as a duplicate. The payload is kept so a failed
 * event can be processed again (see WebhookInbox and payments:replay).
 *
 * @property int $id
 * @property string $gateway
 * @property string $event_id
 * @property array<mixed>|null $payload
 * @property Carbon|null $received_at
 * @property Carbon|null $processed_at
 * @property int $attempts
 * @property string|null $last_error
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GatewayEvent newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GatewayEvent newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GatewayEvent query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GatewayEvent whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GatewayEvent whereEventId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GatewayEvent whereGateway($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GatewayEvent whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GatewayEvent whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class GatewayEvent extends Model
{
    protected $table = 'gateway_events';

    protected $fillable = ['gateway', 'event_id', 'payload', 'received_at', 'processed_at', 'attempts', 'last_error'];

    protected $casts = [
        'payload' => 'array',
        'received_at' => 'datetime',
        'processed_at' => 'datetime',
        'attempts' => 'integer',
    ];
}
