<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Http\Middleware;

use App\Http\Kernel;
use App\Http\Middleware\TrustHosts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Tests\TestCase;

class TrustHostsTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedHosts([]); // static: would leak into the other tests

        parent::tearDown();
    }

    public function test_only_the_sites_own_domains_are_accepted(): void
    {
        config(['app.url' => 'https://billing.example.com/public', 'trustedproxy.hosts' => 'second.test, 10.0.0.5']);

        foreach (['billing.example.com', 'eu.billing.example.com', 'second.test', '10.0.0.5'] as $host) {
            $this->assertTrue($this->accepts($host), $host);
        }
        foreach (['evil.example', 'billing.example.com.evil.example', 'evilbilling.example.com', 'billingxexample.com', 'a.second.test'] as $host) {
            $this->assertFalse($this->accepts($host), $host);
        }
    }

    public function test_an_address_with_www_also_works_without_it(): void
    {
        config(['app.url' => 'https://www.example.com', 'trustedproxy.hosts' => null]);

        $this->assertTrue($this->accepts('www.example.com'));
        $this->assertTrue($this->accepts('example.com'));
        $this->assertFalse($this->accepts('evil.example'));
    }

    public function test_an_address_typed_without_https_is_still_protected(): void
    {
        foreach (['billing.example.com', 'billing.example.com/public', 'billing.example.com:8080'] as $url) {
            config(['app.url' => $url, 'trustedproxy.hosts' => null]);

            $this->assertTrue($this->accepts('billing.example.com'), $url);
            $this->assertFalse($this->accepts('evil.example'), $url);
        }
    }

    public function test_nothing_is_refused_before_the_install_sets_the_address(): void
    {
        foreach (['http://localhost', 'localhost', '', null] as $url) {
            config(['app.url' => $url]);
            $this->assertTrue($this->accepts('new-site.example'));
        }
    }

    public function test_an_unknown_domain_gets_a_400_and_goes_no_further(): void
    {
        config(['app.url' => 'https://billing.example.com']);
        Request::setTrustedHosts(new TrustHosts($this->app)->hosts()); // the framework skips this step in tests
        $run = fn (string $host) => new TrustHosts($this->app)->handle(Request::create('http://'.$host.'/password/email', 'POST'), fn () => response('reached'));

        Log::shouldReceive('warning')->once()->withArgs(fn (string $message, array $context): bool => str_contains($context['reason'], 'evil.example'));
        $this->assertSame(400, $run('evil.example')->getStatusCode());
        $this->assertSame('reached', $run('billing.example.com')->getContent());
    }

    public function test_it_is_switched_on(): void
    {
        $this->assertTrue($this->app->make(Kernel::class)->hasMiddleware(TrustHosts::class));
    }

    private function accepts(string $host): bool
    {
        Request::setTrustedHosts(new TrustHosts($this->app)->hosts());

        try {
            return Request::create('http://'.$host.'/login')->getHost() === $host;
        } catch (SuspiciousOperationException) {
            return false;
        }
    }
}
