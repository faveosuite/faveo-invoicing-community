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
    /** The system id Faveo Helpdesk links are stored under. */
    public const FAVEO = 'faveo';

    /**
     * Other spellings of a system id that name the same system; they are stored and looked up
     * under the canonical id, so one Helpdesk organisation cannot be linked twice.
     */
    public const SYSTEM_ALIASES = ['faveo_helpdesk' => self::FAVEO, 'faveo-helpdesk' => self::FAVEO];

    protected $fillable = ['organization_id', 'system', 'external_id', 'external_url', 'meta', 'linked_by'];

    /**
     * The canonical, lower-case id of an external system: "Faveo_Helpdesk" → "faveo".
     */
    public static function normalizeSystem(string $system): string
    {
        $system = strtolower(trim($system));

        return self::SYSTEM_ALIASES[$system] ?? $system;
    }

    protected $casts = ['meta' => 'array'];

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
