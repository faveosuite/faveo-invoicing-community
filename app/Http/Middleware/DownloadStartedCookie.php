<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the download tray know a file has started arriving. The tray loads a download in a
 * hidden frame with ?dl=<id>, so the browser itself saves it; the file's response sets the
 * cookie download_<id> (holding the file's name), which the tray watches for. An error
 * answers in JSON instead and sets no cookie, so the tray shows that message.
 */
class DownloadStartedCookie
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $id = $request->query('dl');

        if (is_string($id) && preg_match('/^[A-Za-z0-9]{8,40}$/', $id) === 1
            && $response->isSuccessful() && ! $response instanceof JsonResponse) {
            $disposition = HeaderUtils::combine(HeaderUtils::split((string) $response->headers->get('Content-Disposition'), ';='));
            $name = is_string($disposition['filename'] ?? null) ? $disposition['filename'] : '';

            $response->headers->setCookie(Cookie::create('download_'.$id, $name, now()->addMinutes(2), '/', null, $request->isSecure(), false, false, Cookie::SAMESITE_LAX)); // NOSONAR - the download tray's script has to read this cookie; it holds only a file name
        }

        return $response;
    }
}
