<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * One opened form saves once. The page sends its own X-Form-Key; a second click, or a retry after
 * a lost answer, gets the first answer back instead of creating the invoice or payment again.
 * Only a successful save is remembered, so a form refused for a mistake can be corrected and sent again.
 */
class SaveFormOnce
{
    public function handle(Request $request, Closure $next): Response
    {
        $formKey = (string) $request->header('X-Form-Key');
        if (preg_match('/^[A-Za-z0-9-]{16,64}$/', $formKey) !== 1) {
            return $next($request);
        }

        $key = 'form-once:'.hash('sha256', implode('|', [$request->user()?->getAuthIdentifier(), $request->path(), $formKey]));
        $sent = hash('sha256', (string) json_encode($request->all()));

        try {
            return Cache::lock($key.':lock', 120)->block(30, function () use ($key, $sent, $request, $next): Response {
                $saved = Cache::get($key);
                if (is_array($saved)) {
                    // Changed after it was saved: answering "saved" would silently drop the change.
                    return $saved['sent'] === $sent
                        ? response($saved['body'], $saved['status'], ['Content-Type' => 'application/json'])
                        : errorResponse(__('message.form_already_saved'), 409);
                }

                $response = $next($request);
                if ($response->isSuccessful()) {
                    Cache::put($key, ['sent' => $sent, 'status' => $response->getStatusCode(), 'body' => (string) $response->getContent()], now()->addDay());
                }

                return $response;
            });
        } catch (LockTimeoutException) {
            return errorResponse(__('message.form_still_saving'), 409);
        }
    }
}
