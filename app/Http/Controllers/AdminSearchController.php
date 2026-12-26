<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Controllers\Helpdesk\Concerns\HelpdeskResponses;
use App\Services\Helpdesk\HelpdeskSearch;
use App\Services\Helpdesk\RecordPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The admin panel's "find anything" box: clients, organisations, orders, invoices and licences by
 * number, e-mail, domain or name. Staff only; scoped Helpdesk tokens use helpdesk/search instead.
 */
class AdminSearchController extends Controller
{
    use HelpdeskResponses;

    private const LIMIT = 15;

    /** Admin SPA page for each result type. */
    private const PATHS = [
        'client' => '/users/',
        'organization' => '/organizations/',
        'order' => '/orders/',
        'licence' => '/orders/',
        'invoice' => '/invoices/',
    ];

    public function __construct(private readonly HelpdeskSearch $searcher)
    {
        $this->middleware('auth');
        $this->middleware('admin');
    }

    /**
     * GET admin-search?q=
     */
    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->validate(['q' => ['required', 'string', 'min:2', 'max:255']])['q']);

        // Organisations first for a name or domain: a company name also prefixes many of its
        // clients, which would otherwise fill the list before the organisation itself. An e-mail
        // address names a client, so that client leads and their organisations follow.
        $organizations = $this->searcher->search($q, ['organization'], 5);
        $others = $this->searcher->search($q, array_values(array_diff(HelpdeskSearch::TYPES, ['organization'])), self::LIMIT);
        $ordered = str_contains($q, '@') ? [...$others, ...$organizations] : [...$organizations, ...$others];

        $results = array_map(fn (array $row): array => [
            'type' => $row['type'],
            'id' => $row['id'],
            'label' => $row['label'],
            'path' => $this->path($row),
        ] + ($row['type'] === 'client' ? ['suspended' => (bool) ($row['suspended'] ?? false)] : []), array_slice($ordered, 0, self::LIMIT));

        return $this->ok(['query' => $q, 'results' => $results]);
    }

    /**
     * A suspended (soft-deleted) client has no profile page; the suspended list, filtered to their
     * e-mail address, is where staff restore or delete them.
     *
     * @param  array<string, mixed>  $row
     */
    private function path(array $row): string
    {
        if ($row['type'] === 'client' && ! empty($row['suspended'])) {
            return '/'.RecordPresenter::suspendedClientPath((string) ($row['client_email'] ?? ''));
        }

        return self::PATHS[$row['type']].$row['id'];
    }
}
