<?php

declare(strict_types=1);

namespace App\Http\Controllers\Helpdesk;

use App\Http\Controllers\Controller;
use App\Services\Helpdesk\HelpdeskFeatures;
use App\Services\Helpdesk\HelpdeskScopes;
use App\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET helpdesk/ping — "Test connection" for Faveo Helpdesk: who the token belongs to, what it may
 * do and which integration features this Faveo Invoicing release has.
 */
class HelpdeskPingController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware('admin');
    }

    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return response()->json([
            'success' => true,
            'data' => [
                'scopes' => HelpdeskScopes::restrictedScopes($request) ?? ['*'],
                'user' => ['id' => $user->id, 'name' => trim($user->first_name.' '.$user->last_name), 'email' => $user->email],
                'invoicing_version' => (string) config('app.version'),
                'api_version' => HelpdeskFeatures::API_VERSION,
                'features' => HelpdeskFeatures::all(),
            ],
        ]);
    }
}
