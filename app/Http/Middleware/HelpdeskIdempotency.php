<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Model\Helpdesk\IdempotencyKey;
use App\Services\Helpdesk\HelpdeskScopes;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware "helpdesk.idempotent" for the Helpdesk write endpoints.
 *
 * Every request must carry an Idempotency-Key header. The first request with a key runs and its
 * response is stored; a retry with the same key and the same body gets that response again with
 * "Idempotent-Replayed: true", so a double click or a network retry never resends an invoice or
 * cancels twice. The same key with a different body is refused (409 idempotency_key_reused), and
 * so is a retry while the first request is still running (409 request_in_progress). Keys belong
 * to the token (or admin session) that sent them and are kept for helpdesk.idempotency_ttl_hours.
 * Server errors (5xx) are not stored, so the caller may retry them.
 */
class HelpdeskIdempotency
{
    public const ALIAS = 'helpdesk.idempotent';

    public const HEADER = 'Idempotency-Key';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $key = trim((string) $request->header(self::HEADER, ''));
        if ($key === '' || strlen($key) > 191) {
            return $this->error(__('helpdesk.idempotency_key_required'), 'idempotency_key_required', 400);
        }

        $owner = $this->owner($request);
        if ($owner === null) {
            return $next($request); // unauthenticated: let the auth middleware answer
        }

        $hash = $this->hash($request);
        $record = $this->claim($owner, $key, $hash);

        if (! $record instanceof IdempotencyKey) {
            $existing = IdempotencyKey::where('owner', $owner)->where('idempotency_key', $key)->first();
            if (! $existing instanceof IdempotencyKey) {
                return $this->error(__('helpdesk.idempotency_in_progress'), 'request_in_progress', 409);
            }
            if (! hash_equals($existing->request_hash, $hash)) {
                return $this->error(__('helpdesk.idempotency_key_reused'), 'idempotency_key_reused', 409);
            }
            if ($existing->status_code === null) {
                return $this->error(__('helpdesk.idempotency_in_progress'), 'request_in_progress', 409);
            }

            return response((string) $existing->response, $existing->status_code, [
                'Content-Type' => 'application/json',
                'Idempotent-Replayed' => 'true',
            ]);
        }

        try {
            $response = $next($request);
        } catch (\Throwable $throwable) {
            $record->delete();

            throw $throwable;
        }

        if ($response->getStatusCode() >= 500) {
            $record->delete();

            return $response;
        }

        $record->forceFill([
            'status_code' => $response->getStatusCode(),
            'response' => (string) $response->getContent(),
        ])->save();

        return $response;
    }

    /**
     * Inserts the in-flight row, or returns null when this owner already used the key (an
     * expired row is dropped first, so the key can be used again after the retention period).
     */
    private function claim(string $owner, string $key, string $hash): ?IdempotencyKey
    {
        IdempotencyKey::where('owner', $owner)->where('idempotency_key', $key)
            ->where('created_at', '<', now()->subHours((int) config('helpdesk.idempotency_ttl_hours', 24)))
            ->delete();

        try {
            return IdempotencyKey::create(['owner' => $owner, 'idempotency_key' => $key, 'request_hash' => $hash]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    private function owner(Request $request): ?string
    {
        $tokenId = HelpdeskScopes::tokenId($request);
        if ($tokenId !== null) {
            return 'token:'.$tokenId;
        }

        $user = $request->user();

        return $user !== null ? 'user:'.$user->getAuthIdentifier() : null;
    }

    private function hash(Request $request): string
    {
        $input = $request->input();
        $this->sortRecursive($input);

        return hash('sha256', $request->method().' '.$request->path().' '.json_encode($input));
    }

    /**
     * @param  array<mixed>  $value
     */
    private function sortRecursive(array &$value): void
    {
        ksort($value);
        foreach ($value as &$item) {
            if (is_array($item)) {
                $this->sortRecursive($item);
            }
        }
    }

    private function error(string $message, string $code, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message, 'code' => $code], $status);
    }
}
