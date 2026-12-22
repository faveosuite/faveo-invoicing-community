<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Organization;

use App\Model\Organization\Organization;
use App\Services\Organization\OrganizationMatcher;
use App\User;
use Tests\Concerns\WithInstalledApplication;
use Tests\DBTestCase;

class OrganizationMatcherTest extends DBTestCase
{
    use WithInstalledApplication;

    private OrganizationMatcher $matcher;

    private Organization $acme;

    protected function setUp(): void
    {
        parent::setUp();
        $this->matcher = app(OrganizationMatcher::class);
        $this->acme = Organization::factory()->create(['name' => 'Acme Pvt. Ltd.']);
        $this->acme->domains()->create(['domain' => 'acme.test']);
    }

    public function test_external_ref_wins_over_everything(): void
    {
        $other = Organization::factory()->create(['name' => 'Other']);
        $other->externalRefs()->create(['system' => 'faveo', 'external_id' => '1207']);

        $result = $this->matcher->match(['key' => 'k', 'external_id' => '1207', 'domains' => ['acme.test'], 'name' => 'Acme']);

        $this->assertSame('matched', $result['status']);
        $this->assertSame('external_ref', $result['matched_by']);
        $this->assertSame('exact', $result['confidence']);
        $this->assertSame($other->id, $result['organization']['id']);
        $this->assertSame('k', $result['key']);
    }

    public function test_single_domain_matches_high_and_free_mail_is_ignored(): void
    {
        $result = $this->matcher->match(['external_id' => '1', 'domains' => 'gmail.com, www.ACME.test']);
        $this->assertSame('matched', $result['status']);
        $this->assertSame('domain', $result['matched_by']);
        $this->assertSame('high', $result['confidence']);

        $this->assertSame('none', $this->matcher->match(['domains' => ['gmail.com']])['status']);
    }

    public function test_domains_owned_by_two_organisations_are_ambiguous(): void
    {
        $group = Organization::factory()->create(['name' => 'Acme Group']);
        $group->domains()->create(['domain' => 'acme-group.test']);

        $result = $this->matcher->match(['domains' => ['acme.test', 'acme-group.test']]);

        $this->assertSame('ambiguous', $result['status']);
        $this->assertCount(2, $result['candidates']);
        $this->assertNull($result['organization']);
    }

    public function test_member_emails_are_never_auto_linked(): void
    {
        $jane = User::factory()->create(['email' => 'jane@corp.test']);
        $john = User::factory()->create(['email' => 'john@corp.test']);
        $org = Organization::factory()->create(['name' => 'Corp']);
        $org->members()->attach([$jane->id, $john->id]);

        $result = $this->matcher->match(['member_emails' => ['JANE@corp.test', 'john@corp.test', 'x@corp.test']]);

        $this->assertSame('ambiguous', $result['status']);
        $this->assertSame('members', $result['matched_by']);
        $this->assertSame('medium', $result['confidence']);
        $this->assertSame(2, $result['candidates'][0]['shared_members']);
        $this->assertSame($org->id, $result['candidates'][0]['id']);
    }

    public function test_name_match_is_low_confidence_and_normalised(): void
    {
        $result = $this->matcher->match(['name' => 'ACME Limited']);

        $this->assertSame('ambiguous', $result['status']);
        $this->assertSame('name', $result['matched_by']);
        $this->assertSame('low', $result['confidence']);
        $this->assertSame($this->acme->id, $result['candidates'][0]['id']);

        $this->assertSame('none', $this->matcher->match(['name' => 'Totally Different'])['status']);
    }

    public function test_deleted_organisations_never_match(): void
    {
        $this->acme->delete();

        $this->assertSame('none', $this->matcher->match(['domains' => ['acme.test'], 'name' => 'Acme'])['status']);
    }

    public function test_lookup_by_member_email_then_email_domain(): void
    {
        $jane = User::factory()->create(['email' => 'jane@elsewhere.test']);
        $this->acme->members()->attach($jane->id, ['is_primary' => true]);

        $byMember = $this->matcher->lookup(['email' => 'Jane@elsewhere.test']);
        $this->assertSame('member', $byMember[0]['matched_by']);
        $this->assertSame($this->acme->id, $byMember[0]['organization']['id']);

        $byDomain = $this->matcher->lookup(['email' => 'new.person@acme.test']);
        $this->assertSame('domain', $byDomain[0]['matched_by']);

        $this->assertSame([], $this->matcher->lookup(['email' => 'nobody@gmail.com']));
    }

    public function test_lookup_and_match_endpoints(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $this->getJson('/organizations/lookup?domain=acme.test')->assertOk()
            ->assertJsonPath('data.matches.0.organization.id', $this->acme->id)
            ->assertJsonPath('data.matches.0.confidence', 'high');
        $this->getJson('/organizations/lookup')->assertStatus(412);

        $this->postJson('/organizations/match', ['items' => [
            ['key' => 'a', 'external_id' => '5', 'domains' => ['acme.test']],
            ['key' => 'b', 'name' => 'Nobody Inc'],
        ]])->assertOk()
            ->assertJsonPath('data.results.0.status', 'matched')
            ->assertJsonPath('data.results.0.key', 'a')
            ->assertJsonPath('data.results.1.status', 'none');

        $this->postJson('/organizations/match', ['items' => array_fill(0, 101, ['key' => 'x'])])->assertStatus(412);
    }
}
