<?php

declare(strict_types=1);

namespace App\Http\Controllers\Helpdesk\Concerns;

use App\Services\Helpdesk\HelpdeskScopes;
use App\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Envelope for the Helpdesk integration endpoints. Same shape as successResponse/errorResponse,
 * but "data" is always present so JSONPath outputs have stable keys, and errors carry a
 * machine-readable "code". No data (null) is sent as {}; an empty list stays [] so list
 * endpoints keep their type when there is nothing to list.
 */
trait HelpdeskResponses
{
    protected function ok(mixed $data = null, string $message = '', int $status = 200): JsonResponse
    {
        $body = ['success' => true];
        if ($message !== '') {
            $body['message'] = $message;
        }
        $body['data'] = $data ?? new \stdClass;

        return response()->json($body, $status);
    }

    protected function fail(string $message, string $code, int $status = 422, mixed $data = null): JsonResponse
    {
        $body = ['success' => false, 'message' => $message, 'code' => $code];
        if ($data !== null) {
            $body['data'] = $data;
        }

        return response()->json($body, $status);
    }

    protected function actor(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User ? $user : null;
    }

    /**
     * "admin:<id>" for the SPA, "api:token:<id>" for a bearer token.
     */
    protected function linkedBy(Request $request): string
    {
        $tokenId = HelpdeskScopes::tokenId($request);

        return $tokenId !== null ? 'api:token:'.$tokenId : 'admin:'.($request->user()->id ?? 0);
    }

    /**
     * The page size from ?limit=, or $default when none is sent. A limit outside 1..$max is a 412
     * (as the other list limits are), not silently capped.
     */
    protected function limit(Request $request, int $default = 15, int $max = 100): int
    {
        $request->validate(['limit' => ['nullable', 'integer', 'min:1', 'max:'.$max]]);

        return $request->filled('limit') ? (int) $request->input('limit') : $default;
    }
}
