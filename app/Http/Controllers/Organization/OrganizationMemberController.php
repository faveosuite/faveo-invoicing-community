<?php

declare(strict_types=1);

namespace App\Http\Controllers\Organization;

use App\Model\Organization\Organization;
use App\Services\Organization\OrganizationPresenter;
use App\Services\Organization\OrganizationService;
use App\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * An organisation's members (clients), and a client's organisations.
 */
class OrganizationMemberController extends OrganizationBaseController
{
    public function __construct(private readonly OrganizationService $service)
    {
        parent::__construct();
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
     * GET users/{id}/organizations — a client's organisations (admin user page, Helpdesk).
     */
    public function userOrganizations(int $id): JsonResponse
    {
        $user = User::withTrashed()->findOrFail($id);
        $organizations = $user->organizations()->with(OrganizationPresenter::BRIEF_WITH)->orderByDesc('organization_user.is_primary')->orderBy('name')->get();

        return $this->ok($organizations->map(fn (Organization $o): array => OrganizationPresenter::brief($o) + [
            'role' => $o->getRelationValue('pivot')?->role,
            'is_primary' => (bool) $o->getRelationValue('pivot')?->is_primary,
        ])->values()->all());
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
