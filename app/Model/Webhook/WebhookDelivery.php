<?php

declare(strict_types=1);

namespace App\Model\Webhook;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One event sent (or to be sent) to one endpoint, with its attempts.
 *
 * @property int $id
 * @property int $endpoint_id
 * @property string $delivery_id
 * @property string $event_id
 * @property string $event
 * @property array<string, mixed> $payload
 * @property int $attempt
 * @property string $status
 * @property int|null $response_code
 * @property string|null $response_body
 * @property string|null $error
 * @property Carbon|null $next_attempt_at
 * @property Carbon|null $delivered_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read WebhookEndpoint|null $endpoint
 */
class WebhookDelivery extends Model
{
    public const PENDING = 'pending';

    public const SUCCESS = 'success';

    public const FAILED = 'failed';

    protected $table = 'webhook_deliveries';

    protected $fillable = ['endpoint_id', 'delivery_id', 'event_id', 'event', 'payload', 'attempt', 'status', 'response_code', 'response_body', 'error', 'next_attempt_at', 'delivered_at'];

    protected $casts = [
        'endpoint_id' => 'integer',
        'payload' => 'array',
        'attempt' => 'integer',
        'response_code' => 'integer',
        'next_attempt_at' => 'datetime',
        'delivered_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<WebhookEndpoint, $this>
     */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(WebhookEndpoint::class, 'endpoint_id');
    }
}
