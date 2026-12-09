<?php

declare(strict_types=1);

namespace App\Model\Organization;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A link from an organisation to a record in another system (e.g. system "faveo").
 *
 * @property int $id
 * @property int $organization_id
 * @property string $system
 * @property string $external_id
 * @property string|null $external_url
 * @property array<string, mixed>|null $meta
 * @property string|null $linked_by
 */
class OrganizationExternalRef extends Model
{
    protected $fillable = ['organization_id', 'system', 'external_id', 'external_url', 'meta', 'linked_by'];

    protected $casts = ['meta' => 'array'];

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
