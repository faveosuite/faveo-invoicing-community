<?php

declare(strict_types=1);

namespace App\Services\Helpdesk;

use Illuminate\Http\Request;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Token;

/**
 * Passport scopes for Faveo Helpdesk connections, and the helpers that tell whether a request
 * was made with a scoped token.
 *
 * Tokens with no scopes (every token issued before these existed, and the /v3/api/login
 * "Billing" tokens) keep the full power of their user. Only tokens that carry scopes are
 * restricted (see RestrictScopedToken and RequireTokenScope).
 */
final class HelpdeskScopes
{
    public const READ = 'helpdesk.read';

    public const NOTES = 'helpdesk.notes';

    public const INVOICES = 'helpdesk.invoices';

    public const SUBSCRIPTIONS = 'helpdesk.subscriptions';

    public const PAYMENTS = 'helpdesk.payments';

    public const ORGANIZATIONS_READ = 'organizations.read';

    public const ORGANIZATIONS_WRITE = 'organizations.write';

    public const WEBHOOKS = 'webhooks.manage';

    /** Name prefix of the personal access tokens issued from Settings › Helpdesk connections. */
    public const TOKEN_PREFIX = 'Helpdesk: ';

    /**
     * @return array<string, string> scope => description
     */
    public static function descriptions(): array
    {
        return [
            self::READ => 'Read clients, orders, invoices, payments and organisations',
            self::NOTES => 'Add notes to clients and create clients',
            self::INVOICES => 'Resend invoices, send payment links, create renewal invoices',
            self::SUBSCRIPTIONS => 'Cancel or extend subscriptions, reissue licences, see full licence codes',
            self::PAYMENTS => 'Record offline payments',
            self::ORGANIZATIONS_READ => 'Read organisations and members',
            self::ORGANIZATIONS_WRITE => 'Create and update organisations, members and external references',
            self::WEBHOOKS => 'Register webhook endpoints',
        ];
    }

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return array_keys(self::descriptions());
    }

    /**
     * The scopes of the bearer token the request was authenticated with, or null when the request
     * did not use a token (session) or used an unrestricted token (no scopes, or "*").
     *
     * @return list<string>|null
     */
    public static function restrictedScopes(Request $request): ?array
    {
        $token = $request->user()?->currentAccessToken();

        $scopes = match (true) {
            $token instanceof AccessToken => (array) $token->oauth_scopes,
            $token instanceof Token => (array) $token->scopes,
            default => [],
        };

        $scopes = array_values(array_filter($scopes, is_string(...)));

        if ($scopes === [] || in_array('*', $scopes, true)) {
            return null;
        }

        return $scopes;
    }

    /**
     * /v3 paths added for the Helpdesk integration (helpdesk/*, organisations and their suggestions, a client's
     * organisations, Helpdesk token settings). They are machine-to-machine: errors are JSON, never a redirect.
     * Other /v3 routes keep their existing behaviour.
     */
    public static function isHelpdeskApiPath(Request $request): bool
    {
        return $request->is('v3/helpdesk', 'v3/helpdesk/*', 'v3/organizations', 'v3/organizations/*', 'v3/organization-suggestions', 'v3/organization-suggestions/*', 'v3/users/*/organizations', 'v3/admin-search', 'v3/settings/helpdesk-tokens', 'v3/settings/helpdesk-tokens/*');
    }

    public static function isRestricted(Request $request): bool
    {
        return self::restrictedScopes($request) !== null;
    }

    /**
     * True when the request may use $scope: always for sessions and unrestricted tokens.
     */
    public static function allows(Request $request, string $scope): bool
    {
        $scopes = self::restrictedScopes($request);

        return $scopes === null || in_array($scope, $scopes, true);
    }

    /**
     * The id of the token the request used (for rate limiting, idempotency and audit), or null.
     */
    public static function tokenId(Request $request): ?string
    {
        $token = $request->user()?->currentAccessToken();

        return match (true) {
            $token instanceof AccessToken => (string) $token->oauth_access_token_id,
            $token instanceof Token => (string) $token->id,
            default => null,
        };
    }
}
