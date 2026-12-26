<?php

declare(strict_types=1);

namespace App\Services\Organization;

use App\Events\Organization\OrganizationChanged;
use App\Model\Organization\Organization;
use App\Model\Organization\OrganizationDomain;
use App\Model\Organization\OrganizationExternalRef;
use App\Model\Organization\OrganizationLinkDismissal;
use App\Model\Organization\OrganizationSuggestion;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Writes to organisations, their domains, members and external references. Every change is
 * recorded in the activity log and announced with OrganizationChanged (after commit).
 */
class OrganizationService
{
    /**
     * @param  array<string, mixed>  $data  name, domains[], account_manager_id, sales_manager_id, notes, external_refs{system: id}
     */
    public function create(array $data, ?User $actor, string $source = 'manual', ?string $linkedBy = null): Organization
    {
        $domains = $this->validatedDomains($data['domains'] ?? []);

        $organization = DB::transaction(function () use ($data, $actor, $source, $domains, $linkedBy): Organization {
            $organization = Organization::create([
                'name' => trim($data['name']),
                'slug' => Organization::uniqueSlug($data['name']),
                'account_manager_id' => $data['account_manager_id'] ?? null,
                SalesManagerChange::FIELD => $data[SalesManagerChange::FIELD] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor?->id,
                'source' => in_array($source, Organization::SOURCES, true) ? $source : 'manual',
            ]);

            $this->syncDomains($organization, $domains);

            foreach ($data['external_refs'] ?? [] as $system => $externalId) {
                $this->setExternalRef($organization, (string) $system, ['external_id' => (string) $externalId], $linkedBy ?? $this->linkedBy($actor), false);
            }

            return $organization;
        });

        $this->log($organization, $actor, 'Organisation created', ['source' => $organization->source]);
        if ($organization->sales_manager_id !== null) {
            $this->log($organization, $actor, SalesManagerChange::DESCRIPTION, SalesManagerChange::properties(null, $organization->sales_manager_id));
        }
        OrganizationChanged::dispatch(OrganizationChanged::CREATED, $organization);

        return $organization;
    }

    /**
     * @param  array<string, mixed>  $data  any of name, domains[], account_manager_id, sales_manager_id, notes
     */
    public function update(Organization $organization, array $data, ?User $actor): Organization
    {
        $domains = array_key_exists('domains', $data) ? $this->validatedDomains($data['domains'] ?? [], $organization->id) : null;
        $previousSalesManager = $organization->sales_manager_id;

        $changed = DB::transaction(fn (): array => $this->applyUpdate($organization, $data, $domains));

        $changed = array_values(array_diff(array_unique($changed), ['updated_at']));
        $this->logUpdate($organization, $actor, $changed, $previousSalesManager);
        if ($changed !== []) {
            OrganizationChanged::dispatch(OrganizationChanged::UPDATED, $organization, null, $changed);
        }

        return $organization;
    }

    /**
     * Saves the new values and domains; returns the names of what changed.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>|null  $domains
     * @return list<string>
     */
    private function applyUpdate(Organization $organization, array $data, ?array $domains): array
    {
        if (array_key_exists('name', $data) && trim((string) $data['name']) !== $organization->name) {
            $organization->name = trim((string) $data['name']);
            $organization->slug = Organization::uniqueSlug($organization->name, $organization->id);
        }
        foreach (['account_manager_id', SalesManagerChange::FIELD, 'notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $organization->setAttribute($field, $data[$field]);
            }
        }
        $changed = array_keys($organization->getDirty());
        $organization->save();

        if ($domains !== null) {
            $before = $organization->domains()->pluck('domain')->sort()->values()->all();
            $this->syncDomains($organization, $domains);
            $after = collect($domains)->sort()->values()->all();
            if ($before !== $after) {
                $changed[] = 'domains';
            }
        }

        return $changed;
    }

