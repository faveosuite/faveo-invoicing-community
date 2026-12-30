<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Policies;

use App\Model\Common\ChatScript;
use App\Policies\Csp\CspPolicy;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Spatie\Csp\Policy;
use Spatie\Csp\Preset;
use Tests\TestCase;

class CspPolicyTest extends TestCase
{
    use DatabaseTransactions;

    public function test_csp_policy_implements_preset(): void
    {
        $this->assertInstanceOf(Preset::class, new CspPolicy);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function test_csp_policy_configure_runs_without_exception_when_not_hot(): void
    {
        Vite::shouldReceive('isRunningHot')->andReturn(false);

        $policy = $this->createMock(Policy::class);
        $policy->method('add')->willReturnSelf();
        $policy->method('setReportUri')->willReturnSelf();

        $preset = new CspPolicy;
        $preset->configure($policy);

        $this->assertTrue(true);
    }

    public function test_csp_policy_allows_github_release_note_images(): void
    {
        Vite::shouldReceive('isRunningHot')->andReturn(false);

        $policy = new Policy;
        new CspPolicy()->configure($policy);

        $header = $policy->getContents();
        $this->assertMatchesRegularExpression('/img-src [^;]*\*\.githubusercontent\.com/', $header);
        $this->assertMatchesRegularExpression('/img-src [^;]*github\.com/', $header);
    }

    public function test_crash_reports_can_reach_the_configured_sentry_host(): void
    {
        Vite::shouldReceive('isRunningHot')->andReturn(false);

        config(['sentry.dsn' => 'https://key@o1.ingest.de.sentry.io/2']);
        $policy = new Policy;
        new CspPolicy()->configure($policy);
        $this->assertMatchesRegularExpression('/connect-src [^;]*\bo1\.ingest\.de\.sentry\.io\b/', $policy->getContents());

        config(['sentry.dsn' => null]);
        $policy = new Policy;
        new CspPolicy()->configure($policy);
        $this->assertStringNotContainsString('sentry', $policy->getContents());
    }

    public function test_domains_of_admin_scripts_are_allowed_on_client_pages_only(): void
    {
        Vite::shouldReceive('isRunningHot')->andReturn(false);
        ChatScript::create(['name' => 'T', 'script' => '<script src="https://static.tool-x.com/a.js"></script>', 'allowed_domains' => ['*.tool-y.io']]);

        $header = function (string $path): string {
            $this->app->instance('request', Request::create($path));
            $policy = new Policy;
            new CspPolicy()->configure($policy);

            return $policy->getContents();
        };

        $client = $header('/login');
        foreach (['script', 'style', 'img', 'font', 'frame', 'media', 'connect'] as $rule) {
            $this->assertMatchesRegularExpression("/{$rule}-src [^;]*static\.tool-x\.com [^;]*\*\.tool-y\.io/", $client);
        }
        $this->assertStringContainsString('wss://*.tool-y.io', $client);
        $this->assertStringNotContainsString('tool-', $header('/admin/settings'));
    }

    public function test_csp_policy_configure_returns_early_when_vite_hot(): void
    {
        Vite::shouldReceive('isRunningHot')->andReturn(true);

        $policy = $this->createMock(Policy::class);
        $policy->expects($this->never())->method('add');

        $preset = new CspPolicy;
        $preset->configure($policy);

        $this->assertTrue(true);
    }
}
