<?php

declare(strict_types=1);

namespace App\Model\Organization;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A proposed organisation built by organizations:suggest from clients' company names and
 * corporate e-mail domains. Staff accept, merge or ignore it; nothing is created on its own.
 *
 * @property int $id
 * @property string $key
 * @property string $name
 * @property string|null $domain
 * @property list<int> $user_ids
 * @property int $score
 * @property string $status
 * @property int|null $organization_id
 * @property int|null $resolved_by
 * @property Carbon|null $resolved_at
 * @property array{added_user_ids?: list<int>, added_domain?: string|null, created_organization?: bool}|null $resolution
 */
class OrganizationSuggestion extends Model
{
    public const PENDING = 'pending';

    public const ACCEPTED = 'accepted';

    /** Its clients were added to an existing organisation instead of a new one. */
    public const MERGED = 'merged';

    public const IGNORED = 'ignored';

    public const STRONG = 3;

    public const MEDIUM = 2;

    public const WEAK = 1;

    protected $table = 'organization_suggestions';

    protected $fillable = ['key', 'name', 'domain', 'user_ids', 'score', 'status', 'organization_id', 'resolved_by', 'resolved_at', 'resolution'];

    protected $casts = [
        'user_ids' => 'array',
        'score' => 'integer',
        'resolved_at' => 'datetime',
        'resolution' => 'array',
    ];

    public static function strength(int $score): string
    {
        return match (true) {
            $score >= self::STRONG => 'strong',
            $score === self::MEDIUM => 'medium',
            default => 'weak',
        };
    }
}
