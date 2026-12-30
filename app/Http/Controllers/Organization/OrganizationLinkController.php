<?php

declare(strict_types=1);

namespace App\Http\Controllers\Organization;

use App\Http\Controllers\Helpdesk\Concerns\ValidationRules;
use App\Model\Organization\Organization;
use App\Services\Organization\ExternalRefTakenException;
use App\Services\Organization\OrganizationLinkedException;
use App\Services\Organization\OrganizationMatcher;
use App\Services\Organization\OrganizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Links between organisations and records of another system (Faveo Helpdesk): set and remove
 * an external reference, look up and match organisations for that system.
 */
class OrganizationLinkController extends OrganizationBaseController
{
    public function __construct(
        private readonly OrganizationService $service,
        private readonly OrganizationMatcher $matcher,
    ) {
    }

    /**
     * PUT organizations/{id}/external-refs/{system} {external_id, external_url?, meta?}
     */
    public function putExternalRef(Request $request, int $id, string $system): JsonResponse
    {
        $organization = Organization::findOrFail($id);
        abort_unless((bool) preg_match('/^[a-z0-9_-]{1,32}$/i', $system), 404);
        $data = $request->validate([
            'external_id' => ['required', 'string', ValidationRules::MAX_KEY],
            'external_url' => ['nullable', 'url', 'max:512'],
            'meta' => ['nullable', 'array'],
            // true: an external record linked to another organisation moves here instead of a 409
            'replace' => ['nullable', 'boolean'],
            // true: a 409 instead of replacing the record this organisation is already linked to
            'keep_existing' => ['nullable', 'boolean'],
        ]);

        /** @var array{external_id: string, external_url?: string|null, meta?: array<string, mixed>|null, replace?: bool|null, keep_existing?: bool|null} $data */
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
            'email' => ['nullable', 'string', ValidationRules::MAX_TEXT],
            'domain' => ['nullable', 'string', ValidationRules::MAX_TEXT],
            'external_system' => ['nullable', 'string', 'max:32'],
            'external_id' => ['nullable', 'string', ValidationRules::MAX_KEY],
            'name' => ['nullable', 'string', ValidationRules::MAX_KEY],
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
            'items' => ['required', 'array', ValidationRules::MIN_ONE, 'max:'.OrganizationMatcher::MAX_BATCH],
            'items.*.key' => ['nullable', 'string', ValidationRules::MAX_KEY],
            'items.*.external_id' => ['nullable', 'string', ValidationRules::MAX_KEY],
            'items.*.name' => ['nullable', 'string', ValidationRules::MAX_KEY],
            'items.*.domains' => ['nullable'],
            'items.*.member_emails' => ['nullable', 'array', 'max:'.OrganizationMatcher::MAX_MEMBER_EMAILS],
        ]);

        $results = array_map(
            fn (array $item): array => $this->matcher->match($item + ['external_system' => $data['external_system'] ?? 'faveo']),
            $data['items'],
        );

        return $this->ok(['results' => $results]);
    }
}
