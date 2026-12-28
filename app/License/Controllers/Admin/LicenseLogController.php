<?php

namespace App\License\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\License\Helpers\LicenseHelper;
use App\License\Models\Installation;
use App\License\Models\License;
use App\License\Models\LicenseCallback;
use App\License\Models\LicenseReport;
use App\License\Models\VersionCallback;
use App\License\Services\RefusalExplainer;
use App\Model\Order\Order;
use App\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * License Logs: what customers' installations asked for and what they were told.
 */
class LicenseLogController extends Controller
{
    private const array WITH = ['product:id,name', 'license:id,license_code,user_id,license_order_number', 'license.user:id,email', 'license.order:id,number'];

    private const array WITH_USER = [...self::WITH, 'user:id,email'];

    public function __construct(private readonly RefusalExplainer $explainer)
    {
    }

    /** The reasons a refusal can have, for the filter. */
    public function reasons(): JsonResponse
    {
        return successResponse('', ['reasons' => $this->explainer->reasons()]);
    }

    /** License checks that passed. Failed rows are from the old license server and have no reason; refusals are in refused(). */
    public function checkIns(Request $request): JsonResponse
    {
        $query = LicenseCallback::where('callback_status', '1')->with(self::WITH_USER);

        return $this->respond($request, $query, 'callback_date_time', ['callback_domain', 'callback_ip'], fn (LicenseCallback $row): array => [
            'date' => $row->callback_date_time,
            'domain' => $row->callback_domain,
            'ip' => $row->callback_ip,
        ] + $this->owner($row->license, $row->license_code, $row->user));
    }

    /** Refused license checks, version checks and downloads, with the reason. */
    public function refused(Request $request): JsonResponse
    {
        $query = LicenseReport::query()->with(self::WITH_USER)
            ->where(fn (Builder $q) => $q->whereNotNull('reason')->orWhereNotNull('license_code'))
            ->when($request->filled('reason'), fn (Builder $q) => $q->where('reason', $request->input('reason')));

        $existing = null; // looked up once for the whole page

        return $this->respond($request, $query, 'report_date_time', ['domain', 'ip', 'report_text'], function (LicenseReport $row, Collection $page) use (&$existing): array {
            $existing ??= $this->explainer->existingInstallations($page);

            return [
                'date' => $row->report_date_time,
                'domain' => $row->domain,
                'ip' => $row->ip,
                'explanation' => $this->explainer->explain($row, $existing),
                'attempts' => $row->attempts,
                'details' => $row->details,
            ] + $this->owner($row->license, $row->license_code, $row->user);
        });
    }

    /**
     * One installation's license checks: its own and, for a main product, those of the plugins with it.
     */
    public function ofInstallation(Request $request, int $id): JsonResponse
    {
        $installation = Installation::with(['license:id,license_code,product_id', 'product:id,name,product_type'])->findOrFail($id);
        $domain = $installation->installation_domain;
        $codes = Installation::pluginsOf(collect([$installation]))[$id]->pluck('license_code')->push($installation->license_code)->unique();
        if ($installation->isPlugin() || $installation->isAddon()) {
            $request->merge(['by' => 'product']);
        }

        return $this->timeline($request, $installation->product_id,
            LicenseCallback::whereIn('license_code', $codes)->where('callback_domain', $domain)
                // Private names (localhost) are used on many servers: only this server's checks count.
                ->when(! LicenseHelper::isPublicDomain($domain), fn (Builder $q) => $q->where('callback_ip', $installation->installation_ip)),
            // A refusal can be about the server's address itself, so these show whatever the IP.
            LicenseReport::whereIn('license_code', $codes)->where('domain', $domain));
    }

    /** Every check made with a license, on any site. */
    public function ofLicense(Request $request, int $id): JsonResponse
    {
        $license = License::findOrFail($id);

        return $this->timeline($request, $license->product_id,
            LicenseCallback::where('license_code', $license->license_code), LicenseReport::where('license_code', $license->license_code));
    }