    /**
     * A new sales manager gets its own line naming both people; the other changes share one.
     *
     * @param  list<string>  $changed
     */
    private function logUpdate(Organization $organization, ?User $actor, array $changed, ?int $previousSalesManager): void
    {
        $others = array_values(array_diff($changed, [SalesManagerChange::FIELD]));
        if ($others !== []) {
            $this->log($organization, $actor, 'Organisation updated', ['changed' => $others]);
        }
        if ($others !== $changed) {
            $this->log($organization, $actor, SalesManagerChange::DESCRIPTION, SalesManagerChange::properties($previousSalesManager, $organization->sales_manager_id));
        }
    }

    public function delete(Organization $organization, ?User $actor): void
    {
        // The organization.deleted webhook still names the links the organisation had, so the
        // other system knows which of its records lost their counterpart.
        $organization->loadMissing('externalRefs');
        $refs = OrganizationPresenter::externalRefMap($organization);

        DB::transaction(function () use ($organization): void {
            $memberIds = $organization->memberIds();
            $organization->delete();
            // A deleted organisation no longer holds its links: the external records can be
            // linked to another organisation (one organisation per system and external id).
            $organization->externalRefs()->delete();
            self::reopenSuggestionsOf([$organization->id]);
            // Clients whose primary organisation this was get another one of theirs as primary.
            self::settlePrimary($memberIds);
        });
        $this->log($organization, $actor, 'Organisation deleted', array_filter(['external_refs' => (array) $refs]));
        OrganizationChanged::dispatch(OrganizationChanged::DELETED, $organization);
    }

    /**
     * Adds clients (role=user) to the organisation; new members join with $role (default "member").
     * Clients who are already members are left exactly as they are: adding is never a way to
     * change a role (an admin pasting a list that includes an Owner would demote them without
     * noticing). A role is changed with updateMember().
     *
     * @param  list<int>  $userIds
     * @return list<int> ids that were added (not those already members)
     */
    public function addMembers(Organization $organization, array $userIds, ?string $role, ?User $actor): array
    {
        self::assertRole($role);
        $role ??= 'member';
        $users = User::whereIn('id', $userIds)->get(['id', 'email', 'role']);
        $staff = $users->filter(fn (User $u): bool => $u->role === 'admin');
        if ($staff->isNotEmpty()) {
            // Name the accounts, so staff know which of several entries to remove.
            throw ValidationException::withMessages(['user_ids' => __('organizations.staff_not_members', ['emails' => $staff->pluck('email')->implode(', ')])]);
        }
        $missing = array_values(array_diff(array_unique($userIds), $users->pluck('id')->map(fn ($id): int => (int) $id)->all()));
        if ($missing !== []) {
            throw ValidationException::withMessages(['user_ids' => __('organizations.users_not_found', ['ids' => implode(', ', $missing)])]);
        }

        $existing = DB::table('organization_user')->where('organization_id', $organization->id)
            ->whereIn('user_id', $userIds)->pluck('user_id')->map(fn ($id): int => (int) $id)->all();
        $added = [];

        DB::transaction(function () use ($organization, $users, $existing, $role, $actor, &$added): void {
            foreach ($users as $user) {
                if (in_array($user->id, $existing, true)) {
                    continue;
                }
                $organization->members()->attach($user->id, [
                    'role' => $role,
                    'is_primary' => false,
                    'added_by' => $actor?->id,
                ]);
                $added[] = $user->id;
            }
            // The first organisation a client joins becomes their primary one.
            self::settlePrimary($added);
        });

        foreach ($users->whereIn('id', $added) as $user) {
            $this->log($organization, $actor, 'Organisation member added', ['user_id' => $user->id, 'role' => $role]);
            OrganizationChanged::dispatch(OrganizationChanged::MEMBER_ADDED, $organization, ['user_id' => $user->id, 'email' => $user->email, 'role' => $role]);
        }

        return $added;
    }

