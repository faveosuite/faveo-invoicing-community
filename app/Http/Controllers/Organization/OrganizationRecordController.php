<?php

declare(strict_types=1);

namespace App\Http\Controllers\Organization;

use App\Model\Organization\Organization;
use App\Services\Organization\OrganizationPresenter;
use App\Services\Organization\OrganizationRollup;
use App\Services\Organization\SalesManagerChange;
use App\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Activity;

/**
 * What an organisation's members have with us (summary, orders, invoices, payments) and the
 * organisation's audit trail.
 */
class OrganizationRecordController extends OrganizationBaseController
{
    public function __construct(private readonly OrganizationRollup $rollup)
    {
        parent::__construct();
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
            'summary' => SalesManagerChange::summary((string) $a->description, $a->properties?->all() ?? [])
                ?? $this->activitySummary((string) $a->description, $a->properties?->all() ?? [], $members),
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
     * @param  Collection<int, User>  $members
     */
    private function activitySummary(string $description, array $properties, Collection $members): string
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
}
