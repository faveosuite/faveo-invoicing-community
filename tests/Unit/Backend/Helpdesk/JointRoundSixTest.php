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
 * Faveo Helpdesk joint QA round 6, on the Faveo Invoicing side: a helpdesk linking one of its
 * organisations to an organisation already linked to another of them no longer takes the link away
 * silently. With keep_existing the link is refused (409 organization_linked) until the agent confirms
 * the move, and the organisation search says what each organisation is linked to.
 */
class JointRoundSixTest extends DBTestCase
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
            HelpdeskScopes::TOKEN_PREFIX.'JR6');
    }

    private function api(string $method, string $uri, array $body = []): TestResponse
    {
        return $this->withHeaders($this->bearer($this->helpdeskToken) + ['Idempotency-Key' => (string) Str::uuid()])->json($method, $uri, $body);
    }

    public function test_keep_existing_refuses_to_take_the_link_from_another_helpdesk_organisation(): void
    {
        $twin = Organization::factory()->create(['name' => 'JR6 Twin Two Ltd']);
        $this->api('PUT', "/v3/organizations/{$twin->id}/external-refs/faveo", ['external_id' => '41'])->assertOk();

        $this->api('PUT', "/v3/organizations/{$twin->id}/external-refs/faveo", ['external_id' => '40', 'keep_existing' => true])
            ->assertStatus(409)->assertJsonPath('code', 'organization_linked')->assertJsonPath('data.external_id', '41');
        $this->assertSame(['41'], $twin->externalRefs()->pluck('external_id')->all(), 'the first helpdesk organisation keeps its link');

        // the same link again is no conflict
        $this->api('PUT', "/v3/organizations/{$twin->id}/external-refs/faveo", ['external_id' => '41', 'keep_existing' => true])
            ->assertOk()->assertJsonPath('data.changed', false);

        // once the agent confirmed the move (no keep_existing), the link moves and the old pair is remembered as removed
        $this->api('PUT', "/v3/organizations/{$twin->id}/external-refs/faveo", ['external_id' => '40'])->assertOk()->assertJsonPath('data.changed', true);
        $this->assertSame(['40'], $twin->externalRefs()->pluck('external_id')->all());
        $this->assertDatabaseHas('organization_link_dismissals', ['organization_id' => $twin->id, 'system' => 'faveo', 'external_id' => '41']);
    }

    public function test_an_unlinked_organisation_links_with_keep_existing(): void
    {
        $solo = Organization::factory()->create(['name' => 'JR6 Solo Ltd']);

        $this->api('PUT', "/v3/organizations/{$solo->id}/external-refs/faveo", ['external_id' => '42', 'keep_existing' => true])
            ->assertOk()->assertJsonPath('data.external_id', '42');
    }

    public function test_the_organisation_search_says_what_each_organisation_is_linked_to(): void
    {
        $linked = Organization::factory()->create(['name' => 'JR6 Searchable Linked Ltd']);
        $this->api('PUT', "/v3/organizations/{$linked->id}/external-refs/faveo", ['external_id' => '41'])->assertOk();
        $free = Organization::factory()->create(['name' => 'JR6 Searchable Free Ltd']);

        $results = collect($this->api('GET', '/v3/helpdesk/search?types=organization&q='.urlencode('JR6 Searchable'))->assertOk()->json('data.results'))->keyBy('id');

        $this->assertSame([['system' => 'faveo', 'external_id' => '41']], $results[$linked->id]['external_refs']);
        $this->assertSame([], $results[$free->id]['external_refs']);
    }
}