    /**
     * @param  array{role?: string, is_primary?: bool}  $data
     */
    public function updateMember(Organization $organization, User $user, array $data, ?User $actor): void
    {
        if (array_key_exists('role', $data)) {
            self::assertRole($data['role'], required: true);
        }
        $before = DB::table('organization_user')->where(['organization_id' => $organization->id, 'user_id' => $user->id])->first(['role']);

        DB::transaction(function () use ($organization, $user, $data): void {
            $pivot = [];
            if (array_key_exists('role', $data)) {
                $pivot['role'] = $data['role'];
            }
            if (array_key_exists('is_primary', $data)) {
                if ($data['is_primary']) {
                    // A client has at most one primary organisation.
                    DB::table('organization_user')->where('user_id', $user->id)->update(['is_primary' => false]);
                }
                $pivot['is_primary'] = (bool) $data['is_primary'];
            }
            if ($pivot !== []) {
                $organization->members()->updateExistingPivot($user->id, $pivot);
            }
        });

        // The trail records what changed (old and new role, primary flag), not only that it did.
        $this->log($organization, $actor, 'Organisation member updated', ['user_id' => $user->id] + $data + array_filter([
            'previous_role' => isset($data['role']) && $before !== null && $before->role !== $data['role'] ? $before->role : null,
        ]));
        OrganizationChanged::dispatch(OrganizationChanged::UPDATED, $organization, null, ['members']);
    }

    /**
     * A member role is one of Organization::ROLES; never "" or another blank value.
     *
     * @throws ValidationException
     */
    private static function assertRole(mixed $role, bool $required = false): void
    {
        if (($role === null && ! $required) || in_array($role, Organization::ROLES, true)) {
            return;
        }

        throw ValidationException::withMessages(['role' => __('validation.in', ['attribute' => 'role'])]);
    }

    public function removeMember(Organization $organization, User $user, ?User $actor): void
    {
        $role = (string) $organization->members()->where('users.id', $user->id)->value('organization_user.role');
        DB::transaction(function () use ($organization, $user): void {
            $organization->members()->detach($user->id);
            // Leaving the primary organisation hands the flag to another of the client's organisations.
            self::settlePrimary([(int) $user->id]);
        });

        $this->log($organization, $actor, 'Organisation member removed', ['user_id' => $user->id]);
        OrganizationChanged::dispatch(OrganizationChanged::MEMBER_REMOVED, $organization, ['user_id' => $user->id, 'email' => $user->email, 'role' => $role]);
    }

