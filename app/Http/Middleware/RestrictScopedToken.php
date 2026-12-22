<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Helpdesk\HelpdeskScopes;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Part of the /v3 group. A scoped token (a Helpdesk connection) may only reach routes that
 * declare a "token.scope:" requirement; every other route answers 403, even though the token
 * belongs to an admin. Scoped requests are rate limited by the "helpdesk" limiter (per token)
 * instead of the 60/min "api" limiter. Unscoped tokens and sessions pass through untouched.
 */
class RestrictScopedToken
{
    public function __construct(private readonly ThrottleRequests $throttle) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! HelpdeskScopes::isRestricted($request)) {
            return $next($request);
        }

        if (! self::declaresScope($request)) {
            return RequireTokenScope::denied();
        }

        return $this->throttle->handle($request, $next, 'helpdesk');
    }

    private static function declaresScope(Request $request): bool
    {
        $route = $request->route();

        if (! $route instanceof Route) {
            return false;
        }

        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && (str_starts_with($middleware, RequireTokenScope::ALIAS.':') || str_starts_with($middleware, RequireTokenScope::class.':'))) {
                return true;
            }
        }

        return false;
    }
}