    /**
     * Approved and refused checks in one list, newest first.
     *
     * @param  Builder<LicenseCallback>  $approved
     * @param  Builder<LicenseReport>  $refused
     */
    private function timeline(Request $request, int $productId, Builder $approved, Builder $refused): JsonResponse
    {
        $approved->where('callback_status', '1')->selectRaw('id, product_id, callback_date_time as checked_at, callback_domain as domain, callback_ip as ip, 1 as approved');
        $refused->selectRaw('id, product_id, report_date_time as checked_at, domain, ip, 0 as approved');

        $rows = DB::query()->fromSub($approved->toBase()->unionAll($refused->toBase()), 'checks')
            ->leftJoin('products', 'products.id', '=', 'checks.product_id')
            ->select('checks.*', 'products.name as product')
            ->when($request->input('by') === 'product', fn ($q) => $q->where('product_id', $productId))
            ->when($request->input('by') === 'plugins', fn ($q) => $q->where('product_id', '!=', $productId))
            ->when(in_array($request->input('result'), ['approved', 'refused'], true), fn ($q) => $q->where('approved', $request->input('result') === 'approved' ? 1 : 0))
            ->orderBy('checked_at', $request->input('sort-order') === 'asc' ? 'asc' : 'desc')
            ->orderByDesc('id')
            ->paginate(min(100, max(1, (int) $request->input('limit', 10))));

        $reports = LicenseReport::with(self::WITH_USER)->whereIn('id', $rows->getCollection()->where('approved', 0)->pluck('id'))->get()->keyBy('id');
        $existing = $this->explainer->existingInstallations($reports->values());

        return successResponse('', $rows->through(function (\stdClass $row) use ($reports, $existing): array {
            $report = (int) $row->approved === 1 ? null : $reports->get($row->id);

            return [
                'date' => Carbon::parse($row->checked_at),
                'product' => $row->product,
                'domain' => $row->domain,
                'ip' => $row->ip,
                'approved' => (int) $row->approved === 1,
                'explanation' => $report ? $this->explainer->explain($report, $existing) : null,
                'details' => $report?->details,
                'attempts' => $report->attempts ?? 1,
            ];
        }));
    }

    /** Version checks (type 1) and downloads (2 = file, 3 = upgrade, from the old license server). */
    public function downloads(Request $request): JsonResponse
    {
        $query = VersionCallback::where('callback_status', '1')->with([...self::WITH, 'version:id,version'])
            ->when($request->integer('version_id'), fn (Builder $q, int $id) => $q->where('version_id', $id))
            ->when($request->input('type') === 'check', fn (Builder $q) => $q->where('callback_type', '1'))
            ->when($request->input('type') === 'download', fn (Builder $q) => $q->whereIn('callback_type', ['2', '3']));

        return $this->respond($request, $query, 'callback_date_time', ['callback_path', 'callback_ip'], fn (VersionCallback $row): array => [
            'date' => $row->callback_date_time,
            'path' => $row->callback_path,
            'ip' => $row->callback_ip,
            'type' => (int) $row->callback_type === 1 ? 'check' : 'download',
            'version' => $row->version?->version,
            'version_id' => $row->version_id,
        ] + $this->owner($row->license, $row->license_code));
    }

    /**
     * The filters, search, sorting and paging every tab shares.
     *
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $query
     * @param  list<string>  $searchable
     * @param  callable(T, Collection<int, T>): array<string, mixed>  $present
     */
    private function respond(Request $request, Builder $query, string $dateColumn, array $searchable, callable $present): JsonResponse
    {
        $filters = $request->validate([
            'from' => 'nullable|date',
            'till' => 'nullable|date',
            'product_id' => 'nullable|integer',
            'limit' => 'nullable|integer|between:1,100',
        ]);
        $search = trim((string) $request->input('search-query'));

        $rows = $query
            ->when($filters['from'] ?? null, fn (Builder $q, string $day) => $q->where($dateColumn, '>=', $day.' 00:00:00'))
            ->when($filters['till'] ?? null, fn (Builder $q, string $day) => $q->where($dateColumn, '<=', $day.' 23:59:59'))
            ->when($filters['product_id'] ?? null, fn (Builder $q, mixed $id) => $q->where('product_id', $id))
            ->when($search !== '', fn (Builder $q) => $q->where(function (Builder $q) use ($search, $searchable): void {
                $like = likePattern($search);
                foreach ($searchable as $column) {
                    $q->orWhere($column, 'like', $like);
                }
                $q->orWhere('license_code', 'like', likePattern(str_replace('-', '', $search)))
                    ->orWhereIn('license_code', License::where('license_order_number', $search)
                        ->orWhereIn('user_id', User::where('email', 'like', $like)->select('id'))->select('license_code'));
            }))
            ->orderBy($dateColumn, $request->input('sort-order') === 'asc' ? 'asc' : 'desc')
            ->orderByDesc('id')
            ->paginate((int) ($filters['limit'] ?? 10));

        $page = $rows->getCollection();

        return successResponse('', $rows->through(fn ($row): array => [
            'id' => $row->getKey(),
            'product' => $row->product?->name, // @phpstan-ignore property.notFound
        ] + $present($row, $page)));
    }

    /**
     * Whose license it was, with what the page needs to link to the order, license and customer.
     *
     * @return array<string, mixed>
     */
    private function owner(?License $license, ?string $code, ?User $user = null): array
    {
        $user = $license->user ?? $user;
        /** @var Order|null $order */
        $order = $license?->order;

        return [
            'license_code' => $code,
            'license_id' => $license?->id,
            'order_id' => $order?->id,
            'order_number' => $order?->number,
            'customer' => $user?->email,
            'customer_id' => $user?->id,
        ];
    }
}
