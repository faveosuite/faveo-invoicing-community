<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses bearer tokens: a token can never mint or revoke tokens.
 */
class SessionOnly
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->bearerToken() !== null || $request->user()?->currentAccessToken() !== null) {
            return response()->json(['success' => false, 'message' => __('helpdesk.session_only'), 'code' => 'session_required'], 403);
        }

        return $next($request);
    }
}
