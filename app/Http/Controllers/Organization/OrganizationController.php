<?php

declare(strict_types=1);

namespace App\Http\Controllers\Organization;

use App\Http\Controllers\Helpdesk\Concerns\ValidationRules;
use App\Model\Organization\Organization;
use App\Model\Organization\OrganizationExternalRef;
use App\Services\Organization\DomainNormalizer;
use App\Services\Organization\ExternalRefTakenException;
use App\Services\Organization\OrganizationPresenter;
use App\Services\Organization\OrganizationService;
use App\Services\Organization\SalesManagerChange;
use App\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Organisations themselves: list, create, show, update and delete. Members, external links and
 * the related records have their own controllers.
 */
class OrganizationController extends OrganizationBaseController
{
    private const SORTS = ['name', 'created_at', 'members_count', 'updated_at'];

    public function __construct(private readonly OrganizationService $service)
    {
    }

    /**
     * GET organizations
     */
    public function index(Request $request): JsonResponse
    {
        $sortField = in_array($request->input('sort-field'), self::SORTS, true) ? (string) $request->input('sort-field') : 'name';
        $sortOrder = $this->sortOrder($request, $sortField);
        $search = trim((string) $request->input('search-query', ''));
        $domain = DomainNormalizer::normalize($request->input('domain'));
        $linked = $request->input('has_external');

        $paginator = Organization::query()
            ->with(OrganizationPresenter::WITH)
            ->withCount('members')
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', likePattern($search))
                ->orWhereHas('domains', fn ($d) => $d->where('domain', 'like', likePattern(strtolower($search))))))
            ->when($request->filled('domain'), fn ($q) => $q->whereHas('domains', fn ($d) => $d->where('domain', (string) $domain)))
            ->when($request->filled('external_id'), fn ($q) => $q->whereHas('externalRefs', fn ($r) => $r
                ->where('system', OrganizationExternalRef::normalizeSystem((string) $request->input('external_system', OrganizationExternalRef::FAVEO)))
                ->where('external_id', OrganizationExternalRef::normalizeId($request->input('external_id')))))
            ->when($linked !== null && $linked !== '', fn ($q) => filter_var($linked, FILTER_VALIDATE_BOOLEAN)
                ? $q->whereHas('externalRefs', fn ($r) => $r->when($request->filled('external_system'), fn ($r) => $r->where('system', OrganizationExternalRef::normalizeSystem((string) $request->input('external_system')))))
                : $q->whereDoesntHave('externalRefs', fn ($r) => $r->when($request->filled('external_system'), fn ($r) => $r->where('system', OrganizationExternalRef::normalizeSystem((string) $request->input('external_system'))))))
            ->when($request->filled('account_manager_id'), fn ($q) => $q->where('account_manager_id', (int) $request->input('account_manager_id')))
            ->when($request->filled(SalesManagerChange::FIELD), fn ($q) => $q->where(SalesManagerChange::FIELD, (int) $request->input(SalesManagerChange::FIELD)))
            ->orderBy($sortField, $sortOrder)
            ->orderBy('id')
            ->paginate($this->limit($request));

        return $this->ok($paginator->through(fn (Organization $o): array => OrganizationPresenter::present($o)));
    }

    /**
     * POST organizations
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(true), SalesManagerChange::messages());

        try {
            $organization = $this->service->create(
                $data,
                $this->actor($request),
                $request->bearerToken() !== null ? 'api' : 'manual',
                $this->linkedBy($request),
            );
        } catch (ExternalRefTakenException $e) {
            // Same answer as PUT external-refs/{system}; the transaction left nothing behind.
            return $this->fail(__('organizations.external_ref_taken'), 'external_ref_taken', 409, ['organization_id' => $e->organizationId]);
        }

        return $this->ok($this->presentFresh($organization), __('organizations.created'), 201);
    }

    /**
     * GET organizations/{id}
     */
    public function show(int $id): JsonResponse
    {
        $organization = Organization::with([...OrganizationPresenter::WITH, 'creator:id,first_name,last_name'])->withCount('members')->findOrFail($id);
        $creator = $organization->creator;

        return $this->ok(OrganizationPresenter::present($organization) + [
            'created_by' => $creator instanceof User ? ['id' => $creator->id, 'name' => trim($creator->first_name.' '.$creator->last_name)] : null,
        ]);
    }

    /**
     * PATCH organizations/{id}
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $organization = Organization::findOrFail($id);
        $data = $request->validate($this->rules(false), SalesManagerChange::messages());

        $this->service->update($organization, $data, $this->actor($request));

        return $this->ok($this->presentFresh($organization), __('organizations.updated'));
    }

    /**
     * DELETE organizations/{id} (soft delete; ids[] for bulk from the list page).
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->service->delete(Organization::findOrFail($id), $this->actor($request));

        return $this->ok(null, __('organizations.deleted'));
    }

    /**
     * DELETE organizations {ids: []}
     */
    public function destroyMany(Request $request): JsonResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array', ValidationRules::MIN_ONE, 'max:200'], 'ids.*' => ['integer']])['ids'];
        $organizations = Organization::whereIn('id', $ids)->get();
        foreach ($organizations as $organization) {
            $this->service->delete($organization, $this->actor($request));
        }

        return $this->ok(['deleted' => $organizations->count()], trans_choice('organizations.deleted_count', $organizations->count(), ['count' => $organizations->count()]));
    }

    /**
     * "asc" or "desc" from ?sort-order=; names sort A-Z by default, the other columns newest first.
     */
    /** @return 'asc'|'desc' */
    private function sortOrder(Request $request, string $sortField): string
    {
        $default = $sortField === 'name' ? 'asc' : 'desc';
        $requested = strtolower((string) $request->input('sort-order', $default));

        return $requested === 'desc' ? 'desc' : 'asc';
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'min:2', ValidationRules::MAX_KEY],
            'domains' => ['sometimes', 'array', 'max:50'],
            'domains.*' => ['nullable', 'string', ValidationRules::MAX_TEXT],
            'account_manager_id' => ['sometimes', 'nullable', 'integer', Rule::exists('users', 'id')->where('role', 'admin')],
            SalesManagerChange::FIELD => SalesManagerChange::rules(),
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'external_refs' => $creating ? ['sometimes', 'array'] : ['prohibited'],
            'external_refs.*' => ['string', ValidationRules::MAX_KEY],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentFresh(Organization $organization): array
    {
        $fresh = Organization::with(OrganizationPresenter::WITH)->withCount('members')->findOrFail($organization->id);

        return OrganizationPresenter::present($fresh);
    }
}
