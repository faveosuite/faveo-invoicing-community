<?php

namespace App\Model\Product;

use App\License\Models\VersionCallback;
use App\License\Models\VersionInstallation;
use App\Model\Order\Order;
use App\Services\ReleaseFiles;
use App\Traits\SystemActivityLogsTrait;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Override;
use Spatie\Activitylog\Models\Activity;

/**
 * @property int $id
 * @property int $product_id
 * @property string $title
 * @property string $description
 * @property string $version
 * @property string $file
 * @property string|null $version_expire_date
 * @property int $version_install_count
 * @property int $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property int $is_private
 * @property int $is_restricted
 * @property string|null $dependencies
 * @property int $is_pre_release
 * @property string $release_type
 * @property-read Collection<int, Activity> $activitiesAsSubject
 * @property-read int|null $activities_as_subject_count
 * @property-read Collection<int, VersionCallback> $callbacks
 * @property-read int|null $callbacks_count
 * @property-read Collection<int, VersionInstallation> $installations
 * @property-read int|null $installations_count
 * @property-read Order|null $order
 * @property-read Product $product
 *
 * @method static Builder<static>|ProductUpload active()
 * @method static \Database\Factories\Model\Product\ProductUploadFactory factory($count = null, $state = [])
 * @method static Builder<static>|ProductUpload newModelQuery()
 * @method static Builder<static>|ProductUpload newQuery()
 * @method static Builder<static>|ProductUpload query()
 * @method static Builder<static>|ProductUpload whereCreatedAt($value)
 * @method static Builder<static>|ProductUpload whereDependencies($value)
 * @method static Builder<static>|ProductUpload whereDescription($value)
 * @method static Builder<static>|ProductUpload whereFile($value)
 * @method static Builder<static>|ProductUpload whereId($value)
 * @method static Builder<static>|ProductUpload whereIsPreRelease($value)
 * @method static Builder<static>|ProductUpload whereIsPrivate($value)
 * @method static Builder<static>|ProductUpload whereIsRestricted($value)
 * @method static Builder<static>|ProductUpload whereProductId($value)
 * @method static Builder<static>|ProductUpload whereReleaseType($value)
 * @method static Builder<static>|ProductUpload whereStatus($value)
 * @method static Builder<static>|ProductUpload whereTitle($value)
 * @method static Builder<static>|ProductUpload whereUpdatedAt($value)
 * @method static Builder<static>|ProductUpload whereVersion($value)
 * @method static Builder<static>|ProductUpload whereVersionExpireDate($value)
 * @method static Builder<static>|ProductUpload whereVersionInstallCount($value)
 *
 * @mixin \Eloquent
 */
class ProductUpload extends Model
{
    /**
     * @use HasFactory<Factory>
     */
    use HasFactory;

    use SystemActivityLogsTrait;

    protected $table = 'product_uploads';

    /**
     * The only release types the update check (HomeController) offers to customers —
     * anything else (e.g. a stray 'rc' from the release API) would never be offered.
     */
    public const array RELEASE_TYPES = ['official', 'pre_release', 'beta'];

    /** A version's zip goes with it, or when another zip replaces it, unless something else uses the zip. */
    #[Override]
    protected static function booted(): void
    {
        static::updated(function (self $upload): void {
            if ($upload->wasChanged('file')) {
                resolve(ReleaseFiles::class)->deleteUnused($upload->getPrevious()['file'] ?? null);
            }
        });
        static::deleted(function (self $upload): void {
            resolve(ReleaseFiles::class)->deleteUnused($upload->file);

            // The product's current version was this one: back to the newest one left. GitHub products take theirs from GitHub.
            $newest = self::where('product_id', $upload->product_id)->latest('id')->value('version');
            Product::whereKey($upload->product_id)->where('version', $upload->version)
                ->where(fn (Builder $query) => $query->whereNull('github_repository')->orWhere('github_repository', ''))
                ->update(['version' => (string) $newest]);
        });
    }

    /**
     * Release types a customer on $channel may receive: beta also gets RC and
     * official builds, RC also gets official. 'rc' is accepted as pre_release.
     *
     * @return list<string>
     */
    public static function releasesForChannel(?string $channel): array
    {
        return match ($channel) {
            'beta' => ['beta', 'pre_release', 'official'],
            'pre_release', 'rc' => ['pre_release', 'official'],
            default => ['official'],
        };
    }

