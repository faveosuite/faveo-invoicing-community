<?php

declare(strict_types=1);

namespace App\Http\Controllers\Helpdesk;

use App\Http\Controllers\Controller;
use App\Services\Helpdesk\HelpdeskScopes;
use App\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Laravel\Passport\Token;
use Symfony\Component\HttpFoundation\Response;

/**
 * Settings › Helpdesk connections: issue, list and revoke scoped personal access tokens for
 * Faveo Helpdesk. Admin session only: a bearer token can never mint or revoke tokens.
 */
class HelpdeskTokenController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware('admin');
        $this->middleware(function (Request $request, Closure $next): Response {
            if ($request->bearerToken() !== null || $request->user()?->currentAccessToken() !== null) {
                return response()->json(['success' => false, 'message' => __('helpdesk.session_only'), 'code' => 'session_required'], 403);
            }

            return $next($request);
        });
    }

    /**
     * GET settings/helpdesk-tokens — active Helpdesk tokens of every admin, plus the scope catalogue.
     */
    public function index(): JsonResponse
    {
        $tokens = Token::query()
            ->where('name', 'like', HelpdeskScopes::TOKEN_PREFIX.'%')
            ->where('revoked', false)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderByDesc('created_at')
            ->get();

        $owners = User::withTrashed()->whereIn('id', $tokens->pluck('user_id')->filter()->unique())
            ->get(['id', 'first_name', 'last_name', 'email'])->keyBy('id');

        return successResponse('', [
            'base_url' => url('v3'),
            'scopes' => collect(HelpdeskScopes::descriptions())
                ->map(fn (string $description, string $scope): array => ['scope' => $scope, 'description' => $description])
                ->values(),
            'tokens' => $tokens->map(fn (Token $token): array => $this->present($token, $owners->get($token->user_id)))->values(),
        ]);
    }

    /**
     * POST settings/helpdesk-tokens {name, scopes[]} — the token string is returned only here.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string', Rule::in(HelpdeskScopes::all())],
        ]);

        $admin = $request->user();
        abort_unless($admin instanceof User, 401);
        $scopes = array_values(array_unique($validated['scopes']));
        $result = $admin->createToken(HelpdeskScopes::TOKEN_PREFIX.trim((string) $validated['name']), $scopes);

        $token = $result->getToken();
        abort_unless($token instanceof Token, 500);

        activity('helpdesk')
            ->causedBy($admin)
            ->withProperties(['token_id' => $token->id, 'name' => $token->name, 'scopes' => $scopes])
            ->log('Helpdesk connection token issued');

        return successResponse(__('helpdesk.token_created'), [
            ...$this->present($token, $admin),
            'token' => $result->accessToken,
            'base_url' => url('v3'),
        ], 201);
    }

    /**
     * DELETE settings/helpdesk-tokens/{id}.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $token = Token::query()
            ->where('id', $id)
            ->where('name', 'like', HelpdeskScopes::TOKEN_PREFIX.'%')
            ->first();

        if (! $token) {
            return errorResponse(__('helpdesk.token_not_found'), 404);
        }

        $token->revoke();

        activity('helpdesk')
            ->causedBy($request->user())
            ->withProperties(['token_id' => $token->id, 'name' => $token->name])
            ->log('Helpdesk connection token revoked');

        return successResponse(__('helpdesk.token_revoked'));
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Token $token, ?User $owner): array
    {
        return [
            'id' => $token->id,
            'name' => substr((string) $token->name, strlen(HelpdeskScopes::TOKEN_PREFIX)),
            'scopes' => array_values((array) $token->scopes),
            'owner' => $owner ? ['id' => $owner->id, 'name' => trim($owner->first_name.' '.$owner->last_name), 'email' => $owner->email] : null,
            'created_at' => $token->created_at,
            'expires_at' => $token->expires_at,
        ];
    }
}
