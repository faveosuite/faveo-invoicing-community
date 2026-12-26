<?php

declare(strict_types=1);

namespace App\Http\Controllers\Helpdesk;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpdesk\Concerns\HelpdeskResponses;
use App\Http\Controllers\Helpdesk\Concerns\ValidationRules;
use App\Http\Controllers\Order\InvoiceController;
use App\Model\Order\Invoice;
use App\Model\Organization\Organization;
use App\Model\Organization\OrganizationExternalRef;
use App\Services\Helpdesk\CustomerContextService;
use App\Services\Helpdesk\HelpdeskSearch;
use App\Services\Helpdesk\SignedLink;
use App\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Read endpoints for Faveo Helpdesk panels: customer and organisation context, unified search
 * and short-lived PDF links. Staff only (auth + admin); tokens need helpdesk.read.
 */
class HelpdeskContextController extends Controller
{
    use HelpdeskResponses;

    public function __construct(
        private readonly CustomerContextService $context,
        private readonly HelpdeskSearch $searcher,
    ) {
        // The signed PDF link is opened by the agent's browser without a login.
        $this->middleware('auth')->except('signedPdf');
        $this->middleware('admin')->except('signedPdf');
    }

    /**
     * GET helpdesk/customer-context?email=|mobile=|client_id=
     */
    public function customer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['nullable', 'string', 'max:255'],
            'mobile' => ['nullable', 'string', 'max:40'],
            'client_id' => ['nullable', 'integer'],
            ...$this->limitRules(),
        ]);
        $given = array_filter(['email' => $data['email'] ?? null, 'mobile' => $data['mobile'] ?? null, 'client_id' => $data['client_id'] ?? null], fn ($v) => $v !== null && $v !== '');
        if (count($given) !== 1) {
            return errorResponse(['email' => __('helpdesk.context_needs_one_key')], 412);
        }
        $by = (string) array_key_first($given);
        $value = (string) reset($given);

        $query = User::withTrashed()->where('role', '!=', 'admin');
        $candidates = match ($by) {
            'email' => $query->where(DB::raw('LOWER(email)'), strtolower(trim($value)))->limit(1)->get(),
            'client_id' => $query->whereKey((int) $value)->limit(1)->get(),
            default => $this->byMobile($query, $value),
        };

        if ($candidates->isEmpty()) {
            return $this->ok(['match' => null, 'client' => null]);
        }
        if ($candidates->count() > 1) {
            return $this->ok([
                'match' => ['by' => $by, 'value' => $value, 'ambiguous' => true],
                'client' => null,
                'candidates' => $candidates->take(5)->map(fn (User $u): array => [
                    'id' => $u->id, 'name' => trim($u->first_name.' '.$u->last_name), 'email' => $u->email,
                ])->values()->all(),
            ]);
        }

        $client = $candidates->firstOrFail();

        return $this->ok($this->context->forClient($client, $by, $value, $this->limits($data)));
    }

    /**
     * GET helpdesk/organization-context?organization_id=|external_system=faveo&external_id=
     */
    public function organization(Request $request): JsonResponse
    {
        $data = $request->validate([
            'organization_id' => ['nullable', 'integer'],
            'external_system' => ['nullable', 'string', 'max:32'],
            'external_id' => ['nullable', 'string', 'max:191'],
            ...$this->limitRules(),
        ]);

        if (! empty($data['organization_id'])) {
            $organization = Organization::find((int) $data['organization_id']);
            $by = 'organization_id';
        } elseif (($externalId = OrganizationExternalRef::normalizeId($data['external_id'] ?? '')) !== '') {
            $ref = OrganizationExternalRef::where('system', OrganizationExternalRef::normalizeSystem((string) ($data['external_system'] ?? OrganizationExternalRef::FAVEO)))
                ->where('external_id', $externalId)->first();
            $organization = $ref ? Organization::find($ref->organization_id) : null;
            $by = 'external_ref';
        } else {
            return errorResponse(['organization_id' => __('helpdesk.context_needs_organization')], 412);
        }

        if (! $organization instanceof Organization) {
            return $this->ok(['match' => null, 'organization' => null]);
        }

        return $this->ok($this->context->forOrganization($organization, $by, $this->limits($data)));
    }

    /**
     * GET helpdesk/search?q=&types=order,invoice,client,licence,organization&limit=10
     */
    public function search(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:255'],
            'types' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', ValidationRules::MIN_ONE, 'max:50'],
        ]);
        $types = array_values(array_intersect(
            HelpdeskSearch::TYPES,
            empty($data['types']) ? HelpdeskSearch::TYPES : array_map('trim', explode(',', (string) $data['types'])),
        ));

        return $this->ok(['results' => $this->searcher->search((string) $data['q'], $types, (int) ($data['limit'] ?? 10))]);
    }

    /**
     * GET helpdesk/invoices/{id}/pdf-link — a 5-minute signed URL the agent's browser can open
     * without the bearer token.
     */
    public function pdfLink(Request $request, int $id): JsonResponse
    {
        $invoice = Invoice::findOrFail($id);
        $expiresAt = now()->addMinutes(5);
        $actor = $this->actor($request);

        return $this->ok([
            'url' => SignedLink::make('helpdesk/invoice-pdf/'.$invoice->id, ['by' => (int) $actor?->id], $expiresAt),
            'expires_at' => $expiresAt->toJSON(),
        ]);
    }

    /**
     * GET helpdesk/invoice-pdf/{id}?by=&expires=&signature= (signed, no login): the invoice PDF,
     * rendered as the admin who asked for the link.
     */
    public function signedPdf(Request $request, int $id): mixed
    {
        $admin = User::where('role', 'admin')->find((int) $request->query('by'));
        abort_unless($admin instanceof User, 403);

        auth()->setUser($admin);
        $request->query->set('invoiceid', (string) $id);

        return app(InvoiceController::class)->pdf($request);
    }

    /**
     * @param  Builder<User>  $query
     * @return Collection<int, User>
     */
    private function byMobile(Builder $query, string $mobile): Collection
    {
        $digits = (string) preg_replace('/\D+/', '', $mobile);
        if (strlen($digits) < 6) {
            return new Collection;
        }

        return $query->where(fn ($q) => $q
            ->whereRaw("REGEXP_REPLACE(mobile, '[^0-9]', '') = ?", [$digits])
            ->orWhereRaw("CONCAT(REGEXP_REPLACE(COALESCE(mobile_code, ''), '[^0-9]', ''), REGEXP_REPLACE(mobile, '[^0-9]', '')) = ?", [$digits]))
            ->limit(6)->get();
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function limitRules(): array
    {
        return [
            'orders_limit' => ['nullable', 'integer', ValidationRules::MIN_ONE, ValidationRules::MAX_PAGE_SIZE],
            'invoices_limit' => ['nullable', 'integer', ValidationRules::MIN_ONE, ValidationRules::MAX_PAGE_SIZE],
            'payments_limit' => ['nullable', 'integer', ValidationRules::MIN_ONE, ValidationRules::MAX_PAGE_SIZE],
            // which page of each list (1, the latest, by default); the answer's next_page says whether there is another
            'orders_page' => ['nullable', 'integer', ValidationRules::MIN_ONE, ValidationRules::MAX_PAGE],
            'invoices_page' => ['nullable', 'integer', ValidationRules::MIN_ONE, ValidationRules::MAX_PAGE],
            'payments_page' => ['nullable', 'integer', ValidationRules::MIN_ONE, ValidationRules::MAX_PAGE],
            'include_inactive_orders' => ['nullable', Rule::in(['0', '1', 0, 1, true, false, 'true', 'false'])],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{orders: int, invoices: int, payments: int, include_inactive: bool, pages: array{orders: int, invoices: int, payments: int}}
     */
    private function limits(array $data): array
    {
        return [
            'orders' => (int) ($data['orders_limit'] ?? 5),
            'invoices' => (int) ($data['invoices_limit'] ?? 5),
            'payments' => (int) ($data['payments_limit'] ?? 5),
            'include_inactive' => filter_var($data['include_inactive_orders'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'pages' => [
                'orders' => (int) ($data['orders_page'] ?? 1),
                'invoices' => (int) ($data['invoices_page'] ?? 1),
                'payments' => (int) ($data['payments_page'] ?? 1),
            ],
        ];
    }
}
