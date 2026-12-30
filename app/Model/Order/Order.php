<?php

namespace App\Model\Order;

use App\BaseModel;
use App\License\Models\Installation;
use App\License\Models\InstallationLog;
use App\License\Models\License;
use App\License\Models\LicenseCallback;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Policies\OrderPolicy;
use App\Services\EntitlementSalesService;
use App\Services\EntitlementService;
use App\Traits\SystemActivityLogsTrait;
use App\User;
use App\WhatsappIntegrationUser;
use Crypt;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Override;
use Spatie\Activitylog\Models\Activity;

/**
 * @property int $id
 * @property int $number
 * @property int $invoice_item_id
 * @property int $client
 * @property string $order_status
 * @property string|null $serial_key
 * @property int|null $product
 * @property string $domain
 * @property string $price_override
 * @property string $qty
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property string $license_mode
 * @property-read Collection<int, Activity> $activitiesAsSubject
 * @property-read int|null $activities_as_subject_count
 * @property-read Collection<int, InstallationLog> $installationLogs
 * @property-read int|null $installation_logs_count
 * @property-read Collection<int, Invoice> $invoice
 * @property-read int|null $invoice_count
 * @property-read InvoiceItem|null $invoiceItem
 * @property-read Collection<int, OrderInvoiceRelation> $invoiceRelation
 * @property-read int|null $invoice_relation_count
 * @property-read Collection<int, Invoice> $invoices
 * @property-read int|null $invoices_count
 * @property-read Collection<int, Installation> $licensedInstallations
 * @property-read int|null $licensed_installations_count
 * @property-read Product|null $productRelation
 * @property-read Subscription|null $subscription
 * @property-read User|null $user
 *
 * @method static \Database\Factories\Model\Order\OrderFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Order needsRenewal()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Order newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Order newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Order query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Order whereClient($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Order whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Order whereDomain($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Order whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Order whereInvoiceItemId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Order whereLicenseMode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Order whereNumber($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Order whereOrderStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Order wherePriceOverride($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Order whereProduct($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Order whereQty($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Order whereSerialKey($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Order whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
#[UsePolicy(OrderPolicy::class)]
class Order extends BaseModel
{
    /**
     * @use HasFactory<Factory>
     */
    use HasFactory;

    use SystemActivityLogsTrait;

    protected $table = 'orders';

    protected string $logName = 'order';

    protected $fillable = ['client', 'order_status', 'invoice_item_id',
        'serial_key', 'product', 'domain', 'price_override', 'qty', 'number', 'license_mode',
    ];

    /**
     * @var array<mixed>
     */
    protected array $logAttributes = ['client', 'order_status', 'invoice_item_id',
        'serial_key', 'product', 'domain', 'price_override', 'qty', 'number', ];

    protected string $logNameColumn = 'number';

    /**
     * @var array<mixed>
     */
    protected array $logUrl = [
        'segments' => ['admin', 'orders', ':id'],
    ];

    /**
     * @return array<mixed>
     */
    protected function getMappings(): array
    {
        return [
            'client' => ['Client', fn ($value) => User::find($value)?->user_name], // @phpstan-ignore property.notFound
            'order_status' => ['Order Status', ucfirst(...)],
            'invoice_item_id' => ['Invoice Item ID', fn ($value) => $value],
            'serial_key' => ['Serial Key', fn ($value) => $value],
            'product' => ['Product', fn ($value) => Product::find($value)?->name], // @phpstan-ignore property.notFound
            'domain' => ['Domain', fn ($value) => $value],
            'price_override' => ['Price Override', fn ($value) => $value],
            'qty' => ['Quantity', fn ($value) => $value],
            'number' => ['Order Number', fn ($value) => $value],
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client');
    }

    /**
     * @return HasOne<Subscription, $this>
     */
    public function subscription(): HasOne
    {
        return $this->hasOne(Subscription::class, 'order_id');
    }

    /**
     * Extras bought on top of the plan (more units, or features switched on).
     *
     * @return HasMany<OrderEntitlement, $this>
     */
    public function extras(): HasMany
    {
        return $this->hasMany(OrderEntitlement::class);
    }

    /**
     * Orders the client still can (and should) renew: expired, not replaced by an
     * upgrade (Terminated), and with a cloud instance still behind them. The dashboard's
     * "Order Renewals" count and the list it links to must use this same rule.
     *
     * @param  Builder<static>  $query
     */
    protected function scopeNeedsRenewal(Builder $query): void
    {
        // License expiry only: a license with no end date (One Time plans, products without
        // license expiry) never comes due here, even when its updates/support have lapsed.
        $query->where('order_status', '!=', 'Terminated')
            ->whereHas('subscription', fn (\Illuminate\Contracts\Database\Query\Builder $q) => $q->where('ends_at', '<', now())->where('is_deleted', '!=', 1))
            // not while the gateway is still retrying a paying customer
            ->whereIn('id', Subscription::query()->outsideAutoRenewalGrace()->select('order_id'));
    }

    /**
     * Orders {@see state()} calls expired, as a query: not terminated, the paid term
     * (license end, else updates end) is over, and auto-renewal isn't still retrying.
     *
     * @param  Builder<static>  $query
     */
    protected function scopeExpired(Builder $query): void
    {
        $query->where('order_status', '!=', 'Terminated')
            ->whereHas('subscription', fn (\Illuminate\Contracts\Database\Query\Builder $q) => $q->whereRaw(Subscription::termEndSql().' < ?', [now()]))
            ->whereIn('id', Subscription::query()->outsideAutoRenewalGrace()->select('order_id'));
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function productRelation(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product');
    }

    // Many-to-many: one order can appear on multiple invoices (original + renewals)
    /**
     * @return BelongsToMany<Invoice, $this, Pivot>
     */
    public function invoices(): BelongsToMany
    {
        return $this->belongsToMany(
            Invoice::class,
            'order_invoice_relations',
            'order_id',
            'invoice_id'
        );
    }

    /**
     * The invoices that bought or renewed the plan (purchase, renewal, plan or agent change).
     * Every invoice for the order is linked, Stripe-style, and labelled by its type; extras
     * purchases only add a feature, so whatever reads "the plan's latest invoice" skips them.
     *
     * @return BelongsToMany<Invoice, $this, Pivot>
     */
    public function planInvoices(): BelongsToMany
    {
        return $this->invoices()->where(fn (Builder $q) => $q
            ->whereNull('invoices.metadata->type')
            ->orWhere('invoices.metadata->type', '!=', EntitlementSalesService::INVOICE_TYPE));
    }

    public function invoice(): BelongsToMany // @phpstan-ignore missingType.generics
    {
        return $this->invoices();
    }

    /**
     * The order's latest invoice when it isn't fully paid — renewing on top of it would bill
     * the customer twice. A cancelled (void) one is not owed, so it doesn't count. Shared by the admin renew button and the renew endpoint.
     */
    public function latestUnpaidInvoice(): ?Invoice
    {
        $invoice = $this->planInvoices()->where('invoices.status', '!=', 'void')->latest('invoices.id')->first();

        return $invoice && strcasecmp((string) $invoice->status, 'Success') !== 0 ? $invoice : null;
    }

    /** A renewal of this order made or paid in the last 24 hours: renewing again is usually a mistake. */
    public function renewedInLastDay(): ?Invoice
    {
        $since = now()->subDay();

        return $this->planInvoices()->where('invoices.is_renewed', 1)->whereNull('invoices.metadata->type')->where('invoices.status', 'success')
            ->where(fn ($q) => $q->where('invoices.created_at', '>=', $since)
                ->orWhereHas('payments', fn ($p) => $p->where('payments.created_at', '>=', $since)))
            ->latest('invoices.id')->first();
    }

    /**
     * Number of an unpaid plan or agent change already raised for this order. A second one
     * would charge for the same change twice, and paying both rewrites the license twice.
     */
    public function pendingCloudChangeInvoice(): ?string
    {
        $number = Invoice::where('status', '!=', 'success')
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('metadata->type', 'upgrade_downgrade')->where('metadata->old_order_id', $this->id))
                ->orWhere(fn ($q) => $q->where('metadata->type', 'agent_alteration')->where('metadata->order_id', $this->id))
                ->orWhere(fn ($q) => $q->where('metadata->type', EntitlementSalesService::INVOICE_TYPE)->where('metadata->order_id', $this->id)
                    ->where('metadata->entitlement_id', EntitlementService::agents()->id)))
            ->value('number');

        return $number === null ? null : (string) $number;
    }

    /**
     * Why an admin can't renew right now (null = renewable). A terminated order has no reason —
     * it's replaced by its upgrade order, so the button is hidden rather than explained.
     */
    public function renewBlockedReason(): ?string
    {
        if ($this->subscription?->is_deleted) {
            return (string) __('message.renew_blocked_instance_deleted');
        }

        $unpaid = $this->latestUnpaidInvoice();

        return $unpaid instanceof Invoice ? (string) __('message.renew_blocked_unpaid_invoice', ['number' => $unpaid->number]) : null;
    }

    /**
     * @return HasMany<OrderInvoiceRelation, $this>
     */
    public function invoiceRelation(): HasMany
    {
        return $this->hasMany(OrderInvoiceRelation::class, 'order_id');
    }

    // The invoice item that generated this order
    /**
     * @return BelongsTo<InvoiceItem, $this>
     */
    public function invoiceItem(): BelongsTo
    {
        return $this->belongsTo(InvoiceItem::class, 'invoice_item_id');
    }

    /**
     * The order's state as people read it: terminated, expired (the paid term is over and
     * auto-renewal isn't still retrying the charge) or active. Admin and client show the same.
     */
    public function state(): string
    {
        return match (true) {
            $this->order_status === 'Terminated' => 'terminated',
            $this->subscription?->termEndsAt()?->isPast() && ! $this->subscription->inAutoRenewalGrace() => 'expired',
            default => 'active',
        };
    }

    /** The states the admin order list shows and filters by ({@see listState()}). */
    public const array LIST_STATES = ['active', 'past_due', 'suspended', 'cancelled', 'expired', 'terminated'];

    /**
     * The order's state for the admin order list: state() with the payment states the billing
     * engine adds. Terminated first; then a renewal that is unpaid (past due, still running) or
     * unpaid past grace (suspended), a subscription the customer ended (cancelled), a term that is
     * over (expired); otherwise active. An order without a subscription is active, as in state().
     *
     * @return 'active'|'past_due'|'suspended'|'cancelled'|'expired'|'terminated'
     */
    public function listState(): string
    {
        $status = $this->subscription?->billing_status;

        return match (true) {
            $this->order_status === 'Terminated' => 'terminated',
            $status === \App\Billing\Subscriptions\BillingStatus::Suspended => 'suspended',
            $status === \App\Billing\Subscriptions\BillingStatus::PastDue => 'past_due',
            $status === \App\Billing\Subscriptions\BillingStatus::Cancelled => 'cancelled',
            $status === \App\Billing\Subscriptions\BillingStatus::Expired,
            (bool) $this->subscription?->termEndsAt()?->isPast() => 'expired',
            default => 'active',
        };
    }

    /**
     * Same rule as listState(), as a query.
     *
     * @param  Builder<Order>  $query
     */
    public function scopeInListState(Builder $query, string $state): void
    {
        $subscriptions = fn () => Subscription::query()->select('order_id');
        $termOver = Subscription::termEndSql().' < ?';
        $unpaid = ['past_due', 'suspended', 'cancelled'];
        $notTerminated = fn () => $query->where(fn ($q) => $q->whereNull('orders.order_status')->orWhere('orders.order_status', '!=', 'Terminated'));

        match ($state) {
            'terminated' => $query->where('orders.order_status', 'Terminated'),
            'past_due', 'suspended', 'cancelled' => $notTerminated()->whereIn('orders.id', $subscriptions()->where('billing_status', $state)),
            'expired' => $notTerminated()->whereIn('orders.id', $subscriptions()
                ->where(fn ($q) => $q->whereNull('billing_status')->orWhereNotIn('billing_status', $unpaid))
                ->where(fn ($q) => $q->where('billing_status', 'expired')->orWhereRaw($termOver, [now()]))),
            'active' => $notTerminated()->whereNotIn('orders.id', $subscriptions()
                ->where(fn ($q) => $q->whereIn('billing_status', [...$unpaid, 'expired'])->orWhereRaw($termOver, [now()]))),
            default => null,
        };
    }

    /**
     * Orders of one kind ({@see kind()}), as a query.
     *
     * @param  Builder<Order>  $query
     */
    public function scopeOfKind(Builder $query, string $kind): void
    {
        $cloud = cloudPopupProducts();
        $licensed = Product::where('issues_license', true)->select('id');

        match ($kind) {
            'cloud' => $query->whereIn('orders.product', $cloud),
            // An order whose product is gone issues no license either.
            'service' => $query->where(fn ($q) => $q->whereNull('orders.product')
                ->orWhere(fn ($q) => $q->whereNotIn('orders.product', $cloud)->whereNotIn('orders.product', $licensed))),
            'self_hosted' => $query->whereNotIn('orders.product', $cloud)->whereIn('orders.product', $licensed),
            default => null,
        };
    }

    /**
     * Where the order's product is installed now: the installs its license limit counts, for both
     * the admin and the client page. Plugin installs on the same server are left out (they don't
     * take a slot). One per place, most recently seen first. Servers that only appear in the log are history, not current installs.
     *
     * @return array<int, array{id: int, domain: string|null, ip: string|null, version: string|null, status: string, last_active: \Illuminate\Support\Carbon|null}>
     */
    public function currentInstalls(): array
    {
        $codes = License::where('license_order_number', $this->number)->pluck('license_code')->filter()->all();
        if ($codes === []) {
            return [];
        }

        return array_values(Installation::onePerPlace(Installation::whereIn('license_code', $codes)
            ->where('product_id', $this->getRawOriginal('product'))
            ->get())
            ->map(fn (Installation $install): array => [
                'id' => $install->id,
                'domain' => $install->installation_domain,
                'ip' => $install->installation_ip,
                'version' => $install->version,
                'status' => $install->activity(),
                'last_active' => $install->last_check_in,
            ])->all());
    }

    /**
     * Frees one installation's spot so the license can be installed somewhere else: removes it and
     * the plugin installs on the same server, and lets go of the license's domain/IP binding when it
     * pointed there. The install log stays as history. Null when the install isn't this order's.
     * Used by the admin's Unbind and the customer's Remove alike; a customer can't remove one an admin
     * blocked, as activating it again would let it back in.
     */
    public function removeInstall(int $installationId, bool $evenBlocked = true): ?Installation
    {
        $codes = License::where('license_order_number', $this->number)->pluck('license_code')->filter()->all();
        $install = Installation::whereKey($installationId)->whereIn('license_code', $codes)->first();
        if (! $install || (! $evenBlocked && $install->samePlace()->where('installation_status', '!=', 1)->exists())) {
            return null;
        }

        DB::transaction(function () use ($install): void {
            $install->samePlace()->delete();

            // A license tied to that server would refuse every other one.
            License::where('license_code', $install->license_code)
                ->where(fn ($q) => $q->where('license_domain', (string) $install->installation_domain)->orWhere('license_ip', (string) $install->installation_ip))
                ->update(['license_domain' => '', 'license_ip' => '']);
        });

        return $install;
    }

    /**
     * Installations activated against this order's issued license(s).
     *
     * Goes through License (licenses.license_order_number = orders.number),
     * not directly against orders.serial_key — Installation rows are created
     * with license_code copied from a License record
     * (see InstallationController::installationAdd()), and
     * orders.serial_key never actually matches installations.license_code.
     *
     * @return HasManyThrough<Installation, License, $this>
     */
    public function licensedInstallations(): HasManyThrough
    {
        return $this->hasManyThrough(
            Installation::class,
            License::class,
            'license_order_number', // FK on licenses referencing this order
            'license_code',         // FK on installations referencing licenses.license_code
            'number',               // local key on orders
            'license_code'          // local key on licenses
        );
    }

    /**
     * Check-in log of this order's installs (domain, IP, version, last active) —
     * what the order page shows. Same license hop as licensedInstallations().
     *
     * @return HasManyThrough<InstallationLog, License, $this>
     */
    public function installationLogs(): HasManyThrough
    {
        return $this->hasManyThrough(
            InstallationLog::class,
            License::class,
            'license_order_number',
            'license_code',
            'number',
            'license_code'
        );
    }

    /**
     * What the customer bought: 'cloud' (we host it), 'service' (the product issues no
     * license: a service or a plain download), or 'self_hosted' (a licensed install).
     * Every order carries a serial_key, so the key alone doesn't tell them apart.
     *
     * @return 'cloud'|'service'|'self_hosted'
     */
    public function kind(): string
    {
        return match (true) {
            in_array($this->getRawOriginal('product'), cloudPopupProducts()) => 'cloud',
            // Read the flag itself: callers often load productRelation with only a few columns.
            ! Product::whereKey($this->getRawOriginal('product'))->value('issues_license') => 'service',
            default => 'self_hosted',
        };
    }

    /**
     * Domains this order is installed on, most recently active first, excluding
     * the cloud central domain — the tenant(s) to act on when the order goes away.
     *
     * Reads installation_logs as well as installations: a license reissue (e.g. a
     * cloud agent change) deletes the installations rows, but the tenant keeps
     * checking in, which only writes installation_logs.
     *
     * @return \Illuminate\Support\Collection<int, string>
     */
    public function installedDomains(): \Illuminate\Support\Collection
    {
        // Match on the license minus its last four digits, not the exact code: a cloud
        // agent change rewrites those digits (the seat count) in billing, but the tenant
        // keeps checking in with the code it still holds until the cloud applies the
        // change. An exact match would lose the tenant the moment that push fails.
        $prefixes = License::where('license_order_number', $this->number)
            ->pluck('license_code')
            ->map(fn ($code): string => strlen((string) $code) > 4 ? substr((string) $code, 0, -4) : (string) $code)
            ->filter()
            ->unique()
            ->values();

        if ($prefixes->isEmpty()) {
            return collect();
        }

        $byPrefix = fn ($query) => $query->where(function ($q) use ($prefixes): void {
            foreach ($prefixes as $prefix) {
                $q->orWhere('license_code', 'like', $prefix.'%');
            }
        });

        return $byPrefix(InstallationLog::query())
            ->latest('installation_last_active_date')
            ->pluck('installation_domain')
            ->merge($byPrefix(Installation::query())->latest('updated_at')->pluck('installation_domain'))
            ->filter()
            ->reject(fn ($domain): bool => $domain === cloudCentralDomain())
            ->unique()
            ->values();
    }

    /**
     * The cloud order a tenant domain belongs to (newest order wins).
     */
    public static function idForDomain(string $domain): ?int
    {
        return static::idsForDomains([$domain])[strtolower($domain)] ?? null;
    }

    /**
     * {@see idForDomain} for many domains in one query.
     *
     * @param  array<int, string>  $domains
     * @return array<string, int> lower-cased domain => order id
     */
    public static function idsForDomains(array $domains): array
    {
        if ($domains === []) {
            return [];
        }

        $codes = Installation::whereIn('installation_domain', $domains)->select('installation_domain', 'license_code')
            ->union(InstallationLog::whereIn('installation_domain', $domains)->select('installation_domain', 'license_code'));

        return \DB::query()->fromSub($codes, 'd')
            ->join('licenses', 'licenses.license_code', '=', 'd.license_code')
            ->join('orders', 'orders.number', '=', 'licenses.license_order_number')
            ->whereIn('orders.product', cloudPopupProducts())
            ->groupBy('d.installation_domain')
            ->selectRaw('d.installation_domain as domain, MAX(orders.id) as id')
            ->pluck('id', 'domain')
            ->mapWithKeys(fn ($id, $domain): array => [strtolower((string) $domain) => (int) $id])
            ->all();
    }

    #[Override]
    public function delete(): bool
    {
        // Stop billing first (auto charges, open renewal invoice), or the client keeps being charged for a deleted order.
        try {
            resolve(\App\Billing\Subscriptions\SubscriptionActions::class)->closeForOrder($this); // whoever deletes it sends the email
        } catch (\Throwable $throwable) {
            \Logger::exception($throwable);
        }

        $this->invoices()->detach();
        $this->subscription()->delete();
        WhatsappIntegrationUser::where('order_id', $this->id)->delete();

        // The license and everything tied to it go with the order, as the admin license delete does
        // (license_plugins cascade). license_reports stay as the audit trail.
        $codes = License::where('license_order_number', $this->number)->pluck('license_code');
        Installation::whereIn('license_code', $codes)->delete();
        InstallationLog::whereIn('license_code', $codes)->delete();
        LicenseCallback::whereIn('license_code', $codes)->delete();
        License::where('license_order_number', $this->number)->delete();

        return (bool) parent::delete();
    }

    /**
     * @return Attribute<mixed, mixed>
     */
    protected function orderStatus(): Attribute
    {
        return Attribute::make(get: function ($value): string {
            return ucfirst((string) $value);
        });
    }

    /**
     * @return Attribute<mixed, mixed>
     */
    protected function serialKey(): Attribute
    {
        return Attribute::make(get: function ($value) {
            try {
                return Crypt::decrypt($value);
            } catch (DecryptException) {
                return $value;
            }
        });
    }

    /**
     * @return Attribute<mixed, mixed>
     */
    protected function domain(): Attribute
    {
        return Attribute::make(get: function ($value) {
            if (Str::endsWith($value, '/')) {
                return substr_replace($value, '', -1, 0);
            }

            return $value;
        }, set: function ($value): array {
            return ['domain' => $this->get_domain($value)];
        });
    }

    public function get_domain(mixed $url): string
    {
        $pieces = parse_url((string) $url);
        $pieces = is_array($pieces) ? $pieces : [];

        $domain = $pieces['host'] ?? '';
        if (preg_match('/(?P<domain>[a-z0-9][a-z0-9\-]{1,63}\.[a-z\.]{2,6})$/i', $domain, $regs)) {
            return $regs['domain'];
        }

        if (! $domain) {
            $domain = $pieces['path'] ?? '';
        }

        return strtolower($domain);
    }

    public static function getOrderLink(mixed $orderId, string $url = 'orders'): string
    {
        $order = Order::where('id', $orderId)->select('id', 'number')->first();
        if ($order) {
            return url($url.'/'.$order->id);
        }

        return '--';
    }
}
