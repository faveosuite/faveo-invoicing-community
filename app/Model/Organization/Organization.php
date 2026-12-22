<?php

declare(strict_types=1);

namespace App\Model\Organization;

use App\User;
use Database\Factories\Model\Organization\OrganizationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A staff-only grouping of clients (a company). Never exposed to the client panel.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property int|null $account_manager_id
 * @property int|null $sales_manager_id
 * @property string|null $notes
 * @property int|null $created_by
 * @property string $source
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Organization extends Model
{
    /** @use HasFactory<OrganizationFactory> */
    use HasFactory;

    use SoftDeletes;

    public const ROLES = ['member', 'owner', 'billing_contact', 'technical_contact'];

    public const SOURCES = ['manual', 'backfill', 'api'];

    /** The staff member who sells to the organisation (users.id). */
    public const SALES_MANAGER_ID = 'sales_manager_id';

    protected $table = 'organizations';

    protected $fillable = ['name', 'slug', 'account_manager_id', self::SALES_MANAGER_ID, 'notes', 'created_by', 'source'];

    protected $casts = [self::SALES_MANAGER_ID => 'integer'];

    /**
     * @return BelongsToMany<User, $this>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'organization_user')
            ->withPivot(['role', 'is_primary', 'added_by'])
            ->withTimestamps();
    }

    /**
     * @return HasMany<OrganizationDomain, $this>
     */
    public function domains(): HasMany
    {
        return $this->hasMany(OrganizationDomain::class);
    }

    /**
     * @return HasMany<OrganizationExternalRef, $this>
     */
    public function externalRefs(): HasMany
    {
        return $this->hasMany(OrganizationExternalRef::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function accountManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'account_manager_id');
    }

    /**
     * The staff member who sells to this organisation.
     *
     * @return BelongsTo<User, $this>
     */
    public function salesManager(): BelongsTo
    {
        return $this->belongsTo(User::class, self::SALES_MANAGER_ID);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Ids of the clients that belong to this organisation.
     *
     * @return list<int>
     */
    public function memberIds(): array
    {
        return array_values($this->members()->pluck('users.id')->map(fn ($id): int => (int) $id)->all());
    }

    /**
     * Sub-query of the user ids in a live organisation, for "members of organisation X" list filters.
     * A deleted organisation keeps its membership rows, so it must match nobody, as an unknown id does.
     */
    public static function liveMemberIdsQuery(int $organizationId): QueryBuilder
    {
        return DB::table('organization_user')
            ->join('organizations', 'organizations.id', '=', 'organization_user.organization_id')
            ->where('organization_user.organization_id', $organizationId)
            ->whereNull('organizations.deleted_at')
            ->select('organization_user.user_id');
    }

    public static function uniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::limit(Str::slug($name), 180, '') ?: 'organization';
        $slug = $base;
        $i = 2;
        while (static::withTrashed()->where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }

    /**
     * Normalised name for low-confidence matching: lower-case, no legal suffixes or punctuation.
     */
    public static function normaliseName(string $name): string
    {
        $name = Str::lower(Str::ascii($name));
        $name = (string) preg_replace('/[^a-z0-9 ]+/', ' ', $name);
        $name = (string) preg_replace('/\b(ltd|limited|inc|incorporated|pvt|private|llc|llp|gmbh|co|corp|corporation|company|plc|sa|ag|bv|the)\b/', ' ', $name);

        return trim((string) preg_replace('/\s+/', ' ', $name));
    }
}
