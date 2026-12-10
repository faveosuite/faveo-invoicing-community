<?php

declare(strict_types=1);

namespace App\Http\Controllers\Organization;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpdesk\Concerns\HelpdeskResponses;
use App\Model\Organization\Organization;
use App\Model\Organization\OrganizationSuggestion;
use App\Services\Organization\OrganizationSuggester;
use App\Services\Organization\SuggestionDomainTakenException;
use App\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin "Organisations › Suggestions": review backfill proposals (accept / merge / ignore).
 * Admin session only; scoped tokens never reach these routes (no token.scope declaration).
 */
class OrganizationSuggestionController extends Controller
{
    use HelpdeskResponses;

    public function __construct(private readonly OrganizationSuggester $suggester)
    {
        $this->middleware('auth');
        $this->middleware('admin');
    }

    /**
     * GET organization-suggestions?status=pending|accepted|merged|ignored&strength=strong|medium|weak&search-query=
     */
    public function index(Request $request): JsonResponse
    {
        $status = in_array($request->input('status'), [OrganizationSuggestion::PENDING, OrganizationSuggestion::ACCEPTED, OrganizationSuggestion::MERGED, OrganizationSuggestion::IGNORED], true)
            ? (string) $request->input('status') : OrganizationSuggestion::PENDING;
        $score = ['strong' => OrganizationSuggestion::STRONG, 'medium' => OrganizationSuggestion::MEDIUM, 'weak' => OrganizationSuggestion::WEAK][(string) $request->input('strength')] ?? null;
        $search = trim((string) $request->input('search-query', ''));

        $paginator = OrganizationSuggestion::query()
            ->where('status', $status)
            ->when($score !== null, fn ($q) => $q->where('score', $score))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', likePattern($search))->orWhere('domain', 'like', likePattern($search))))
            ->orderByDesc('score')
            ->orderByRaw('JSON_LENGTH(user_ids) DESC')
            ->orderBy('name')
            ->paginate($this->limit($request, 20));

        $userIds = $paginator->getCollection()->flatMap(fn (OrganizationSuggestion $s): array => array_slice($s->user_ids, 0, 10))->unique();
        $users = User::whereIn('id', $userIds)->get(['id', 'first_name', 'last_name', 'email', 'company'])->keyBy('id');
        // Pending suggestions whose domain an organisation owns are to be merged into it.
        $owners = $status === OrganizationSuggestion::PENDING
            ? $this->suggester->domainOwners($paginator->getCollection()->pluck('domain')->all())
            : [];

        return $this->ok($paginator->through(fn (OrganizationSuggestion $s): array => [
            'id' => $s->id,
            'name' => $s->name,
            'domain' => $s->domain,
            'strength' => OrganizationSuggestion::strength($s->score),
            'members_count' => count($s->user_ids),
            'members' => collect(array_slice($s->user_ids, 0, 10))
                ->map(fn (int $id): ?User => $users->get($id))
                ->filter()
                ->map(fn (User $u): array => [
                    'id' => $u->id,
                    'name' => trim($u->first_name.' '.$u->last_name),
                    'email' => $u->email,
                    'company' => $u->company,
                ])->values()->all(),
            'matches_organization' => isset($owners[(string) $s->domain])
                ? ['id' => $owners[(string) $s->domain]->id, 'name' => $owners[(string) $s->domain]->name]
                : null,
            'status' => $s->status,
            'organization_id' => $s->organization_id,
            'resolved_at' => $s->resolved_at,
        ]));
    }

    /**
     * POST organization-suggestions/refresh — rebuild pending suggestions now.
     */
    public function refresh(Request $request): JsonResponse
    {
        $data = $request->validate(['min_members' => ['nullable', 'integer', 'min:2', 'max:100']]);

        return $this->ok($this->suggester->build((int) ($data['min_members'] ?? 2)), __('organizations.suggestions_refreshed'));
    }

    /**
     * POST organization-suggestions/{id}/accept {name?, user_ids?}
     * 409 {code: domain_taken} when another organisation owns the suggestion's domain (merge instead).
     */
    public function accept(Request $request, int $id): JsonResponse
    {
        $suggestion = $this->pending($id);
        $data = $request->validate([
            'name' => ['nullable', 'string', 'min:2', 'max:191'],
            'user_ids' => ['nullable', 'array'],
            'user_ids.*' => ['integer'],
        ]);

        try {
            $organization = $this->suggester->accept($suggestion, $this->actor($request), $data['name'] ?? null, isset($data['user_ids']) ? array_values(array_map('intval', $data['user_ids'])) : null);
        } catch (SuggestionDomainTakenException $e) {
            return $this->fail($e->getMessage(), 'domain_taken', 409, [
                'domain' => $e->domain,
                'organization' => ['id' => $e->organization->id, 'name' => $e->organization->name],
            ]);
        }

        return $this->ok(['organization_id' => $organization->id], __('organizations.suggestion_accepted'), 201);
    }

    /**
     * POST organization-suggestions/{id}/merge {organization_id, user_ids?}
     */
    public function merge(Request $request, int $id): JsonResponse
    {
        $suggestion = $this->pending($id);
        $data = $request->validate([
            'organization_id' => ['required', 'integer', Rule::exists('organizations', 'id')->whereNull('deleted_at')],
            'user_ids' => ['nullable', 'array'],
            'user_ids.*' => ['integer'],
        ]);

        $organization = $this->suggester->merge(
            $suggestion,
            Organization::findOrFail((int) $data['organization_id']),
            $this->actor($request),
            isset($data['user_ids']) ? array_values(array_map('intval', $data['user_ids'])) : null,
        );

        return $this->ok(['organization_id' => $organization->id], __('organizations.suggestion_merged'));
    }

    /**
     * POST organization-suggestions/{id}/ignore
     */
    public function ignore(Request $request, int $id): JsonResponse
    {
        $this->suggester->ignore($this->pending($id), $this->actor($request));

        return $this->ok(null, __('organizations.suggestion_ignored'));
    }

    private function pending(int $id): OrganizationSuggestion
    {
        return OrganizationSuggestion::where('status', OrganizationSuggestion::PENDING)->findOrFail($id);
    }
}
