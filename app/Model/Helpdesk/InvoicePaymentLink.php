<?php

declare(strict_types=1);

namespace App\Model\Helpdesk;

use App\Model\Order\Invoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A signed guest payment link for one invoice. The link carries a random nonce; only its hash is
 * stored, so a database read never yields a working link.
 *
 * @property int $id
 * @property int $invoice_id
 * @property string $nonce_hash
 * @property Carbon $expires_at
 * @property int|null $created_by
 * @property string $source
 * @property Carbon|null $revoked_at
 * @property int|null $revoked_by
 * @property Carbon|null $used_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Invoice|null $invoice
 */
class InvoicePaymentLink extends Model
{
    protected $table = 'invoice_payment_links';

    protected $fillable = ['invoice_id', 'nonce_hash', 'expires_at', 'created_by', 'source', 'revoked_at', 'revoked_by', 'used_at'];

    protected $hidden = ['nonce_hash'];

    protected $casts = [
        'invoice_id' => 'integer',
        'created_by' => 'integer',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
        'used_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }

    public function status(): string
    {
        return match (true) {
            $this->revoked_at !== null => 'revoked',
            $this->expires_at->isPast() => 'expired',
            $this->used_at !== null => 'used',
            default => 'active',
        };
    }
}
