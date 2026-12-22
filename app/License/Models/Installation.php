<?php

namespace App\License\Models;

use App\License\Helpers\LicenseHelper;
use App\Model\Common\Setting;
use App\Model\Product\Product;
use App\User;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Override;

/**
 * @property int $id
 * @property int $product_id
 * @property int|null $user_id
 * @property string $license_code
 * @property string|null $installation_ip
 * @property string|null $installation_domain
 * @property string|null $installation_path
 * @property string|null $installation_date
 * @property int $installation_status 1 = allowed, 0 = blocked by an admin
 * @property string|null $installation_hash
 * @property string|null $version
 * @property Carbon|null $last_check_in
 * @property int $installation_disable_ip_verification
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read License|null $license
 * @property-read Product $product
 * @property-read User|null $user
 *
 * @method static Builder<static>|Installation active()
 * @method static Builder<static>|Installation newModelQuery()
 * @method static Builder<static>|Installation newQuery()
 * @method static Builder<static>|Installation query()
 * @method static Builder<static>|Installation whereCreatedAt($value)
 * @method static Builder<static>|Installation whereId($value)
 * @method static Builder<static>|Installation whereInstallationDate($value)
 * @method static Builder<static>|Installation whereInstallationDisableIpVerification($value)
 * @method static Builder<static>|Installation whereInstallationDomain($value)
 * @method static Builder<static>|Installation whereInstallationHash($value)
 * @method static Builder<static>|Installation whereInstallationIp($value)
 * @method static Builder<static>|Installation whereInstallationPath($value)
 * @method static Builder<static>|Installation whereInstallationStatus($value)
 * @method static Builder<static>|Installation whereLicenseCode($value)
 * @method static Builder<static>|Installation whereProductId($value)
 * @method static Builder<static>|Installation whereUpdatedAt($value)
 * @method static Builder<static>|Installation whereUserId($value)
 * @method static Builder<static>|Installation whereVersion($value)
 *
 * @mixin \Eloquent
 */
class Installation extends Model
{
    /** Cache key; forgotten when the setting is saved. */
    public const string INACTIVE_DAYS = 'installation_inactive_days';

    protected $table = 'installations';

    protected $fillable = [
        'product_id',
        'user_id',
        'license_code',
        'installation_ip',
        'installation_domain',
        'installation_path',
        'installation_date',
        'installation_status',
        'installation_hash',
        'installation_disable_ip_verification',
        'version',
        'last_check_in',
    ];

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<License, $this>
     */
    public function license(): BelongsTo
    {
        return $this->belongsTo(License::class, 'license_code', 'license_code');
    }

    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function active(Builder $query): mixed
    {
        return $query->where('installation_status', 1);
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'product_id' => 'integer',
            'user_id' => 'integer',
            'installation_disable_ip_verification' => 'integer',
            'last_check_in' => 'datetime',
        ];
    }

    /** An installation seen since then is active: the days are set in Settings -> System. */
    public static function activeSince(): Carbon
    {
        return now()->subDays(self::inactiveDays());
    }

    public static function inactiveDays(): int
    {
        return (int) Cache::rememberForever(self::INACTIVE_DAYS, fn (): int => (int) (Setting::value('installation_inactive_days') ?: 7));
    }

    /**
     * The one status every page shows. Inactive only means "not seen lately": it blocks nothing and
     * still takes a place. Blocked is an admin's choice.
     *
     * @return 'active'|'inactive'|'blocked'
     */
    public function activity(): string
    {
        return match (true) {
            (int) $this->installation_status !== 1 => 'blocked',
            $this->last_check_in?->gte(self::activeSince()) ?? false => 'active',
            default => 'inactive',
        };
    }

    /** Installed with another product's license: a plugin of that product. */
    public function isPlugin(): bool
    {
        return $this->license && (int) $this->license->product_id !== $this->product_id;
    }

    /**
     * The plugins installed with each of these products, one row per plugin: those of its license, and
     * the same customer's plugins there that were bought with a license of their own.
     *
     * @param  Collection<int, covariant self>  $installations
     * @return array<int, Collection<int, self>> by installation id
     */
    public static function pluginsOf(Collection $installations): array
    {
        $place = fn (self $row): string => LicenseHelper::installationPlace($row->installation_domain, $row->installation_ip);
        $nearby = self::with(['license:id,license_code,product_id', 'product:id,name,product_type'])
            ->whereIn('installation_domain', $installations->pluck('installation_domain')->unique())
            ->where(fn (Builder $query) => $query
                ->whereIn('license_code', $installations->pluck('license_code')->unique())
                ->orWhereIn('user_id', $installations->pluck('user_id')->filter()->unique()))
            ->orderByDesc('last_check_in')->orderByDesc('id')->get()
            ->groupBy($place);

        $plugins = [];
        foreach ($installations as $installation) {
            $plugins[$installation->id] = $nearby->get($place($installation), collect())
                ->filter(fn (self $row): bool => $installation->hasPlugin($row))
                ->unique('product_id')->values();
        }

        return $plugins;
    }

    /** Whether $row, at the same place, is a plugin of this installation. */
    private function hasPlugin(self $row): bool
    {
        if (! $this->license || $this->isPlugin() || $this->isAddon() || $row->product_id === $this->product_id) {
            return false;
        }

        return $row->license_code === $this->license_code || ($this->user_id && $row->user_id === $this->user_id && $row->isAddon() && ! $row->isPlugin());
    }

    public function isAddon(): bool
    {
        return $this->product->product_type === 'addon';
    }

    /** The product this plugin is installed with, when that is known. */
    public function mainInstallation(): ?self
    {
        if (! $this->isPlugin() && ! $this->isAddon()) {
            return null;
        }

        return self::with(['license:id,license_code,product_id', 'product:id,name,product_type'])
            ->where('installation_domain', $this->installation_domain)
            ->where(fn (Builder $query) => $query->where('license_code', $this->license_code)
                ->when($this->user_id, fn (Builder $q, int $user) => $q->orWhere('user_id', $user)))
            ->orderByDesc('last_check_in')->orderByDesc('id')->get()
            ->first(fn (self $row): bool => LicenseHelper::installationPlace($row->installation_domain, $row->installation_ip) === LicenseHelper::installationPlace($this->installation_domain, $this->installation_ip)
                && $row->hasPlugin($this));
    }

    /** The same for every row samePlace() finds. */
    public function placeKey(): string
    {
        return $this->license_code.'|'.LicenseHelper::installationPlace($this->installation_domain, $this->installation_ip);
    }

    /**
     * Every row of this license at the same place: the plugins there, and repeats of a domain whose
     * server changed its IP.
     *
     * @return Builder<self>
     */
    public function samePlace(): Builder
    {
        return self::where('license_code', $this->license_code)
            ->where('installation_domain', $this->installation_domain)
            ->when(! LicenseHelper::isPublicDomain($this->installation_domain), fn (Builder $query) => $query->where('installation_ip', $this->installation_ip));
    }

    /**
     * One row per place, as the license limit counts them: the blocked one, else the last seen.
     *
     * @param  Collection<int, covariant self>  $installations  of one product
     * @return Collection<int, covariant self>
     */
    public static function onePerPlace(Collection $installations): Collection
    {
        return $installations
            ->sortByDesc(fn (self $row): array => [(int) $row->installation_status !== 1, (string) $row->last_check_in, $row->id])
            ->unique(fn (self $row): string => $row->placeKey())
            ->sortByDesc(fn (self $row): string => (string) $row->last_check_in)
            ->values();
    }
}
