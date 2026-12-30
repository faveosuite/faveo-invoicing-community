<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Http\Middleware;

use App\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Tests\TestCase;

class TrustProxiesTest extends TestCase
{
    /** The IP the app sees for a request from $peer that says the visitor is 1.2.3.4. */
    private function clientIp(string $peer, ?string $setting): string
    {
        config(['trustedproxy.proxies' => $setting]);
        $request = Request::create('/', server: ['REMOTE_ADDR' => $peer, 'HTTP_X_FORWARDED_FOR' => '1.2.3.4']);

        $ip = '';
        new TrustProxies()->handle($request, function (Request $r) use (&$ip) {
            $ip = (string) $r->ip();

            return response('');
        });
        Request::setTrustedProxies([], 0); // the parent sets this statically: don't leak it into other tests

        return $ip;
    }

    public function test_by_default_only_a_private_network_proxy_is_trusted(): void
    {
        $this->assertSame('1.2.3.4', $this->clientIp('10.0.0.5', null));
        $this->assertSame('1.2.3.4', $this->clientIp('127.0.0.1', ''));
        $this->assertSame('8.8.8.8', $this->clientIp('8.8.8.8', null)); // a public peer can't fake its IP
    }

    public function test_a_forwarded_host_is_never_used(): void
    {
        config(['trustedproxy.proxies' => '*']);
        $request = Request::create('http://billing.test/', server: ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_HOST' => 'evil.test', 'HTTP_X_FORWARDED_PROTO' => 'https']);

        $seen = [];
        new TrustProxies()->handle($request, function (Request $r) use (&$seen) {
            $seen = [$r->getHost(), $r->isSecure()];

            return response('');
        });
        Request::setTrustedProxies([], 0);

        $this->assertSame(['billing.test', true], $seen);
    }

    public function test_star_trusts_any_proxy(): void
    {
        $this->assertSame('1.2.3.4', $this->clientIp('104.16.0.1', '*'));
    }

    public function test_a_list_trusts_only_those_proxies(): void
    {
        $this->assertSame('1.2.3.4', $this->clientIp('203.0.113.5', '10.0.0.0/8, 203.0.113.5'));
        $this->assertSame('203.0.113.6', $this->clientIp('203.0.113.6', '10.0.0.0/8, 203.0.113.5'));
    }
}