    protected $fillable = ['product_id', 'title', 'description', 'version', 'file', 'is_private', 'is_restricted', 'release_type', 'dependencies', 'version_expire_date', 'version_install_count', 'status'];

    protected string $logName = 'product';

    protected string $logNameColumn = 'Settings';

    /**
     * @var array<mixed>
     */
    protected array $logAttributes = [
        'product_id', 'title', 'version', 'file', 'is_private', 'is_restricted', 'release_type',
    ];

    /**
     * @var array<mixed>
     */
    protected array $logUrl = [
        'segments' => ['admin', 'products', ':product_id', 'versions', ':id', 'edit'],
    ];

    /**
     * @return array<mixed>
     */
    protected function getMappings(): array
    {
        return [
            'product_id' => ['Product', fn ($value) => Product::find($value)?->name], // @phpstan-ignore property.notFound
            'title' => ['Title', fn ($value) => $value],
            'version' => ['Version', fn ($value) => $value],
            'file' => ['File', fn ($value) => $value],
            'is_private' => ['Is Private', fn ($value): array|string => $value === 1 ? __('message.yes') : __('message.no')],
            'is_restricted' => ['Is Restricted', fn ($value): array|string => $value === 1 ? __('message.yes') : __('message.no')],
            'release_type' => ['Release Type', ucfirst(...)],
        ];
    }

    /**
     * Creates a release row and bumps the product's current version. Shared by
     * the admin single-product screen (ProductController::productUploadCreate)
     * and the one-build-many-products path (AppliesBuildToProducts), which the
     * admin screen and the third-party API both reach, so one release contract
     * serves every caller.
     *
     * @param  array<mixed>  $validated
     */
    public static function createRelease(Product $product, string $title, string $file, string $version, array $validated, bool $isPrivate, bool $isRestricted): void
    {
        self::create([
            'product_id' => $product->id,
            'title' => $title,
            'description' => (string) ($validated['description'] ?? ''), // optional; column is NOT NULL
            'version' => $version,
            'file' => $file,
            'is_private' => $isPrivate,
            'is_restricted' => $isRestricted,
            'release_type' => $validated['release_type'],
            'dependencies' => self::encodeDependencies($validated['dependencies']),
        ]);

        $product->update(['version' => $version]);
    }

    /**
     * Stored double-encoded (a JSON string inside JSON) — the format every
     * existing row has and installed Faveo instances parse: they json_decode
     * the accessor value (AddOnUpdateController, AutoUpdateController) and
     * double-decode the raw column (Jobs/Acceptor). Single-encoding breaks them.
     *
     * @param  array<mixed>  $dependencies
     */
    public static function encodeDependencies(array $dependencies): string
    {
        return (string) json_encode(json_encode($dependencies));
    }

    /**
     * Reads both the double-encoded format and single-encoded rows.
     *
     * @return array<mixed>
     */
    public static function decodeDependencies(?string $raw): array
    {
        $decoded = json_decode((string) $raw, associative: true);

        if (is_string($decoded)) {
            $decoded = json_decode($decoded, associative: true);
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id', 'id');
    }

    // Thin wrapper kept for its call sites (ExtendedBaseProductController,
    // DeployController, DownloadFileController) — every version upload is a
    // single file now, but they resolve through this method rather than
    // reading ->file directly.
    public function resolvedFile(): ?string
    {
        return $this->file;
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return HasMany<VersionCallback, $this>
     */
    public function callbacks(): HasMany
    {
        return $this->hasMany(VersionCallback::class, 'version_id');
    }

    /**
     * @return HasMany<VersionInstallation, $this>
     */
    public function installations(): HasMany
    {
        return $this->hasMany(VersionInstallation::class, 'version_id');
    }

    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function active(Builder $query): mixed
    {
        return $query->where(function (\Illuminate\Contracts\Database\Query\Builder $q): void {
            $q->where('status', 1);
        });
    }

    /**
     * @return Attribute<mixed, mixed>
     */
    protected function dependencies(): Attribute
    {
        return Attribute::make(get: function ($value) {
            return json_decode((string) $value);
        });
    }
}