    /**
     * Links the organisation to a record in another system. One organisation per (system, id);
     * aliases of a system ("faveo_helpdesk") are stored under its canonical id ("faveo").
     * Sending the link the organisation already has changes nothing: no activity, no webhook.
     * The id is stored without surrounding whitespace (OrganizationExternalRef::normalizeId), so a
     * padded copy of an id that is already linked is refused like the id itself.
     *
     * @param  array{external_id: string, external_url?: string|null, meta?: array<string, mixed>|null, replace?: bool|null, keep_existing?: bool|null}  $data  replace: move the external record here when another organisation has it;
     *                                                                                                                                                    keep_existing: refuse instead of replacing this organisation's link to another record of the system
     *
     * @throws ExternalRefTakenException
     * @throws OrganizationLinkedException the organisation is linked to another record and keep_existing was asked
     * @throws ValidationException the id is blank
     */
    public function setExternalRef(Organization $organization, string $system, array $data, string $linkedBy, bool $announce = true): OrganizationExternalRef
    {
        $system = OrganizationExternalRef::normalizeSystem($system);
        $externalId = OrganizationExternalRef::normalizeId($data['external_id']);
        if ($externalId === '') {
            throw ValidationException::withMessages(['external_id' => __('validation.required', ['attribute' => 'external id'])]);
        }
        $current = OrganizationExternalRef::where(['organization_id' => $organization->id, 'system' => $system])->value('external_id');
        if (! empty($data['keep_existing']) && $current !== null && (string) $current !== $externalId) {
            // e.g. a helpdesk linking another of its organisations here: it asks before taking the link away
            throw new OrganizationLinkedException((string) $current);
        }
        $others = OrganizationExternalRef::where('system', $system)
            ->where('external_id', $externalId)
            ->where('organization_id', '!=', $organization->id);
        // A link left behind by a deleted organisation is released.
        (clone $others)->whereDoesntHave('organization')->delete();
        $taken = (clone $others)->first();
        if ($taken && empty($data['replace'])) {
            throw new ExternalRefTakenException($taken->organization_id);
        }
        if ($taken) {
            // "replace": the external record moves here from the organisation that had it, which is
            // remembered as not being it (the person linking said so)
            $this->dismiss($taken, $linkedBy, null);
        }
        // linked again: this pair is no longer one someone removed
        OrganizationLinkDismissal::query()->where(['organization_id' => $organization->id, 'system' => $system, 'external_id' => $externalId])->delete();

        $values = [
            'external_id' => $externalId,
            'external_url' => $data['external_url'] ?? null,
            'meta' => $data['meta'] ?? null,
        ];
        $ref = OrganizationExternalRef::firstOrNew(['organization_id' => $organization->id, 'system' => $system]);
        if ($ref->exists && $ref->external_id === $values['external_id'] && $ref->external_url === $values['external_url'] && $ref->meta == $values['meta']) {
            return $ref;
        }
        if ($ref->exists && $ref->external_id !== $externalId) {
            // the organisation's link moves to another record: it is no longer the one it had
            OrganizationLinkDismissal::record($organization->id, $system, $ref->external_id, $linkedBy);
        }
        $ref->fill($values + ['linked_by' => $linkedBy])->save();

        if ($announce) {
            activity('organization')->performedOn($organization)
                ->withProperties(['system' => $system, 'external_id' => $externalId, 'linked_by' => $linkedBy])
                ->log('Organisation linked to '.$system);
            OrganizationChanged::dispatch(OrganizationChanged::UPDATED, $organization, null, ['external_refs']);
        }

        return $ref;
    }

    /**
     * Unlink the organisation from the system. The pair is remembered as removed, so matching no
     * longer offers this organisation for that record and nothing links them again by itself.
     */
    public function removeExternalRef(Organization $organization, string $system, ?User $actor, ?string $removedBy = null): bool
    {
        $system = OrganizationExternalRef::normalizeSystem($system);
        $refs = $organization->externalRefs()->where('system', $system)->get();
        foreach ($refs as $ref) {
            $this->dismiss($ref, $removedBy ?? $this->linkedBy($actor), $actor);
        }

        return $refs->isNotEmpty();
    }

    /**
     * Remove one link and remember the pair as removed.
     */
    private function dismiss(OrganizationExternalRef $ref, ?string $by, ?User $actor): void
    {
        OrganizationLinkDismissal::record($ref->organization_id, $ref->system, $ref->external_id, $by);
        $ref->delete();
        $organization = Organization::find($ref->organization_id);
        if ($organization instanceof Organization) {
            $this->log($organization, $actor, 'Organisation unlinked from '.$ref->system, ['system' => $ref->system, 'external_id' => $ref->external_id, 'unlinked_by' => $by]);
            OrganizationChanged::dispatch(OrganizationChanged::UPDATED, $organization, null, ['external_refs']);
        }
    }

