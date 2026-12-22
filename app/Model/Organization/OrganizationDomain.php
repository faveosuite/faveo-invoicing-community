<?php

declare(strict_types=1);

namespace App\Model\Organization;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $organization_id
 * @property string $domain
 * @property bool $verified
 */
class OrganizationDomain extends Model
{
    protected $fillable = ['organization_id', 'domain', 'verified'];

    protected $casts = ['verified' => 'boolean'];

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
