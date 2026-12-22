<?php

declare(strict_types=1);

namespace App\Model\Helpdesk;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The stored outcome of a Helpdesk write sent with an Idempotency-Key header.
 *
 * @property int $id
 * @property string $owner
 * @property string $idempotency_key
 * @property string $request_hash
 * @property int|null $status_code
 * @property string|null $response
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class IdempotencyKey extends Model
{
    protected $table = 'api_idempotency_keys';

    protected $fillable = ['owner', 'idempotency_key', 'request_hash', 'status_code', 'response'];

    protected $casts = ['status_code' => 'integer'];
}
