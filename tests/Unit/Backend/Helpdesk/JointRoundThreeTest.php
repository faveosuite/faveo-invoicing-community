<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Helpdesk;

use App\Model\Organization\Organization;
use App\Services\Helpdesk\HelpdeskScopes;
use App\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithV3Api;
use Tests\Concerns\WithInstalledApplication;
use Tests\DBTestCase;

/**
 * Faveo Helpdesk joint QA round 3, on the Faveo Invoicing side: matching says when nothing matches
 * because the helpdesk organisation's link was removed here, so the helpdesk tells its agents the link
 * was removed instead of "no organisation found".
 */
class JointRoundThreeTest extends DBTestCase
{
    use InteractsWithV3Api;
    use WithInstalledApplication;

    private string $helpdeskToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registerV3Routes();
        $admin = User::factory()->create(['role' => 'admin', 'first_name' => 'Local', 'last_name' => 'Admin']);
        $this->helpdeskToken = $this->issueToken($admin, [HelpdeskScopes::READ, HelpdeskScopes::ORGANIZATIONS_READ, HelpdeskScopes::ORGANIZATIONS_WRITE],
            HelpdeskScopes::TOKEN_PREFIX.'JR3');
    }

    private function api(string $method, string $uri, array $body = []): TestResponse
    {
        return $this->withHeaders($this->bearer($this->helpdeskToken) + ['Idempotency-Key' => (string) Str::uuid()])->json($method, $uri, $body);
    }

    /** @return array<string, mixed> */
    private function match(string $faveoId): array
    {
        return $this->api('POST', '/v3/organizations/match', ['items' => [['key' => $faveoId, 'external_id' => $faveoId, 'domains' => ['jr3c-solo2.example.test']]]])
            ->assertOk()->json('data.results.0');
    }

    public function test_matching_says_the_link_was_removed_rather_than_never_found(): void
    {
        $solo = Organization::factory()->create(['name' => 'JR3C Solo2 Ltd']);
        $solo->domains()->create(['domain' => 'jr3c-solo2.example.test']);
        $this->assertSame(['matched', null], [$this->match('33')['status'], $this->match('33')['unlinked'] ?? null]);

        $this->api('PUT', "/v3/organizations/{$solo->id}/external-refs/faveo", ['external_id' => '33'])->assertOk();
        $this->api('DELETE', "/v3/organizations/{$solo->id}/external-refs/faveo")->assertOk();

        $this->assertSame(['none', true], [$this->match('33')['status'], $this->match('33')['unlinked']], 'unlinked here: not "nothing found"');
        $this->assertSame(['matched', null], [$this->match('34')['status'], $this->match('34')['unlinked'] ?? null], 'another helpdesk organisation still matches');

        $solo->delete();
        $this->assertFalse($this->api('POST', '/v3/organizations/match', ['items' => [['key' => '35', 'external_id' => '35', 'name' => 'Nobody JR3']]])->json('data.results.0.unlinked'), 'never linked: nothing found');
    }
}
