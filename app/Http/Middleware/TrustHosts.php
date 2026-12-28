<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustHosts as Middleware;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Override;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;

/**
 * Answers only to the site's own domain. Links are built from the domain a request asks for, so
 * without this anyone could have a password reset email sent with a link to their own site.
 */
class TrustHosts extends Middleware
{
    /**
     * The framework only refuses when something first asks for the domain, and only once: if that
     * error is swallowed, the request goes on with an empty domain. So ask, and refuse, here.
     */
    #[Override]
    public function handle(Request $request, $next)
    {
        return parent::handle($request, function (Request $request) use ($next) {
            try {
                $request->getHost();
            } catch (SuspiciousOperationException $exception) {
                Log::warning('Request refused: not this site\'s domain. If it should work, correct APP_URL or add it to TRUSTED_HOSTS.', ['reason' => $exception->getMessage()]);

                return new Response('Bad Request: unknown domain.', Response::HTTP_BAD_REQUEST, ['Content-Type' => 'text/plain']);
            }

            return $next($request);
        });
    }

    /**
     * APP_URL's domain, its subdomains and its name without www, plus TRUSTED_HOSTS. Before the install APP_URL is still
     * localhost: nothing is refused then, or the installer itself would be.
     *
     * @return array<int, string>
     */
    #[Override]
    public function hosts(): array
    {
        $url = (string) config('app.url');
        // Typed without https://, the domain would be read as a path and nothing would be refused
        $host = parse_url(str_contains($url, '://') ? $url : '//'.$url, PHP_URL_HOST);
        if (! is_string($host) || in_array($host, ['localhost', '127.0.0.1'], strict: true)) {
            return [];
        }

        $extra = array_filter(array_map(trim(...), explode(',', (string) config('trustedproxy.hosts'))));
        if (str_starts_with($host, 'www.')) {
            $extra[] = substr($host, 4);
        }

        return [
            '^(.+\.)?'.preg_quote($host).'$',
            ...array_values(array_map(fn (string $name): string => '^'.preg_quote($name).'$', $extra)),
        ];
    }
}
