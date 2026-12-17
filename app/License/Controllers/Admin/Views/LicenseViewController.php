<?php

namespace App\License\Controllers\Admin\Views;

use App\Http\Controllers\Controller;
use App\License\Helpers\LicenseHelper;
use App\License\Models\Installation;
use App\License\Models\InstallationLog;
use App\License\Models\License;
use App\License\Models\LicenseCallback;
use App\Model\Product\Entitlement;
use App\Services\EntitlementService;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LicenseViewController extends Controller
{
    public function getLicenseDetails(mixed $license_id): JsonResponse
    {
        $license = License::with(['product:id,name', 'user:id,email', 'order:id,number'])
            ->withUsage()
            ->find($license_id);

        if (! $license) {
            return successResponse(__('license::lang.license_details'), data: null);
        }

        /** @var License $license */
        $formatted = (object) [
            'id' => $license->id,
            'product_id' => $license->product_id,
            'client_id' => $license->user_id,
            'license_ip' => $license->license_ip,
            'license_code' => $license->license_code,
            'license_limit' => $license->license_limit,
            'license_expire_date' => $license->license_expire_date,
            'license_order_number' => $license->license_order_number,
            'license_domain' => $license->license_domain,
            'license_machine_id' => $license->license_machine_id,
            'license_date' => $license->license_date,
            'license_status' => $license->license_status,
            'product_title' => $license->product->name,
            'client_email' => $license->user?->email,
            'license_order_id' => $license->order?->id,
            'installation_counts' => $license->installation_counts, // @phpstan-ignore property.notFound
            'latest_call_backs' => $license->latest_call_backs, // @phpstan-ignore property.notFound
            'call_backs_count' => $license->call_backs_count,
            // Its date features (updates, support, or any the admin defined) and when each ends (null = never).
            'dates' => $this->dateFeatures($license),
        ];

        return successResponse(__('license::lang.license_details'), (array) $formatted);
    }

    /** @return list<array{label: string, ends_at: string|null}> */
    private function dateFeatures(License $license): array
    {
        $ends = resolve(EntitlementService::class)->currentDates($license);
        $dates = [];
        foreach (Entitlement::where('type', 'date')->orderBy('sort')->orderBy('id')->get(['code', 'label']) as $feature) {
            if (array_key_exists($feature->code, $ends)) {
                $dates[] = ['label' => $feature->label, 'ends_at' => $ends[$feature->code]];
            }
        }

        return $dates;
    }

    public function getLicenseInstallations(Request $request, mixed $license_id): JsonResponse
    {
        $perPage = $request->input('limit', $request->input('perPage', 10));
        $page = $request->input('page', 1);
        $searchQuery = $request->input('search-query', $request->input('search-query', $request->input('search_query', '')));
        $sortOrder = $request->input('sort-order', $request->input('sort_order', 'desc'));
        $sortField = $request->input('sort-field', $request->input('sort_field', 'id'));

        $license = License::query()->select('id', 'user_id as client_id', 'license_code')->find($license_id); // NOSONAR - Laravel column/cast list, repeated by design
        if (! $license) {
            return successResponse(__('license::lang.license_installations'), collect([]));
        }

        /** @var License $license */
        $licenseInstallations = Installation::query()
            ->select('id', 'user_id as client_id', 'installation_domain', 'installation_ip', 'installation_date', 'installation_status')
            ->where('license_code', $license->license_code)
            ->when($license->client_id, fn ($query) => $query->where('user_id', $license->client_id)) // @phpstan-ignore property.notFound, property.notFound
            ->when($searchQuery, function ($query) use ($searchQuery): void {
                $query->where(function (Builder $q) use ($searchQuery): void {
                    $q->where('installation_domain', 'LIKE', '%'.$searchQuery.'%')
                        ->orWhere('installation_status', 'LIKE', '%'.LicenseHelper::statusFormatter($searchQuery).'%')
                        ->orWhere('installation_date', 'LIKE', '%'.$searchQuery.'%');
                });
            })
            ->orderBy($sortField, $sortOrder)
            ->paginate($perPage, ['*'], 'page', $page);

        return successResponse(__('license::lang.license_installations'), $licenseInstallations);
    }

    public function getLicenseCallBacks(Request $request, mixed $license_id): JsonResponse
    {
        $perPage = $request->input('limit', $request->input('perPage', 10));
        $page = $request->input('page', 1);
        $searchQuery = $request->input('search-query', $request->input('search-query', $request->input('search_query', '')));
        $sortOrder = $request->input('sort-order', $request->input('sort_order', 'desc'));
        $sortField = $request->input('sort-field', $request->input('sort_field', 'id'));

        $license = License::query()->select('id', 'user_id as client_id', 'license_code')->find($license_id);
        if (! $license) {
            return successResponse(__('license::lang.license_callback'), collect([]));
        }

        /** @var License $license */
        $licenseCallBacks = LicenseCallback::where('user_id', $license->client_id) // @phpstan-ignore property.notFound
            ->where('license_code', $license->license_code)
            ->when($searchQuery, function ($query) use ($searchQuery): void {
                $query->where(function ($q) use ($searchQuery): void {
                    $q->where('callback_domain', 'LIKE', '%'.$searchQuery.'%')
                        ->orWhere('callback_status', 'LIKE', '%'.LicenseHelper::successErrorFormatter($searchQuery).'%')
                        ->orWhere('callback_date_time', 'LIKE', '%'.$searchQuery.'%');
                });
            })
            ->orderBy($sortField, $sortOrder)
            ->paginate($perPage, ['*'], 'page', $page);

        $licenseCallBacks->getCollection()->transform(fn (LicenseCallback $cb): array => [
            'id' => $cb->id,
            'callback_domain' => $cb->callback_domain,
            'callback_ip' => $cb->callback_ip,
            'callback_date_time' => $cb->callback_date_time,
            'callback_status' => $cb->callback_status,
        ]);

        return successResponse(__('license::lang.license_callback'), $licenseCallBacks);
    }

    public function getLicenseInstallationLogs(Request $request, mixed $license_id): JsonResponse
    {
        $perPage = $request->input('limit', $request->input('perPage', 10));
        $page = $request->input('page', 1);
        $searchQuery = $request->input('search-query', $request->input('search-query', $request->input('search_query', '')));
        $sortOrder = $request->input('sort-order', $request->input('sort_order', 'desc'));
        $sortField = $request->input('sort-field', $request->input('sort_field', 'installation_last_active_date'));

        $license = License::query()->select('id', 'license_code')->find($license_id);
        if (! $license) {
            return successResponse('', collect([]));
        }

        /** @var License $license */
        $installationLogs = InstallationLog::where('license_code', $license->license_code)
            ->when($searchQuery, function ($query) use ($searchQuery): void {
                $query->where('installation_domain', 'LIKE', '%'.$searchQuery.'%')
                    ->orWhere('installation_ip', 'LIKE', '%'.$searchQuery.'%');
            })
            ->orderBy($sortField, $sortOrder)
            ->paginate($perPage, ['*'], 'page', $page);

        return successResponse('', $installationLogs);
    }
}
