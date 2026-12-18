<?php

declare(strict_types=1);

namespace App\Http\Controllers\Organization;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpdesk\Concerns\HelpdeskResponses;
use App\Model\Organization\Organization;
use App\Model\Organization\OrganizationExternalRef;
use App\Services\Organization\DomainNormalizer;
use App\Services\Organization\ExternalRefTakenException;
use App\Services\Organization\OrganizationLinkedException;
use App\Services\Organization\OrganizationMatcher;
use App\Services\Organization\OrganizationPresenter;
use App\Services\Organization\OrganizationRollup;
use App\Services\Organization\OrganizationService;
use App\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Spatie\Activitylog\Models\Activity;

/**
 * Staff-only organisations (admin SPA at /organizations*, Faveo Helpdesk at /v3/organizations*).
 * Never reachable by clients: auth + admin here, and nothing in the client panel calls it.
 */
class OrganizationController extends Controller
{
    use HelpdeskResponses;

    private const SORTS = ['name', 'created_at', 'members_count', 'updated_at'];

    public function __construct(
        private readonly OrganizationService $service,
        private readonly OrganizationMatcher $matcher,
        private readonly OrganizationRollup $rollup,
    ) {
        $this->middleware('auth');
        $this->middleware('admin');
    }

    /**
     * GET organizations
     */
    public function index(Request $request): JsonResponse
    {
        $sortField = in_array($request->input('sort-field'), self::SORTS, true) ? (string) $request->input('sort-field') : 'name';
        $sortOrder = strtolower((string) $request->input('sort-order', $sortField === 'name' ? 'asc' : 'desc')) === 'desc' ? 'desc' : 'asc';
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
        $data = $request->validate($this->rules(true));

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
        $data = $request->validate($this->rules(false));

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
        $ids = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['integer']])['ids'];
        $organizations = Organization::whereIn('id', $ids)->get();
        foreach ($organizations as $organization) {
            $this->service->delete($organization, $this->actor($request));
        }

        return $this->ok(['deleted' => $organizations->count()], trans_choice('organizations.deleted_count', $organizations->count(), ['count' => $organizations->count()]));
    }

    /**
     * GET organizations/{id}/members
     */
    public function members(Request $request, int $id): JsonResponse
    {
        $organization = Organization::findOrFail($id);
        $search = trim((string) $request->input('search-query', ''));

        $paginator = $organization->members()
            ->select('users.id', 'users.first_name', 'users.last_name', 'users.email', 'users.company', 'users.deleted_at')
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('users.email', 'like', likePattern($search))
                ->orWhere(DB::raw("CONCAT(users.first_name, ' ', users.last_name)"), 'like', likePattern($search))))
            ->orderByDesc('organization_user.is_primary')
            ->orderBy('users.first_name')
            ->paginate($this->limit($request, 20));

        return $this->ok($paginator->through(fn (User $user): array => $this->presentMember($user)));
    }

    /**
     * POST organizations/{id}/members {user_ids[]|emails[], role}
     */
    public function addMembers(Request $request, int $id): JsonResponse
    {
        $organization = Organization::findOrFail($id);
        $data = $request->validate([
            'user_ids' => ['required_without:emails', 'array', 'max:500'],
            'user_ids.*' => ['integer'],
            'emails' => ['required_without:user_ids', 'array', 'max:500'],
            'emails.*' => ['string', 'email'],
            'role' => ['nullable', Rule::in(Organization::ROLES)],
        ], [
            // Name the address the staff member typed, not the array index ("emails.2").
            'emails.*.string' => __('organizations.email_invalid'),
            'emails.*.email' => __('organizations.email_invalid'),
        ]);

        $userIds = array_map('intval', $data['user_ids'] ?? []);
        $notFound = [];
        if (! empty($data['emails'])) {
            $emails = array_map(fn (string $e): string => strtolower(trim($e)), $data['emails']);
            $users = User::whereIn(DB::raw('LOWER(email)'), $emails)->get(['id', 'email', 'role']);
            $found = $users->mapWithKeys(fn (User $u) => [strtolower((string) $u->email) => (int) $u->id]);
            $notFound = array_values(array_diff($emails, $found->keys()->all()));
            $userIds = array_merge($userIds, $found->values()->all());
            // Staff typed into the e-mail box: report it against that box, naming the address.
            $staffEmails = $users->filter(fn (User $u): bool => $u->role === 'admin')->map(fn (User $u): string => strtolower((string) $u->email))->values()->all();
            if ($staffEmails !== []) {
                return errorResponse(['emails' => __('organizations.staff_not_members', ['emails' => implode(', ', $staffEmails)])], 412);
            }
        }

        if ($notFound !== []) {
            return errorResponse(['emails' => __('organizations.emails_not_found', ['emails' => implode(', ', $notFound)])], 412);
        }

        // New members join with the role (default "member"); existing members are left as they are,
        // and the message says so (a role is changed with PATCH members/{userId}).
        $userIds = array_values(array_unique($userIds));
        $added = $this->service->addMembers($organization, $userIds, $data['role'] ?? null, $this->actor($request));
        $already = array_values(array_diff($userIds, $added));

        return $this->ok(
            ['added' => $added, 'already_members' => $already, 'members_count' => $organization->members()->count()],
            match (true) {
                $added === [] && $already !== [] => __('organizations.already_members'),
                $already !== [] => __('organizations.members_added_some_already'),
                default => __('organizations.members_added'),
            },
        );
    }

    /**
     * PATCH organizations/{id}/members/{userId} {role?, is_primary?}
     */
    public function updateMember(Request $request, int $id, int $userId): JsonResponse
    {
        $organization = Organization::findOrFail($id);
        $user = $organization->members()->where('users.id', $userId)->firstOrFail();
        $data = $request->validate([
            'role' => ['sometimes', Rule::in(Organization::ROLES)],
            'is_primary' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('is_primary', $data)) {
            $data['is_primary'] = (bool) $data['is_primary'];
        }

        $this->service->updateMember($organization, $user, $data, $this->actor($request));

        return $this->ok($this->presentMember($organization->members()->where('users.id', $userId)->firstOrFail()), $this->memberUpdatedMessage($organization, $user, $data));
    }

    /**
     * Says what changed for the member (their role, or which organisation is their primary one),
     * not "Organisation updated.": the organisation itself did not change.
     *
     * @param  array{role?: string, is_primary?: bool}  $data
     */
    private function memberUpdatedMessage(Organization $organization, User $user, array $data): string
    {
        $name = trim($user->first_name.' '.$user->last_name) ?: (string) $user->email;
        $changesRole = array_key_exists('role', $data);
        $changesPrimary = array_key_exists('is_primary', $data);

        if ($changesRole && ! $changesPrimary) {
            $key = 'organizations.roles.'.$data['role'];
            $role = __($key);

            return __('organizations.member_role_changed', ['name' => $name, 'role' => $role === $key ? $data['role'] : $role]);
        }
        if ($changesPrimary && ! $changesRole) {
            return __($data['is_primary'] ? 'organizations.member_primary_set' : 'organizations.member_primary_unset', ['name' => $name, 'organization' => $organization->name]);
        }

        return __('organizations.member_updated', ['name' => $name]);
    }

    /**
     * DELETE organizations/{id}/members/{userId}
     */
    public function removeMember(Request $request, int $id, int $userId): JsonResponse
    {
        $organization = Organization::findOrFail($id);
        $user = $organization->members()->where('users.id', $userId)->firstOrFail();

        $this->service->removeMember($organization, $user, $this->actor($request));

        return $this->ok(null, __('organizations.member_removed'));
    }

    /**
     * PUT organizations/{id}/external-refs/{system} {external_id, external_url?, meta?}
     */
    public function putExternalRef(Request $request, int $id, string $system): JsonResponse
    {
        $organization = Organization::findOrFail($id);
        abort_unless((bool) preg_match('/^[a-z0-9_-]{1,32}$/i', $system), 404);
        $data = $request->validate([
            'external_id' => ['required', 'string', 'max:191'],
            'external_url' => ['nullable', 'url', 'max:512'],
            'meta' => ['nullable', 'array'],
            // true: an external record linked to another organisation moves here instead of a 409
            'replace' => ['nullable', 'boolean'],
            // true: a 409 instead of replacing the record this organisation is already linked to
            'keep_existing' => ['nullable', 'boolean'],
        ]);

        try {
            $ref = $this->service->setExternalRef($organization, $system, $data, $this->linkedBy($request));
        } catch (ExternalRefTakenException $e) {
            return $this->fail(__('organizations.external_ref_taken'), 'external_ref_taken', 409, ['organization_id' => $e->organizationId]);
        } catch (OrganizationLinkedException $e) {
            return $this->fail(__('organizations.organization_linked', ['id' => $e->externalId]), 'organization_linked', 409, ['external_id' => $e->externalId]);
        }

        return $this->ok([
            'system' => $ref->system,
            'external_id' => $ref->external_id,
            'external_url' => $ref->external_url,
            'linked_by' => $ref->linked_by,
            'organization_id' => $organization->id,
            // false: the organisation already had this link (nothing was written, no webhook was sent)
            'changed' => $ref->wasRecentlyCreated || $ref->wasChanged(),
        ], __('organizations.linked'));
    }

    /**
     * DELETE organizations/{id}/external-refs/{system}
     */
    public function deleteExternalRef(Request $request, int $id, string $system): JsonResponse
    {
        $organization = Organization::findOrFail($id);
        if (! $this->service->removeExternalRef($organization, $system, $this->actor($request), $this->linkedBy($request))) {
            return $this->fail(__('message.record_not_found'), 'not_found', 404);
        }

        return $this->ok(null, __('organizations.unlinked'));
    }

    /**
     * GET organizations/lookup?email=|domain=|external_system=&external_id=|name=
     */
    public function lookup(Request $request): JsonResponse
    {
        $query = $request->validate([
            'email' => ['nullable', 'string', 'max:255'],
            'domain' => ['nullable', 'string', 'max:255'],
            'external_system' => ['nullable', 'string', 'max:32'],
            'external_id' => ['nullable', 'string', 'max:191'],
            'name' => ['nullable', 'string', 'max:191'],
        ]);
        if (array_filter($query) === [] || (count(array_filter($query)) === 1 && ! empty($query['external_system']))) {
            return errorResponse(['email' => __('organizations.lookup_needs_input')], 412);
        }

        return $this->ok(['matches' => $this->matcher->lookup($query)]);
    }

    /**
     * POST organizations/match {items: [{key, external_id, name, domains[], member_emails[]}]} (≤ 100)
     */
    public function match(Request $request): JsonResponse
    {
        $data = $request->validate([
            'external_system' => ['nullable', 'string', 'max:32'],
            'items' => ['required', 'array', 'min:1', 'max:'.OrganizationMatcher::MAX_BATCH],
            'items.*.key' => ['nullable', 'string', 'max:191'],
            'items.*.external_id' => ['nullable', 'string', 'max:191'],
            'items.*.name' => ['nullable', 'string', 'max:191'],
            'items.*.domains' => ['nullable'],
            'items.*.member_emails' => ['nullable', 'array', 'max:'.OrganizationMatcher::MAX_MEMBER_EMAILS],
        ]);

        $results = array_map(
            fn (array $item): array => $this->matcher->match($item + ['external_system' => $data['external_system'] ?? 'faveo']),
            $data['items'],
        );

        return $this->ok(['results' => $results]);
    }

    /**
     * GET organizations/{id}/summary
     */
    public function summary(int $id): JsonResponse
    {
        return $this->ok($this->rollup->summary(Organization::findOrFail($id)));
    }

    /**
     * GET organizations/{id}/orders
     */
    public function orders(Request $request, int $id): JsonResponse
    {
        return $this->ok($this->rollup->orders(Organization::findOrFail($id), $this->limit($request), (int) $request->input('page', 1)));
    }

    /**
     * GET organizations/{id}/invoices
     */
    public function invoices(Request $request, int $id): JsonResponse
    {
        return $this->ok($this->rollup->invoices(Organization::findOrFail($id), $this->limit($request), (int) $request->input('page', 1)));
    }

    /**
     * GET organizations/{id}/payments
     */
    public function payments(Request $request, int $id): JsonResponse
    {
        return $this->ok($this->rollup->payments(Organization::findOrFail($id), $this->limit($request), (int) $request->input('page', 1)));
    }

    /**
     * GET organizations/{id}/activity — the organisation's audit trail.
     */
    public function activity(Request $request, int $id): JsonResponse
    {
        $organization = Organization::withTrashed()->findOrFail($id);
        $paginator = Activity::query()
            ->where('subject_type', $organization->getMorphClass())
            ->where('subject_id', $organization->id)
            ->with('causer:id,first_name,last_name')
            ->latest('id')
            ->paginate($this->limit($request, 20));

        $memberIds = $paginator->getCollection()->map(fn ($a): int => (int) ($a->properties['user_id'] ?? 0))->filter()->unique();
        $members = User::withTrashed()->whereIn('id', $memberIds)->get(['id', 'first_name', 'last_name', 'email'])->keyBy('id');

        return $this->ok($paginator->through(fn ($a): array => [
            'id' => $a->id,
            'description' => $a->description,
            'summary' => $this->activitySummary((string) $a->description, $a->properties?->all() ?? [], $members),
            'properties' => $a->properties,
            'causer' => $a->causer instanceof User ? trim($a->causer->first_name.' '.$a->causer->last_name) : null,
            'created_at' => $a->created_at,
        ]));
    }

    /**
     * The activity line staff read: names the member and the external system in plain words
     * instead of "Organisation member added" / "Organisation linked to faveo_helpdesk".
     *
     * @param  array<string, mixed>  $properties
     * @param  \Illuminate\Support\Collection<int, User>  $members
     */
    private function activitySummary(string $description, array $properties, \Illuminate\Support\Collection $members): string
    {
        $memberKeys = [
            'Organisation member added' => 'organizations.activity_member_added',
            'Organisation member removed' => 'organizations.activity_member_removed',
            'Organisation member updated' => 'organizations.activity_member_updated',
        ];
        if (isset($memberKeys[$description])) {
            $member = $members->get((int) ($properties['user_id'] ?? 0));
            $name = $member instanceof User
                ? trim(trim($member->first_name.' '.$member->last_name).' <'.$member->email.'>')
                : __('organizations.a_removed_client');

            $summary = __($memberKeys[$description], ['member' => $name]);
            $changes = $description === 'Organisation member updated' ? $this->memberChanges($properties) : [];

            return $changes === [] ? $summary : $summary.' ('.implode('; ', $changes).')';
        }

        foreach (['Organisation linked to ' => 'organizations.activity_linked', 'Organisation unlinked from ' => 'organizations.activity_unlinked'] as $prefix => $key) {
            if (str_starts_with($description, $prefix)) {
                $system = (string) ($properties['system'] ?? substr($description, strlen($prefix)));

                return __($key, ['system' => OrganizationPresenter::systemLabel($system)]);
            }
        }

        return $description;
    }

    /**
     * What a member update changed, in plain words: "role: Member → Owner", "set as primary organisation".
     *
     * @param  array<string, mixed>  $properties
     * @return list<string>
     */
    private function memberChanges(array $properties): array
    {
        $role = fn (mixed $key): string => is_string($key) && in_array($key, Organization::ROLES, true) ? (string) __('organizations.roles.'.$key) : (string) $key;
        $changes = [];
        if (isset($properties['role'])) {
            $changes[] = isset($properties['previous_role'])
                ? __('organizations.activity_role_changed', ['from' => $role($properties['previous_role']), 'to' => $role($properties['role'])])
                : __('organizations.activity_role_set', ['role' => $role($properties['role'])]);
        }
        if (array_key_exists('is_primary', $properties)) {
            $changes[] = $properties['is_primary'] ? __('organizations.activity_primary_set') : __('organizations.activity_primary_unset');
        }

        return array_map('strval', $changes);
    }

    /**
     * GET users/{id}/organizations — a client's organisations (admin user page, Helpdesk).
     */
    public function userOrganizations(int $id): JsonResponse
    {
        $user = User::withTrashed()->findOrFail($id);
        $organizations = $user->organizations()->with('externalRefs')->orderByDesc('organization_user.is_primary')->orderBy('name')->get();

        return $this->ok($organizations->map(fn (Organization $o): array => OrganizationPresenter::brief($o) + [
            'role' => $o->getRelationValue('pivot')?->role,
            'is_primary' => (bool) $o->getRelationValue('pivot')?->is_primary,
        ])->values()->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'min:2', 'max:191'],
            'domains' => ['sometimes', 'array', 'max:50'],
            'domains.*' => ['nullable', 'string', 'max:255'],
            'account_manager_id' => ['sometimes', 'nullable', 'integer', Rule::exists('users', 'id')->where('role', 'admin')],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'external_refs' => $creating ? ['sometimes', 'array'] : ['prohibited'],
            'external_refs.*' => ['string', 'max:191'],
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

    /**
     * @return array<string, mixed>
     */
    private function presentMember(User $user): array
    {
        $pivot = $user->getRelationValue('pivot');

        return [
            'user_id' => $user->id,
            'name' => trim($user->first_name.' '.$user->last_name),
            'email' => $user->email,
            'company' => $user->company,
            'role' => $pivot?->role,
            'is_primary' => (bool) $pivot?->is_primary,
            'joined_at' => $pivot?->created_at,
            'suspended' => $user->deleted_at !== null,
        ];
    }
}
