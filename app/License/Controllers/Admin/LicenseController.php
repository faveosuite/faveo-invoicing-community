<?php

namespace App\License\Controllers\Admin;

use Illuminate\Support\Str;
use App\Enums\FaveoStatusCode;
use App\Http\Controllers\Controller;
use App\License\Helpers\LicenseHelper;
use App\License\Models\Installation;
use App\License\Models\InstallationLog;
use App\License\Models\License;
use App\License\Models\LicenseCallback;
use App\License\Models\LicenseOption;
use App\License\Requests\LicenseRequest;
use App\Model\Order\Order;
use App\Model\Product\Product;
use App\Model\Product\ProductUpload;
use App\Services\EntitlementService;
use App\Services\OrderEmails;
use App\User;
use Exception;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LicenseController extends Controller
{
    public function __construct()
    {
        $this->ip_address = request()->server('REMOTE_ADDR'); // @phpstan-ignore property.notFound
    }

    public function licenseAdd(LicenseRequest $request): JsonResponse
    {
        $this->tidy($request);
        $errors = $this->fieldErrors($request, null);
        if ($errors !== []) {
            return errorResponse($errors, FaveoStatusCode::ValidationError->value);
        }

        // Linked to an order: what is left empty comes from the order.
        $order = $request->input('license_order_number') ? Order::where('number', $request->input('license_order_number'))->first() : null;
        $subscription = $order?->subscription;

        $license = DB::transaction(function () use ($request, $order, $subscription): License {
            $license = License::create([
                'product_id' => $request->integer('product_id'),
                'user_id' => $request->input('client_id') ?: $order?->client,
                'license_code' => $request->input('license_code') ?: ($order?->serial_key ?: $this->newCode($request->integer('agents'))),
                'license_order_number' => $request->input('license_order_number') ?: null,
                'license_ip' => $request->input('license_ip'),
                'license_domain' => $request->input('license_domain'),
                'license_machine_id' => $request->input('license_machine_id'),
                'license_require_domain' => $request->input('license_require_domain') ?? 0,
                'license_limit' => $request->input('license_limit') ?? 1, // 0 = unlimited
                'license_date' => now(),
                'license_cancel_date' => $request->input('license_status') == 1 ? null : now(),
                'license_expire_date' => $request->input('license_expire_date') ?: EntitlementService::day($subscription?->ends_at),
                'license_comments' => $request->input('license_comments'),
                'license_status' => $request->input('license_status'),
            ]);

            // The order's plan gives the license its features and dates, as when the order was placed.
            if ($subscription) {
                $entitlements = resolve(EntitlementService::class);
                $dates = $entitlements->currentDates($subscription)
                    ?: $entitlements->dateEnds($subscription->plan_id, 'purchase', EntitlementService::day($license->license_expire_date));
                $entitlements->grant($license, $subscription->plan_id);
                $entitlements->writeDates($license, $dates);
                $this->syncSubscriptionDates($license);
            }

            return $license;
        });
        LicenseHelper::logAdminAction('created', 'Created '.LicenseHelper::licenseName($license->license_code, $license->license_order_number));

        return successResponse(__('license::lang.adddd'), $license->license_code, 201);
    }

    /** A code nobody has: 12 random characters, then the agents in 4 digits (0000 = unlimited). */
    private function newCode(int $agents): string
    {
        do {
            $code = strtoupper(Str::random(12)).sprintf('%04d', $agents);
        } while (License::where('license_code', $code)->exists());

        return $code;
    }

    public function licenseUpdate(Request $request): JsonResponse
    {
        /** @var License|null $license */
        $license = License::with('user:id,email')->find($request->input('id'));
        if (! $license) {
            return errorResponse(__('license::lang.license_not_found'), 400);
        }

        $this->tidy($request);
        $errors = $this->fieldErrors($request, $license);
        if ($errors !== []) {
            return errorResponse($errors, FaveoStatusCode::ValidationError->value);
        }

        // Active licenses have no cancel date; a cancelled one keeps its first cancel date.
        $cancelDate = null;

        if ($request->input('license_status') != 1) {
            $cancelDate = $license->license_cancel_date ?: now();
        }

        $before = $license->getAttributes();
        $license->update([
            'license_order_number' => $request->input('license_order_number'),
            'license_ip' => $request->input('license_ip'),
            'license_domain' => $request->input('license_domain'),
            'license_machine_id' => $request->input('license_machine_id'),
            'license_require_domain' => $request->input('license_require_domain'),
            'license_limit' => $request->input('license_limit'),
            'license_cancel_date' => $cancelDate,
            'license_expire_date' => $request->input('license_expire_date'),
            'license_expire_email_date' => $request->input('license_expire_date') !== $license->license_expire_date ? null : $license->license_expire_email_date,
            'license_comments' => $request->input('license_comments'),
            'license_status' => $request->input('license_status'),
        ]);

        // What an admin changed (allowed domain, limit, status…) is often why a license stopped working.
        $changed = array_diff_key($license->getChanges(), array_flip(['updated_at', 'version', 'license_expire_email_date']));
        if ($changed !== []) {
            LicenseHelper::logAdminAction('updated', 'Updated '.LicenseHelper::licenseName($license->license_code, $license->license_order_number), [
                'old' => array_intersect_key($before, $changed),
                'attributes' => $changed,
            ]);
        }

        $this->syncSubscriptionDates($license);

        // Suspended by our team: the customer's product stops activating, so they need to know.
        if ($license->wasChanged('license_status') && ! $license->license_status) {
            $order = Order::where('number', $license->license_order_number)->first();
            $order && OrderEmails::send('license_suspended', $order);
        }

        $clientFormatted = LicenseHelper::formatClient($license->license_code, $license->user?->email);

        return successResponse(__('license::lang.license_Update'), $clientFormatted, 200);
    }

    /**
     * Renewals and order-page edits copy the subscription end onto the license, so an end changed only
     * here would be overwritten by the next one. Keep the order's subscription in step; an unchanged day keeps its time.
     */
    private function syncSubscriptionDates(License $license): void
    {
        if (! $license->license_order_number) {
            return;
        }

        $subscription = Order::where('number', $license->license_order_number)->first()?->subscription;
        if (! $subscription) {
            return;
        }

        $toDay = fn (mixed $date): ?string => $date && ! str_starts_with((string) $date, '0000') ? Date::parse($date)->toDateString() : null;

        // Updates, support and other date features follow as grants (License::saved); the subscription end is kept here.
        $day = $toDay($license->license_expire_date);
        if ($day !== $toDay($subscription->ends_at)) {
            $subscription->ends_at = $day ? Date::parse($day) : null;
        }

        $subscription->save();
    }

    public function deleteLicense(Request $request): JsonResponse
    {
        /** @var License|null $license */
        $license = License::find($request->input('id'));
        if (! $license) {
            return successResponse(__('license::lang.delete'));
        }

        DB::transaction(function () use ($license): void {
            $licenseCode = $license->license_code;
            LicenseCallback::where('license_code', $licenseCode)->delete();
            Installation::where('license_code', $licenseCode)->delete();
            InstallationLog::where('license_code', $licenseCode)->delete();
            $license->delete();
        });
        LicenseHelper::logAdminAction('deleted', 'Deleted '.LicenseHelper::licenseName($license->license_code, $license->license_order_number));

        return successResponse(__('license::lang.delete'));
    }

    public function show(Request $request): JsonResponse
    {
        $perPage = $request->input('limit', $request->input('perPage', 10));
        $page = $request->input('page', 1);
        $searchQuery = $request->input('search-query', $request->input('search_query', ''));
        $sortOrder = strtolower((string) $request->input('sort-order', $request->input('sort_order', 'desc'))) === 'asc' ? 'asc' : 'desc';
        $sortField = $request->input('sort-field', $request->input('sort_field', 'id'));
        $allowedSortFields = ['id', 'product_id', 'user_id', 'license_code', 'license_ip', 'license_machine_id', 'license_limit', 'license_expire_date', 'license_order_number', 'license_domain', 'license_date', 'license_status'];
        $sortByProduct = $sortField === 'product_title';
        $sortByClient = $sortField === 'client_email';
        $sortField = $sortByProduct || $sortByClient || in_array($sortField, $allowedSortFields, strict: true) ? $sortField : 'id';

        $licenses = License::query()
            ->with(['product:id,name', 'user:id,email', 'order:id,number'])
            ->withUsage()
            ->tap(fn (EloquentBuilder $query) => $this->filter($query, $request))
            ->when($searchQuery, function ($query) use ($searchQuery): void {
                $query->where(function (Builder $q) use ($searchQuery): void {
                    $q->whereHas('user', fn (Builder $u) => $u->where('email', 'like', '%'.$searchQuery.'%'))
                        ->orWhereHas('product', fn (Builder $p) => $p->where('name', 'like', '%'.$searchQuery.'%'))
                        ->orWhere('license_code', 'like', '%'.str_replace('-', '', $searchQuery).'%')
                        ->orWhere('license_ip', 'like', '%'.$searchQuery.'%')
                        ->orWhere('license_expire_date', 'like', '%'.$searchQuery.'%')
                        ->orWhere('license_order_number', 'like', '%'.$searchQuery.'%')
                        ->orWhere('license_domain', 'like', '%'.$searchQuery.'%')
                        ->orWhere('license_machine_id', 'like', '%'.$searchQuery.'%')
                        ->orWhere('license_date', 'like', '%'.$searchQuery.'%');
                });
            })
            ->orderBy(
                match (true) {
                    $sortByProduct => Product::select('name')->whereColumn('products.id', 'licenses.product_id'),
                    $sortByClient => User::select('email')->whereColumn('users.id', 'licenses.user_id'),
                    default => $sortField,
                },
                $sortOrder
            )
            ->paginate($perPage, ['*'], 'page', $page);

        $used = License::placesUsed($licenses->getCollection()->pluck('license_code'));

        $licenses->getCollection()->transform(fn (License $license) => (object) [ // @phpstan-ignore method.unresolvableReturnType, argument.unresolvableType
            'id' => $license->id,
            'product_id' => $license->product_id,
            'client_id' => $license->user_id,
            'license_code' => $license->license_code,
            'license_ip' => $license->license_ip,
            'license_limit' => $license->license_limit,
            'license_expire_date' => $license->license_expire_date,
            'license_order_number' => $license->license_order_number,
            'license_domain' => $license->license_domain,
            'license_machine_id' => $license->license_machine_id,
            'license_date' => $license->license_date,
            'license_status' => $license->license_status,
            'license_expired' => $license->isExpired(),
            'product_title' => $license->product->name,
            'client_email' => $license->user?->email,
            'license_order_id' => $license->order?->id,
            'installation_counts' => $used->get($license->license_code, 0),
            'latest_call_backs' => $license->latest_call_backs, // @phpstan-ignore property.notFound
            'call_backs_count' => $license->call_backs_count,
        ]);

        return successResponse(__('license::lang.License_show'), $licenses, 200);
    }

    /**
     * @param  EloquentBuilder<License>  $query
     */
    private function filter(EloquentBuilder $query, Request $request): void
    {
        $query->when($request->input('product_id'), fn ($q, $id) => $q->where('product_id', $id))
            ->when($request->date('from'), fn ($q, $from) => $q->where('license_expire_date', '>=', $from->startOfDay()))
            ->when($request->date('till'), fn ($q, $till) => $q->where('license_expire_date', '<=', $till->endOfDay())->where('license_expire_date', '>', '1000-01-01'));

        // The same rules as the status badge: valid through its last day, no date = never ends.
        $expired = fn ($q) => $q->where('license_expire_date', '>', '1000-01-01')->where('license_expire_date', '<', today());
        match ($request->input('status')) {
            'inactive' => $query->where('license_status', 0),
            'expired' => $query->where('license_status', '!=', 0)->where($expired),
            'active' => $query->where('license_status', '!=', 0)->where(fn ($q) => $q->whereNull('license_expire_date')->orWhereNot($expired)),
            default => null,
        };

        $installs = $request->input('installs');
        if (! in_array($installs, ['none', 'free', 'full'], true)) {
            return;
        }
        $used = License::placesUsed();
        $limits = License::where('license_limit', '>', 0)->pluck('license_limit', 'license_code');
        $full = $used->filter(fn (int $count, string $code): bool => (int) $limits->get($code) > 0 && $count >= (int) $limits->get($code));
        $codes = fn (Collection $counts): array => array_map(strval(...), $counts->keys()->all()); // an all-digit code is an int key
        match ($installs) {
            'none' => $query->whereNotIn('license_code', $codes($used)),
            'full' => $query->whereIn('license_code', $codes($full)),
            'free' => $query->whereIn('license_code', $codes($used->diffKeys($full))),
        };
    }

    public function edit(int $license_id): JsonResponse
    {
        $license = License::with(['product:id,name', 'user:id,first_name,last_name,email'])->findOrFail($license_id);
        $productName = collect([(object) ['product_id' => $license->product_id, 'product_title' => $license->product->name]]);
        $clientName = collect([(object) ['client_id' => $license->user_id, 'full_name' => $license->user ? ClientController::label($license->user) : '']]);

        return successResponse('', ['license' => $license, 'product_name' => $productName, 'client_name' => $clientName], 200);
    }

    public function formatClient(?string $license_code, ?string $client_email): string
    {
        if (! in_array($license_code, [null, '', '0'], strict: true)) {
            return $license_code;
        }

        return filter_var($client_email, FILTER_VALIDATE_EMAIL) ? (string) $client_email : 'Unknown Client';
    }

    /** Accepts what admins paste: a code with dashes, "https://acme.com/", spaces after commas. */
    private function tidy(Request $request): void
    {
        $list = fn (string $field, callable $clean): string => collect(explode(',', (string) $request->input($field)))
            ->map(fn (string $item): string => $clean(trim($item)))->filter()->unique()->implode(',');

        $request->merge([
            'license_code' => strtoupper((string) preg_replace('/[\s-]+/', '', (string) $request->input('license_code'))),
            'license_order_number' => trim((string) $request->input('license_order_number')),
            'license_ip' => $list('license_ip', fn (string $ip): string => $ip),
            'license_domain' => $list('license_domain', fn (string $domain): string => rtrim((string) preg_replace('#^https?://#i', '', $domain), '/')),
        ]);
    }

    /**
     * What is wrong with the form, by field.
     *
     * @return array<string, string>
     */
    private function fieldErrors(Request $request, ?License $license): array
    {
        $errors = [];
        $limit = $request->input('license_limit');
        $expires = $request->input('license_expire_date');

        if (! $license) {
            $product = Product::find($request->integer('product_id'), ['id', 'issues_license']);
            if (! $product) {
                $errors['product'] = __('license::lang.invalid_product');
            } elseif (! $product->issues_license) {
                $errors['product'] = __('license::lang.product_without_license');
            }

            $code = $request->input('license_code');
            if ($code !== '' && ! ctype_alnum($code)) {
                $errors['license_code'] = __('license::lang.license_code_letters');
            } elseif ($code !== '' && License::where('license_code', $code)->exists()) {
                $errors['license_code'] = __('license::lang.license_code_taken');
            }

            if ($request->filled('agents') && ! LicenseHelper::validateIntegerValue($request->input('agents'), 0, 9999)) {
                $errors['agents'] = __('license::lang.invalid_agents');
            }
            if ($request->filled('client_id') && ! User::whereKey($request->input('client_id'))->exists()) {
                $errors['client'] = __('license::lang.invalid_client');
            }
        } elseif ($limit === null || $limit === '') {
            $errors['license_limit'] = __('license::lang.license_limit_required'); // empty would save as 0, which means unlimited
        }

        if (! LicenseHelper::validateIntegerValue($request->input('license_require_domain', 0), 0, 1)) {
            $errors['license_require_domain'] = __('license::lang.invalid_license_require_domain');
        }
        if (! LicenseHelper::validateIntegerValue($request->input('license_status'), 0, 2)) {
            $errors['license_status'] = __('license::lang.invalid_license_status');
        }
        if (! empty($limit) && ! LicenseHelper::validateIntegerValue($limit)) {
            $errors['license_limit'] = __('license::lang.invalid_license_limit');
        }
        if (! empty($expires) && ! LicenseHelper::verifyDateTime($expires, 'Y-m-d')) {
            $errors['license_expire_date'] = __('license::lang.invalid_license_expiry');
        } elseif (! $license && ! empty($expires) && $expires < today()->toDateString()) {
            $errors['license_expire_date'] = __('license::lang.license_expiry_past');
        }

        foreach (array_filter(explode(',', $request->input('license_ip'))) as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP)) {
                $errors['license_ip'] = __('license::lang.invalid_ip_named', ['value' => $ip]);
            }
        }
        foreach (array_filter(explode(',', $request->input('license_domain'))) as $domain) {
            if (! LicenseHelper::validateRawDomain(LicenseHelper::getRawDomain($domain))) {
                $errors['license_domain'] = __('license::lang.invalid_domain_named', ['value' => $domain]);
            }
        }
        foreach (['license_code', 'license_ip', 'license_domain', 'license_machine_id'] as $field) {
            if (strlen((string) $request->input($field)) > 191) {
                $errors[$field] = __('license::lang.too_long');
            }
        }

        // Old licenses may name an order that is gone: only a new number is checked.
        $number = $request->input('license_order_number');
        if ($number !== '' && $number !== (string) $license?->license_order_number) {
            $error = $this->orderError($request, $license, $number);
            if ($error !== null) {
                $errors['license_order_number'] = $error;
            }
        }

        return $errors;
    }

    /** Why the license can't belong to this order. An order has one license, with the order's own code. */
    private function orderError(Request $request, ?License $license, string $number): ?string
    {
        $order = Order::where('number', $number)->first();
        $code = $license->license_code ?? $request->input('license_code');
        $client = $license->user_id ?? $request->input('client_id');

        $error = match (true) {
            ! $order => 'order_missing',
            License::where('license_order_number', $number)->exists() => 'order_has_license',
            (int) $order->getRawOriginal('product') !== ($license->product_id ?? $request->integer('product_id')) => 'order_other_product',
            $client && (int) $order->client !== (int) $client => 'order_other_client',
            $code && $order->serial_key && $order->serial_key !== $code => 'order_other_code',
            // Left empty, the order's code is used: another license may have it already.
            ! $code && $order->serial_key && License::where('license_code', $order->serial_key)->exists() => 'order_code_taken',
            default => null,
        };

        return $error ? (string) trans('license::lang.'.$error, ['code' => $order?->serial_key]) : null;
    }

    public function reissueLicenseCloud(Request $request): void
    {
        Installation::where('license_code', $request->input('license_code'))->where('installation_status', 1)->delete();
    }

    public function licenseDeactivate(Request $request): void
    {
        License::where('license_code', $request->input('license_code'))->update(['license_status' => 0]);
    }

    public function updateTheLicenseCode(Request $request): int
    {
        return License::where('license_code', $request->old_license_code)->update(['license_code' => $request->license_code]);
    }

    public function syncTheCreationOfLicense(Request $request): JsonResponse
    {
        try {
            $license = License::where('license_code', $request->input('license_code'))->first();
            if (! $license) {
                return response()->json(['error' => 'License not found'], 404);
            }

            // Plugins given to this license: switch each plugin's feature on for it.
            $ids = collect(explode(',', (string) $request->input('ids')))->filter()->map(fn ($id): int => (int) $id);
            foreach (Product::where('product_type', 'addon')->whereIn('id', $ids)->get() as $plugin) {
                resolve(EntitlementService::class)->setOverride($license, EntitlementService::pluginFeature($plugin), '1', null);
            }

            $inputOptions = json_decode((string) $request->input('options', '[]'), associative: true);
            foreach ($inputOptions as $option) {
                if (empty($option['key'])) {
                    continue;
                }

                LicenseOption::updateOrCreate(
                    [
                        'option_key' => $option['key'],
                        'option_group' => (string) $license->id,
                    ],
                    [
                        'option_value' => (string) ($option['value'] ?? ''),
                    ]
                );
            }

            return response()->json(['message' => 'License synchronization and options insertion complete']);
        } catch (Exception $exception) {
            Log::error($exception->getMessage());

            return response()->json(['error' => 'Unable to sync license'], 500);
        }
    }

    public function individualLicenseInfo(Request $request): JsonResponse
    {
        $license = License::where('license_code', $request->input('license_code'))->with('licenseOptions')->first();
        if (! $license) {
            return successResponse('', []);
        }

        $licenseOptions = $license->licenseOptions->map(fn (LicenseOption $option): array => [
            'license_code' => $license->license_code,
            'id' => $option->id,
            'option_group' => $option->option_group,
            'key' => $option->option_key,
            'value' => $option->option_value,
        ])->toArray();

        return successResponse('', $licenseOptions);
    }

    public function giveLicenseTakeOrder(Request $request): JsonResponse
    {
        return successResponse('', License::where('license_code', $request->input('license_code'))->value('license_order_number'));
    }

    public function getPluginInfo(Request $request): JsonResponse
    {
        $licenseCodes = collect((array) json_decode((string) $request->input('license_code'), associative: true));
        $licenses = License::whereIn('license_code', $licenseCodes)
            ->where(function ($q): void {
                $q->where('license_expire_date', '>', Date::now())
                    ->orWhereNull('license_expire_date');
            })
            ->get()
            ->keyBy('license_code');

        $result = $licenseCodes->map(function (string $licenseCode) use ($licenses) {
            $license = $licenses->get($licenseCode);
            if (! $license) {
                return null;
            }

            $ids = resolve(EntitlementService::class)->pluginIds($license) ?: [$license->product_id];

            return collect($ids)->unique()->map(fn ($id): ?array => $this->generateLicenseData((int) $id, $licenseCode))->filter();
        })->filter()->values();

        return successResponse('', $result);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function generateLicenseData(int $productId, string $licenseCode): ?array
    {
        $product = Product::find($productId);
        $version = ProductUpload::where('product_id', $productId)->latest()->first();
        $installed = Installation::where('product_id', $productId)->where('license_code', $licenseCode)->exists();

        if (! $product || ! $version || $installed) {
            return null;
        }

        return [
            'id' => $productId,
            'product_name' => $product->name,
            'product_key' => $product->product_key,
            'product_description' => $product->product_description,
            'version' => $version->version,
            'license_code' => $licenseCode,
            'path' => $product->product_path,
        ];
    }
}
