<?php

declare(strict_types=1);

namespace App\Model\Webhook;

use App\Services\Webhooks\WebhookErrors;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A URL that receives signed event notifications (outbound webhooks).
 *
 * @property int $id
 * @property string $url
 * @property string $secret
 * @property list<string> $events
 * @property bool $active
 * @property string|null $description
 * @property int|null $created_by
 * @property string|null $token_id
 * @property int $failure_count
 * @property Carbon|null $failing_since
 * @property Carbon|null $disabled_at
 * @property Carbon|null $last_success_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class WebhookEndpoint extends Model
{
    protected $table = 'webhook_endpoints';

    protected $fillable = ['url', 'secret', 'events', 'active', 'description', 'created_by', 'token_id', 'failure_count', 'failing_since', 'disabled_at', 'last_success_at'];

    protected $hidden = ['secret'];

    protected $casts = [
        'secret' => 'encrypted',
        'events' => 'array',
        'active' => 'boolean',
        'failure_count' => 'integer',
        'created_by' => 'integer',
        'failing_since' => 'datetime',
        'disabled_at' => 'datetime',
        'last_success_at' => 'datetime',
    ];

    /**
     * Nothing is sent to an endpoint that is switched off (by a person or after repeated failures),
     * and turning it on again does not send what was queued. Its queued deliveries are closed when
     * it is switched off, so the log does not show them as pending with a next attempt that will
     * never happen.
     */
    protected static function booted(): void
    {
        static::updated(function (self $endpoint): void {
            if ($endpoint->wasChanged('active') && ! $endpoint->active) {
                // A delivery that was tried keeps the reason its last attempt failed; one never
                // tried says it was not sent because the endpoint was turned off.
                $endpoint->deliveries()->where('status', WebhookDelivery::PENDING)->whereNull('error')
                    ->update(['error' => WebhookErrors::ENDPOINT_DISABLED]);
                $endpoint->deliveries()->where('status', WebhookDelivery::PENDING)
                    ->update(['status' => WebhookDelivery::FAILED, 'next_attempt_at' => null]);
            }
        });
    }

    /**
     * @return HasMany<WebhookDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class, 'endpoint_id');
    }

    public function listensTo(string $event): bool
    {
        return in_array('*', $this->events, true) || in_array($event, $this->events, true);
    }
}
