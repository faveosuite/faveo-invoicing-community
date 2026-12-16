<?php

declare(strict_types=1);

namespace App\Services\Helpdesk;

use App\Comment;
use App\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Who asked for a Helpdesk action: the admin who owns the token (the causer) plus the helpdesk
 * agent named in the optional X-Faveo-Agent header. The header is informational only; it is
 * recorded in the activity log and in client notes and never used for authorisation.
 */
final class HelpdeskActor
{
    public const AGENT_HEADER = 'X-Faveo-Agent';

    private const MAX_HEADER_BYTES = 512;

    /**
     * The optional link back to the helpdesk record (e.g. the ticket) that notes carry. Anything
     * but an http(s) URL is a 412, not dropped without a word.
     */
    public const REFERENCE_URL_RULES = ['reference_url' => ['nullable', 'string', 'max:512', 'url:http,https']];

    /**
     * @return array{id?: int|string, name?: string, email?: string}|null
     */
    public static function agent(Request $request): ?array
    {
        $raw = (string) $request->header(self::AGENT_HEADER, '');
        if ($raw === '' || strlen($raw) > self::MAX_HEADER_BYTES) {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return null;
        }

        $agent = [];
        if (isset($decoded['id']) && (is_int($decoded['id']) || (is_string($decoded['id']) && $decoded['id'] !== ''))) {
            $agent['id'] = is_int($decoded['id']) ? $decoded['id'] : Str::limit($decoded['id'], 64, '');
        }
        foreach (['name' => 120, 'email' => 191] as $key => $max) {
            if (isset($decoded[$key]) && is_string($decoded[$key]) && trim($decoded[$key]) !== '') {
                $agent[$key] = Str::limit(strip_tags(trim($decoded[$key])), $max, '');
            }
        }

        return $agent === [] ? null : $agent;
    }

    /**
     * Who a client note reads as written by: the helpdesk agent named when it came from the helpdesk
     * ("Priya Sharma (helpdesk, via Support Bot)"), else the account that saved it.
     */
    public static function noteAuthor(?string $owner, mixed $meta): ?string
    {
        $agent = is_array($meta) && is_array($meta['agent'] ?? null) ? $meta['agent'] : [];
        $name = $agent['name'] ?? $agent['email'] ?? null;
        if (! is_string($name) || $name === '') {
            return $owner;
        }

        return __('helpdesk.note_author_agent', ['agent' => $name, 'owner' => (string) $owner]);
    }

    /**
     * Activity log entry (log "helpdesk") for an action, caused by the token owner.
     *
     * @param  array<string, mixed>  $properties
     */
    public static function audit(Request $request, string $action, ?Model $subject, array $properties = []): void
    {
        $logger = activity('helpdesk')->causedBy($request->user());
        if ($subject instanceof Model) {
            $logger->performedOn($subject);
        }

        $logger->withProperties(array_filter([
            'source' => 'helpdesk',
            'action' => $action,
            'agent' => self::agent($request),
            'token_id' => HelpdeskScopes::tokenId($request),
            ...$properties,
        ], fn ($value): bool => $value !== null))->log('Helpdesk: '.str_replace('_', ' ', $action));
    }

    /**
     * Adds a note to the client's page describing what was done from the helpdesk, with the
     * optional reference (e.g. a ticket number and its URL) the caller sent.
     */
    public static function note(Request $request, int $clientId, string $text): Comment
    {
        $agent = self::agent($request);
        $by = $agent['name'] ?? $agent['email'] ?? null;
        $reference = $request->filled('reference') ? Str::limit(trim((string) $request->input('reference')), 255, '') : null;
        $referenceUrl = $request->input('reference_url');
        $referenceUrl = is_string($referenceUrl) && filter_var($referenceUrl, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $referenceUrl)
            ? Str::limit($referenceUrl, 512, '') : null;

        $description = e($text).($by !== null ? ' '.e(__('helpdesk.note_by_agent', ['agent' => $by])) : '');

        $user = $request->user();

        return Comment::create([
            'user_id' => $clientId,
            'updated_by_user_id' => $user instanceof User ? $user->id : 0,
            'description' => $description,
            'meta' => array_filter([
                'source' => 'helpdesk',
                'reference' => $reference,
                'reference_url' => $referenceUrl,
            ]),
        ]);
    }
}
