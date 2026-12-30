<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;

class TrustProxies extends Middleware
{
    /**
     * Loopback + private ranges: trusted when TRUSTED_PROXIES is unset. Nobody on the
     * internet connects from these, so the forwarded headers can't be faked through them.
     */
    private const array DEFAULT_PROXIES = ['127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16']; // NOSONAR - the standard private network ranges

    /**
     * The headers that should be used to detect proxies. Not X-Forwarded-Host: a proxy that passes a
     * visitor's own header on would let them choose the site our email links (password reset) point to.
     *
     * @var int
     */
    protected $headers =
        Request::HEADER_X_FORWARDED_FOR |
        Request::HEADER_X_FORWARDED_PORT |
        Request::HEADER_X_FORWARDED_PROTO |
        Request::HEADER_X_FORWARDED_AWS_ELB;

    /**
     * From TRUSTED_PROXIES (config/trustedproxy.php): empty = the private ranges, '*' = every
     * upstream, else a comma-separated list, which the parent splits itself.
     *
     * @return array<int, string>|string
     */
    protected function proxies(): array|string
    {
        $configured = trim((string) config('trustedproxy.proxies'));

        return $configured === '' ? self::DEFAULT_PROXIES : $configured;
    }
}