    /**
     * Normalises domains and refuses invalid, free-mail and already-taken ones (412).
     *
     * @param  array<int, mixed>  $domains
     * @return list<string>
     */
    public function validatedDomains(array $domains, ?int $organizationId = null): array
    {
        $errors = [];
        $clean = [];
        foreach (array_values($domains) as $i => $raw) {
            $domain = DomainNormalizer::normalize(is_string($raw) ? $raw : null);
            if ($domain === null) {
                $errors['domains.'.$i] = __('organizations.domain_invalid', ['domain' => (string) (is_scalar($raw) ? $raw : '')]);
            } elseif (DomainNormalizer::isFreeMail($domain)) {
                $errors['domains.'.$i] = __('organizations.domain_free_mail', ['domain' => $domain]);
            } else {
                $clean[] = $domain;
            }
        }
        $clean = array_values(array_unique($clean));

        if ($errors === [] && $clean !== []) {
            $taken = OrganizationDomain::query()
                ->whereIn('domain', $clean)
                ->when($organizationId, fn ($q) => $q->where('organization_id', '!=', $organizationId))
                ->whereHas('organization')
                ->with('organization:id,name')
                ->first();
            if ($taken) {
                $errors['domains'] = __('organizations.domain_taken', ['domain' => $taken->domain, 'name' => $taken->organization->name ?? '']);
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $clean;
    }

    public function linkedBy(?User $actor, ?string $tokenId = null): string
    {
        return $tokenId !== null ? 'api:token:'.$tokenId : 'admin:'.($actor->id ?? 0);
    }

    /**
     * @param  list<string>  $domains
     */
    private function syncDomains(Organization $organization, array $domains): void
    {
        $organization->domains()->whereNotIn('domain', $domains)->delete();
        // A domain left behind by a soft-deleted organisation is released.
        OrganizationDomain::whereIn('domain', $domains)
            ->where('organization_id', '!=', $organization->id)
            ->whereDoesntHave('organization')
            ->delete();
        $existing = $organization->domains()->pluck('domain')->all();
        foreach (array_diff($domains, $existing) as $domain) {
            $organization->domains()->create(['domain' => $domain]);
        }
    }

    /**
     * Gives each of these clients one primary organisation among the live ones they belong to: a
     * flag left on a deleted organisation is cleared, and a client with live organisations but no
     * primary one gets the organisation they joined first. A client who already has a live primary
     * organisation keeps it.
     *
     * @param  list<int>  $userIds
     */
    public static function settlePrimary(array $userIds): void
    {
        foreach (array_chunk(array_values(array_unique($userIds)), 500) as $chunk) {
            DB::table('organization_user')
                ->whereIn('user_id', $chunk)
                ->where('is_primary', true)
                ->whereIn('organization_id', Organization::onlyTrashed()->select('id'))
                ->update(['is_primary' => false]);

            $live = DB::table('organization_user')
                ->join('organizations', 'organizations.id', '=', 'organization_user.organization_id')
                ->whereNull('organizations.deleted_at')
                ->whereIn('organization_user.user_id', $chunk);

            $withPrimary = (clone $live)->where('organization_user.is_primary', true)
                ->distinct()->pluck('organization_user.user_id')->map(fn ($id): int => (int) $id)->all();
            $needing = array_diff($chunk, $withPrimary);
            if ($needing === []) {
                continue;
            }

            // The earliest live membership of each client who has none flagged.
            $firstRows = (clone $live)->whereIn('organization_user.user_id', $needing)
                ->orderBy('organization_user.created_at')->orderBy('organization_user.id')
                ->get(['organization_user.id', 'organization_user.user_id'])
                ->unique('user_id')->pluck('id')->all();
            if ($firstRows !== []) {
                DB::table('organization_user')->whereIn('id', $firstRows)->update(['is_primary' => true]);
            }
        }
    }

    /**
     * Backfill suggestions that were accepted into, or merged with, an organisation that no longer
     * exists go back to "pending", so their clients can be suggested and placed again.
     *
     * @param  list<int>  $organizationIds
     */
    public static function reopenSuggestionsOf(array $organizationIds): int
    {
        return OrganizationSuggestion::query()
            ->whereIn('organization_id', $organizationIds)
            ->whereIn('status', [OrganizationSuggestion::ACCEPTED, OrganizationSuggestion::MERGED])
            ->update(['status' => OrganizationSuggestion::PENDING, 'organization_id' => null, 'resolved_by' => null, 'resolved_at' => null, 'resolution' => null]);
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function log(Organization $organization, ?User $actor, string $message, array $properties = []): void
    {
        activity('organization')
            ->performedOn($organization)
            ->causedBy($actor)
            ->withProperties($properties + ['name' => $organization->name])
            ->log($message);
    }
}
