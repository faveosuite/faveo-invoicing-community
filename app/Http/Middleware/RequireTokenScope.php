<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Helpdesk\HelpdeskScopes;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware "token.scope:a,b": a scoped bearer token must carry at least one of the listed
 * scopes. Sessions and unscoped tokens are not affected, so declaring a scope on a shared
 * web.php route changes nothing for the admin SPA or for existing integrations.
 */
class RequireTokenScope
{
    public const ALIAS = 'token.scope';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$scopes): Response
    {
        $tokenScopes = HelpdeskScopes::restrictedScopes($request);

        if ($tokenScopes === null || array_intersect($scopes, $tokenScopes) !== []) {
            return $next($request);
        }

        return self::denied(array_values($scopes));
    }

    /**
     * @param  list<string>  $scopes
     */
    public static function denied(array $scopes = []): Response
    {
        return response()->json([
            'success' => false,
            'message' => $scopes === []
                ? __('helpdesk.token_scope_route_not_allowed')
                : __('helpdesk.token_scope_missing', ['scopes' => implode(', ', $scopes)]),
            'code' => 'token_scope_insufficient',
        ], 403);
    }
}
