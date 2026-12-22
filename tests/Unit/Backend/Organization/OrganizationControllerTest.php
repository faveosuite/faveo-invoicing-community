<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Organization;

use App\Events\Organization\OrganizationChanged;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\Payment;
use App\Model\Organization\Organization;
use App\Services\Helpdesk\HelpdeskScopes;
use App\Services\Organization\OrganizationService;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\InteractsWithV3Api;
use Tests\Concerns\WithInstalledApplication;
use Tests\DBTestCase;

class OrganizationControllerTest extends DBTestCase
{
    use InteractsWithV3Api;
    use WithInstalledApplication;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    private function client(string $email): User
    {
        return User::factory()->create(['role' => 'user', 'email' => $email]);
    }

    public function test_admin_creates_an_organisation_with_normalised_domains(): void
    {
        Event::fake([OrganizationChanged::class]);
        $this->actingAs($this->admin);

        $response = $this->postJson('/organizations', [
            'name' => 'Acme Ltd',
            'domains' => ['https://www.Acme.test/about', 'acme-group.test'],
            'notes' => 'Reseller',
        ])->assertCreated();

        $response->assertJsonPath('data.name', 'Acme Ltd')
            ->assertJsonPath('data.slug', 'acme-ltd')
            ->assertJsonPath('data.domains', ['acme-group.test', 'acme.test'])
            ->assertJsonPath('data.source', 'manual')
            ->assertJsonPath('data.members_count', 0);

        Event::assertDispatched(OrganizationChanged::class, fn (OrganizationChanged $e): bool => $e->type === OrganizationChanged::CREATED);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'organization', 'description' => 'Organisation created']);
    }

    public function test_validation_uses_412_and_refuses_free_mail_invalid_and_taken_domains(): void
    {
        $this->actingAs($this->admin);

        $this->postJson('/organizations', ['domains' => ['acme.test']])->assertStatus(412)->assertJsonStructure(['message' => ['name']]);
        $this->postJson('/organizations', ['name' => 'X Co', 'domains' => ['gmail.com']])->assertStatus(412)->assertJsonStructure(['message' => ['domains.0']]);
        $this->postJson('/organizations', ['name' => 'X Co', 'domains' => ['not a domain']])->assertStatus(412);

        $this->postJson('/organizations', ['name' => 'Acme', 'domains' => ['acme.test']])->assertCreated();
        $this->postJson('/organizations', ['name' => 'Other', 'domains' => ['ACME.test']])->assertStatus(412)->assertJsonStructure(['message' => ['domains']]);
    }

    public function test_update_partial_and_domain_released_after_delete(): void
    {
        $this->actingAs($this->admin);
        $id = $this->postJson('/organizations', ['name' => 'Acme', 'domains' => ['acme.test']])->json('data.id');

        $this->patchJson('/organizations/'.$id, ['notes' => 'VIP'])->assertOk()
            ->assertJsonPath('data.notes', 'VIP')->assertJsonPath('data.domains', ['acme.test']);
        $this->patchJson('/organizations/'.$id, ['name' => 'Acme Group', 'domains' => []])->assertOk()
            ->assertJsonPath('data.slug', 'acme-group')->assertJsonPath('data.domains', []);
        $this->patchJson('/organizations/'.$id, ['domains' => ['acme.test']])->assertOk();

        $this->deleteJson('/organizations/'.$id)->assertOk();
        $this->assertSoftDeleted('organizations', ['id' => $id]);
        $this->getJson('/organizations/'.$id)->assertNotFound();

        // The deleted organisation no longer holds its domain.
        $this->postJson('/organizations', ['name' => 'New Acme', 'domains' => ['acme.test']])->assertCreated();
    }

    public function test_list_filters_search_and_sort(): void
    {
        $this->actingAs($this->admin);
        $a = $this->postJson('/organizations', ['name' => 'Alpha Systems', 'domains' => ['alpha.test']])->json('data.id');
        $this->postJson('/organizations', ['name' => 'Beta Labs', 'domains' => ['beta.test']])->assertCreated();
        $this->putJson("/organizations/{$a}/external-refs/faveo", ['external_id' => '1207'])->assertOk();

        $this->getJson('/organizations?search-query=alpha')->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.id', $a);
        $this->getJson('/organizations?domain=www.beta.test')->assertOk()->assertJsonPath('data.data.0.name', 'Beta Labs');
        $this->getJson('/organizations?external_system=faveo&external_id=1207')->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson('/organizations?has_external=1')->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson('/organizations?has_external=0&search-query=a')->assertOk()->assertJsonPath('data.data.0.name', 'Beta Labs');
        $this->getJson('/organizations?sort-field=name&sort-order=desc&limit=1')->assertOk()
            ->assertJsonPath('data.data.0.name', 'Beta Labs')->assertJsonPath('data.per_page', 1);
    }

    public function test_members_add_by_id_and_email_roles_primary_and_removal(): void
    {
        Event::fake([OrganizationChanged::class]);
        $this->actingAs($this->admin);
        $jane = $this->client('jane@acme.test');
        $john = $this->client('john@acme.test');
        $org = Organization::factory()->create(['name' => 'Acme']);
        $other = Organization::factory()->create(['name' => 'Acme Group']);

        $this->postJson("/organizations/{$org->id}/members", ['user_ids' => [$jane->id], 'role' => 'billing_contact'])
            ->assertOk()->assertJsonPath('data.added', [$jane->id]);
        $this->postJson("/organizations/{$org->id}/members", ['emails' => ['JOHN@acme.test']])->assertOk()->assertJsonPath('data.members_count', 2);
        $this->postJson("/organizations/{$org->id}/members", ['emails' => ['nobody@acme.test']])->assertStatus(412);
        // A malformed address is named in the message, not as the array key "emails.2".
        $invalid = $this->postJson("/organizations/{$org->id}/members", ['emails' => ['john@acme.test', 'nobody@acme.test', 'not-an-email']])->assertStatus(412);
        // Every refusal says that nobody was added, so staff know the valid addresses did not go in either.
        $this->assertContains('"not-an-email" is not a valid e-mail address. Correct it and try again. Nobody was added.', array_values((array) $invalid->json('message')));
        $this->postJson("/organizations/{$org->id}/members", ['emails' => ['nobody@acme.test']])
            ->assertStatus(412)->assertJsonPath('message.emails', 'No client with these e-mails: nobody@acme.test. Remove them and try again. Nobody was added.');
        $this->assertStringNotContainsString('emails.2 must', (string) $invalid->getContent());
        // A staff account is named, against the box it was typed into, so staff know which entry to remove.
        $this->admin->forceFill(['email' => 'staff@acme.test'])->save();
        $this->postJson("/organizations/{$org->id}/members", ['user_ids' => [$jane->id], 'emails' => ['john@acme.test', 'Staff@acme.test']])
            ->assertStatus(412)->assertJsonPath('message.emails', 'Only clients can be organisation members. Remove these staff accounts and try again: staff@acme.test. Nobody was added.');
        $this->postJson("/organizations/{$org->id}/members", ['user_ids' => [$this->admin->id]])
            ->assertStatus(412)->assertJsonPath('message.user_ids', 'Only clients can be organisation members. Remove these staff accounts and try again: staff@acme.test. Nobody was added.');
        $this->postJson("/organizations/{$org->id}/members", ['user_ids' => [$jane->id, 987654]])
            ->assertStatus(412)->assertJsonPath('message.user_ids', 'No client with these ids: 987654. Nobody was added.');

        // A client may belong to several organisations; the first one is primary.
        $this->postJson("/organizations/{$other->id}/members", ['user_ids' => [$jane->id]])->assertOk();
        $this->assertTrue((bool) DB::table('organization_user')->where(['organization_id' => $org->id, 'user_id' => $jane->id])->value('is_primary'));
        $this->assertFalse((bool) DB::table('organization_user')->where(['organization_id' => $other->id, 'user_id' => $jane->id])->value('is_primary'));

        $this->patchJson("/organizations/{$other->id}/members/{$jane->id}", ['is_primary' => true, 'role' => 'owner'])
            ->assertOk()->assertJsonPath('data.is_primary', true)->assertJsonPath('data.role', 'owner');
        $this->assertSame(1, DB::table('organization_user')->where('user_id', $jane->id)->where('is_primary', true)->count());

        $this->getJson("/organizations/{$org->id}/members")->assertOk()->assertJsonPath('data.total', 2)
            ->assertJsonFragment(['email' => 'jane@acme.test', 'role' => 'billing_contact']);
        $this->getJson("/users/{$jane->id}/organizations")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $other->id);

        $this->deleteJson("/organizations/{$org->id}/members/{$john->id}")->assertOk();
        $this->deleteJson("/organizations/{$org->id}/members/{$john->id}")->assertNotFound();

        // A list endpoint keeps its type when empty: data is [] (not {}).
        $this->assertSame('[]', json_encode($this->getJson("/users/{$john->id}/organizations")->assertOk()->json('data')));
        $this->assertStringContainsString('"data":[]', (string) $this->getJson("/users/{$john->id}/organizations")->getContent());
        // A response without data still sends an object.
        $this->assertStringContainsString('"data":{}', (string) $this->deleteJson("/organizations/{$other->id}/members/{$jane->id}")->assertOk()->getContent());

        Event::assertDispatched(OrganizationChanged::class, fn (OrganizationChanged $e): bool => $e->type === OrganizationChanged::MEMBER_ADDED && $e->member['email'] === 'jane@acme.test');
        Event::assertDispatched(OrganizationChanged::class, fn (OrganizationChanged $e): bool => $e->type === OrganizationChanged::MEMBER_REMOVED && $e->member['user_id'] === $john->id);
    }

    public function test_external_refs_link_conflict_and_unlink(): void
    {
        $this->actingAs($this->admin);
        $a = Organization::factory()->create();
        $b = Organization::factory()->create();

        $this->putJson("/organizations/{$a->id}/external-refs/faveo", ['external_id' => '1207', 'external_url' => 'https://helpdesk.example.test/organizations/1207'])
            ->assertOk()->assertJsonPath('data.linked_by', 'admin:'.$this->admin->id);
        $this->putJson("/organizations/{$b->id}/external-refs/faveo", ['external_id' => '1207'])
            ->assertStatus(409)->assertJsonPath('code', 'external_ref_taken')->assertJsonPath('data.organization_id', $a->id);
        // Re-linking the same organisation to another id moves its link.
        $this->putJson("/organizations/{$a->id}/external-refs/faveo", ['external_id' => '1300'])->assertOk();
        $this->assertDatabaseCount('organization_external_refs', 1);

        $this->getJson("/organizations/{$a->id}")->assertJsonPath('data.external_refs.0.external_id', '1300');
        $this->deleteJson("/organizations/{$a->id}/external-refs/faveo")->assertOk();
        $this->deleteJson("/organizations/{$a->id}/external-refs/faveo")->assertNotFound();
    }

    public function test_deleting_an_organisation_releases_its_external_links(): void
    {
        $this->actingAs($this->admin);
        $gone = Organization::factory()->create();
        $other = Organization::factory()->create();
        $this->putJson("/organizations/{$gone->id}/external-refs/faveo", ['external_id' => 'acme-ref-1'])->assertOk();
        Event::fake([OrganizationChanged::class]);

        $this->deleteJson("/organizations/{$gone->id}")->assertOk();

        // The organization.deleted webhook still names the link the organisation had.
        Event::assertDispatched(OrganizationChanged::class, fn (OrganizationChanged $e): bool => $e->type === OrganizationChanged::DELETED
            && (array) \App\Services\Organization\OrganizationPresenter::externalRefMap($e->organization) === ['faveo' => 'acme-ref-1']);
        $this->assertDatabaseMissing('organization_external_refs', ['organization_id' => $gone->id]);
        $this->putJson("/organizations/{$other->id}/external-refs/faveo", ['external_id' => 'acme-ref-1'])->assertOk();
        $this->postJson('/organizations/match', ['items' => [['external_id' => 'acme-ref-1']]])->assertOk()
            ->assertJsonPath('data.results.0.status', 'matched')->assertJsonPath('data.results.0.organization.id', $other->id);

        // A link a deleted organisation still holds (from before links were released) is freed too.
        $older = Organization::factory()->create();
        $older->externalRefs()->create(['system' => 'faveo', 'external_id' => 'acme-ref-2']);
        $older->delete();
        $this->putJson("/organizations/{$other->id}/external-refs/jira", ['external_id' => 'acme-ref-2'])->assertOk();
        $this->putJson("/organizations/{$other->id}/external-refs/faveo", ['external_id' => 'acme-ref-2'])->assertOk();
        $this->assertDatabaseMissing('organization_external_refs', ['organization_id' => $older->id]);
    }

    public function test_spellings_of_the_helpdesk_system_are_one_system(): void
    {
        $this->actingAs($this->admin);
        $a = Organization::factory()->create();
        $b = Organization::factory()->create();
        $this->putJson("/organizations/{$a->id}/external-refs/faveo_helpdesk", ['external_id' => '42'])->assertOk()->assertJsonPath('data.system', 'faveo');

        // One Helpdesk organisation, one organisation here, whichever spelling is used.
        foreach (['faveo', 'faveo-helpdesk', 'FAVEO_HELPDESK'] as $system) {
            $this->putJson("/organizations/{$b->id}/external-refs/{$system}", ['external_id' => '42'])
                ->assertStatus(409)->assertJsonPath('code', 'external_ref_taken')->assertJsonPath('data.organization_id', $a->id);
        }
        $this->getJson('/organizations?external_system=faveo-helpdesk&external_id=42')->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.id', $a->id);

        // And one Helpdesk link per organisation: a second spelling moves the link, it does not add one.
        $this->putJson("/organizations/{$b->id}/external-refs/faveo", ['external_id' => '900'])->assertOk();
        $this->putJson("/organizations/{$b->id}/external-refs/faveo_helpdesk", ['external_id' => '901'])->assertOk();
        $this->getJson("/organizations/{$b->id}")->assertOk()
            ->assertJsonCount(1, 'data.external_refs')
            ->assertJsonPath('data.external_refs.0.system', 'faveo')
            ->assertJsonPath('data.external_refs.0.external_id', '901');
        $this->deleteJson("/organizations/{$b->id}/external-refs/faveo-helpdesk")->assertOk();
        $this->assertDatabaseMissing('organization_external_refs', ['organization_id' => $b->id]);
    }

    public function test_sending_the_same_link_again_changes_nothing(): void
    {
        $this->actingAs($this->admin);
        $org = Organization::factory()->create();
        $body = ['external_id' => '778', 'external_url' => 'https://helpdesk.example.test/organizations/778'];
        Event::fake([OrganizationChanged::class]);

        $this->putJson("/organizations/{$org->id}/external-refs/faveo", $body)->assertOk();
        $this->putJson("/organizations/{$org->id}/external-refs/faveo", $body)->assertOk()->assertJsonPath('data.external_id', '778');
        $this->putJson("/organizations/{$org->id}/external-refs/faveo_helpdesk", $body)->assertOk();

        Event::assertDispatchedTimes(OrganizationChanged::class, 1);
        $linked = fn (): int => DB::table('activity_log')->where('subject_id', $org->id)->where('description', 'Organisation linked to faveo')->count();
        $this->assertSame(1, $linked());

        // A real change (another URL) is still recorded and announced.
        $this->putJson("/organizations/{$org->id}/external-refs/faveo", ['external_id' => '778', 'external_url' => 'https://helpdesk.example.test/o/778'])->assertOk();
        Event::assertDispatchedTimes(OrganizationChanged::class, 2);
        $this->assertSame(2, $linked());
    }

    public function test_the_link_repair_migration_releases_deleted_links_and_merges_spellings(): void
    {
        $now = now();
        $gone = Organization::factory()->create();
        $first = Organization::factory()->create();
        $later = Organization::factory()->create();
        $both = Organization::factory()->create();
        $row = fn (Organization $o, string $system, string $id, int $minutes): array => ['organization_id' => $o->id, 'system' => $system, 'external_id' => $id, 'created_at' => $now->copy()->addMinutes($minutes), 'updated_at' => $now->copy()->addMinutes($minutes)];
        DB::table('organization_external_refs')->insert([
            $row($gone, 'faveo', 'gone-1', 0),
            $row($first, 'faveo_helpdesk', '42', 1),
            $row($later, 'faveo', '42', 2),
            $row($later, 'faveo-helpdesk', '43', 3),
            $row($both, 'faveo', '900', 4),
            $row($both, 'faveo_helpdesk', '901', 5),
            $row($both, 'jira', 'ACME-1', 6),
        ]);
        $gone->delete();

        (require base_path('database/migrations/2026_12_14_000001_normalise_organization_external_refs.php'))->up();

        $links = DB::table('organization_external_refs')->orderBy('organization_id')->orderBy('system')->get(['organization_id', 'system', 'external_id'])
            ->map(fn ($r): string => $r->organization_id.':'.$r->system.':'.$r->external_id)->all();
        // The link made first wins: #42 stays with $first, $later keeps its own #43, $both keeps #900.
        $this->assertSame([
            $first->id.':faveo:42',
            $later->id.':faveo:43',
            $both->id.':faveo:900',
            $both->id.':jira:ACME-1',
        ], $links);
    }

    public function test_an_external_id_padded_with_whitespace_is_the_same_id(): void
    {
        $this->registerV3Routes();
        $this->actingAs($this->admin);
        $a = Organization::factory()->create(['name' => 'Acme Ltd']);
        $b = Organization::factory()->create(['name' => 'Acme Group']);

        $this->putJson("/organizations/{$a->id}/external-refs/faveo", ['external_id' => '8801'])->assertOk();
        // Leading tab, leading space, line break, no-break space: all still Helpdesk #8801.
        foreach (["\t8801", ' 8801', "8801\n", "\u{00A0}8801"] as $padded) {
            $this->putJson("/organizations/{$b->id}/external-refs/faveo", ['external_id' => $padded])
                ->assertStatus(409)->assertJsonPath('code', 'external_ref_taken')->assertJsonPath('data.organization_id', $a->id);
        }
        $this->postJson('/organizations', ['name' => 'Acme Copy', 'external_refs' => ['faveo' => "\t8801"]])->assertStatus(409);
        $this->assertDatabaseCount('organization_external_refs', 1);

        // A padded id is stored trimmed, and lookups trim what they are given.
        $this->putJson("/organizations/{$b->id}/external-refs/faveo", ['external_id' => " 9902\t"])->assertOk()->assertJsonPath('data.external_id', '9902');
        $this->assertDatabaseHas('organization_external_refs', ['organization_id' => $b->id, 'external_id' => '9902']);
        $this->getJson('/organizations/lookup?external_id='.rawurlencode(' 9902'))->assertOk()->assertJsonPath('data.matches.0.organization.id', $b->id);
        $this->getJson('/organizations?external_id='.rawurlencode("9902\t"))->assertOk()->assertJsonPath('data.data.0.id', $b->id);
        $read = $this->issueToken($this->admin, [HelpdeskScopes::READ], HelpdeskScopes::TOKEN_PREFIX.'R');
        $this->withHeaders($this->bearer($read))->getJson('/v3/helpdesk/organization-context?external_id='.rawurlencode(' 8801'))
            ->assertOk()->assertJsonPath('data.organization.id', $a->id);
        $this->actingAs($this->admin);

        // Only whitespace is no id at all.
        $this->putJson("/organizations/{$b->id}/external-refs/faveo", ['external_id' => "\u{00A0}"])->assertStatus(412);
        $this->assertDatabaseHas('organization_external_refs', ['organization_id' => $b->id, 'external_id' => '9902']);
    }

    public function test_creating_with_an_external_ref_linked_elsewhere_is_409_and_creates_nothing(): void
    {
        $this->registerV3Routes();
        $owner = Organization::factory()->create(['name' => 'Acme Ltd']);
        app(OrganizationService::class)->setExternalRef($owner, 'faveo', ['external_id' => '1207'], 'admin:1');
        $write = $this->issueToken($this->admin, [HelpdeskScopes::ORGANIZATIONS_WRITE], HelpdeskScopes::TOKEN_PREFIX.'W');

        $this->withHeaders($this->bearer($write))->postJson('/v3/organizations', ['name' => 'Acme Copy', 'external_refs' => ['faveo' => '1207']])
            ->assertStatus(409)->assertJsonPath('success', false)->assertJsonPath('code', 'external_ref_taken')->assertJsonPath('data.organization_id', $owner->id);
        $this->actingAs($this->admin)->postJson('/organizations', ['name' => 'Acme Copy', 'external_refs' => ['FAVEO' => '1207']])
            ->assertStatus(409)->assertJsonPath('code', 'external_ref_taken');

        // The transaction rolled back: no organisation (not even a soft-deleted one) and no extra link.
        $this->assertSame(0, Organization::withTrashed()->where('name', 'Acme Copy')->count());
        $this->assertDatabaseCount('organization_external_refs', 1);
    }

    public function test_an_unknown_record_404_carries_the_not_found_code(): void
    {
        $this->registerV3Routes();
        $read = $this->issueToken($this->admin, [HelpdeskScopes::ORGANIZATIONS_READ], HelpdeskScopes::TOKEN_PREFIX.'R');

        $this->withHeaders($this->bearer($read))->getJson('/v3/organizations/987654')
            ->assertNotFound()->assertJsonPath('success', false)->assertJsonPath('code', 'not_found')->assertJsonPath('message', __('message.record_not_found'));
        $this->actingAs($this->admin)->getJson('/organizations/987654/summary')->assertNotFound()->assertJsonPath('code', 'not_found');
    }

    public function test_external_refs_are_not_changed_through_patch(): void
    {
        $this->actingAs($this->admin);
        $org = Organization::factory()->create();

        $this->patchJson("/organizations/{$org->id}", ['external_refs' => ['faveo' => '1']])
            ->assertStatus(412)->assertJsonStructure(['message' => ['external_refs']]);
        $this->assertDatabaseCount('organization_external_refs', 0);
    }

    public function test_the_primary_flag_moves_on_when_the_primary_organisation_is_deleted_or_left(): void
    {
        $this->actingAs($this->admin);
        $jane = $this->client('jane@primary.test');
        [$first, $second, $third] = [Organization::factory()->create(['name' => 'B First']), Organization::factory()->create(['name' => 'C Second']), Organization::factory()->create(['name' => 'A Third'])];
        foreach ([$first, $second, $third] as $org) {
            $this->postJson("/organizations/{$org->id}/members", ['user_ids' => [$jane->id]])->assertOk();
        }
        $primaryOf = fn (): array => DB::table('organization_user')->where('user_id', $jane->id)->where('is_primary', true)->pluck('organization_id')->map(fn ($id): int => (int) $id)->all();
        $this->assertSame([$first->id], $primaryOf());

        // Deleting the primary organisation hands the flag to the organisation joined next.
        $this->deleteJson("/organizations/{$first->id}")->assertOk();
        $this->assertSame([$second->id], $primaryOf());
        $this->getJson("/users/{$jane->id}/organizations")->assertOk()
            ->assertJsonPath('data.0.id', $second->id)->assertJsonPath('data.0.is_primary', true)->assertJsonPath('data.1.is_primary', false);

        // Leaving it does the same.
        $this->deleteJson("/organizations/{$second->id}/members/{$jane->id}")->assertOk();
        $this->assertSame([$third->id], $primaryOf());

        // A later organisation does not take the flag from a live primary one.
        $fourth = Organization::factory()->create();
        $this->postJson("/organizations/{$fourth->id}/members", ['user_ids' => [$jane->id]])->assertOk();
        $this->assertSame([$third->id], $primaryOf());

        // Leaving the last organisation leaves no flag behind.
        $this->deleteJson("/organizations/{$third->id}/members/{$jane->id}")->assertOk();
        $this->deleteJson("/organizations/{$fourth->id}/members/{$jane->id}")->assertOk();
        $this->assertSame([], $primaryOf());
    }

    public function test_a_client_whose_primary_flag_sits_on_a_deleted_organisation_gets_a_live_one(): void
    {
        $this->actingAs($this->admin);
        $jane = $this->client('jane@stale-primary.test');
        // State left by the old behaviour: the flag on a deleted organisation, a live one without it.
        $gone = Organization::factory()->create();
        $gone->members()->attach($jane->id, ['role' => 'member', 'is_primary' => true]);
        $gone->delete();
        $live = Organization::factory()->create();
        $live->members()->attach($jane->id, ['role' => 'member', 'is_primary' => false]);

        $new = Organization::factory()->create();
        $this->postJson("/organizations/{$new->id}/members", ['user_ids' => [$jane->id]])->assertOk()->assertJsonPath('data.added', [$jane->id]);

        $flags = DB::table('organization_user')->where('user_id', $jane->id)->pluck('is_primary', 'organization_id')->map(fn ($v): bool => (bool) $v)->all();
        $this->assertSame([$gone->id => false, $live->id => true, $new->id => false], $flags);
    }

    public function test_the_repair_migration_gives_clients_without_a_live_primary_one(): void
    {
        $jane = $this->client('jane@repair.test');
        $john = $this->client('john@repair.test');
        $gone = Organization::factory()->create();
        $gone->members()->attach([$jane->id => ['role' => 'member', 'is_primary' => true]]);
        $gone->delete();
        $a = Organization::factory()->create();
        $b = Organization::factory()->create();
        $a->members()->attach([$jane->id => ['role' => 'member', 'is_primary' => false], $john->id => ['role' => 'member', 'is_primary' => false]]);
        $b->members()->attach([$jane->id => ['role' => 'member', 'is_primary' => false], $john->id => ['role' => 'member', 'is_primary' => true]]);

        (require base_path('database/migrations/2026_12_10_000006_settle_primary_organizations.php'))->up();

        $primary = fn (User $u): array => DB::table('organization_user')->where('user_id', $u->id)->where('is_primary', true)->pluck('organization_id')->map(fn ($id): int => (int) $id)->all();
        $this->assertSame([$a->id], $primary($jane));
        // A client who has a live primary organisation keeps it.
        $this->assertSame([$b->id], $primary($john));
    }

    public function test_adding_an_existing_member_never_changes_their_role(): void
    {
        $this->actingAs($this->admin);
        $jane = $this->client('jane.doe@role-keep.test');
        $jane->forceFill(['first_name' => 'Jane', 'last_name' => 'Doe'])->save();
        $john = $this->client('john.doe@role-keep.test');
        $org = Organization::factory()->create(['name' => 'Acme Role']);
        $role = fn (User $u): string => (string) DB::table('organization_user')->where(['organization_id' => $org->id, 'user_id' => $u->id])->value('role');
        $this->postJson("/organizations/{$org->id}/members", ['user_ids' => [$jane->id], 'role' => 'billing_contact'])->assertOk();
        $this->assertSame('billing_contact', $role($jane));

        // The client profile's "Add to organisation" sends no role, the Members tab's form sends its
        // default "member", the API may send any role: an existing member is left as they are, and
        // the message says nothing changed.
        Event::fake([OrganizationChanged::class]);
        foreach ([[], ['role' => 'member'], ['role' => 'owner']] as $extra) {
            $this->postJson("/organizations/{$org->id}/members", ['emails' => ['JANE.DOE@role-keep.test'], ...$extra])->assertOk()
                ->assertJsonPath('data.added', [])->assertJsonPath('data.already_members', [$jane->id])
                ->assertJsonPath('message', __('organizations.already_members'));
            $this->assertSame('billing_contact', $role($jane));
        }
        Event::assertNotDispatched(OrganizationChanged::class);

        // A mixed list adds the new client with the chosen role and says the others kept theirs.
        $this->postJson("/organizations/{$org->id}/members", ['user_ids' => [$jane->id, $john->id], 'role' => 'technical_contact'])->assertOk()
            ->assertJsonPath('data.added', [$john->id])->assertJsonPath('data.already_members', [$jane->id])
            ->assertJsonPath('message', __('organizations.members_added_some_already'));
        $this->assertSame('billing_contact', $role($jane));
        $this->assertSame('technical_contact', $role($john));

        $summaries = collect($this->getJson("/organizations/{$org->id}/activity")->assertOk()->json('data.data'))->pluck('summary')->implode("\n");
        $this->assertStringNotContainsString('Member updated', $summaries);

        // A role is changed in the member list (PATCH), and that is recorded.
        $this->patchJson("/organizations/{$org->id}/members/{$jane->id}", ['role' => 'owner'])->assertOk();
        $this->assertSame('owner', $role($jane));
        $summaries = collect($this->getJson("/organizations/{$org->id}/activity")->assertOk()->json('data.data'))->pluck('summary')->all();
        $this->assertContains('Member updated: Jane Doe <jane.doe@role-keep.test> (role: Billing contact → Owner)', $summaries);
    }

    public function test_an_empty_role_or_flag_is_never_saved_for_a_member(): void
    {
        $this->registerV3Routes();
        $write = $this->bearer($this->issueToken($this->admin, [HelpdeskScopes::ORGANIZATIONS_WRITE], HelpdeskScopes::TOKEN_PREFIX.'W'));
        $jane = $this->client('jane@empty-role.test');
        $john = $this->client('john@empty-role.test');
        $org = Organization::factory()->create(['name' => 'Acme Empty Role']);
        $pivot = fn (User $u): ?object => DB::table('organization_user')->where(['organization_id' => $org->id, 'user_id' => $u->id])->first(['role', 'is_primary']);

        // Adding with "role": "" is the same as sending no role: new members join as "member".
        $this->withHeaders($write)->postJson("/v3/organizations/{$org->id}/members", ['emails' => ['jane@empty-role.test'], 'role' => ''])
            ->assertOk()->assertJsonPath('data.added', [$jane->id]);
        $this->assertSame('member', $pivot($jane)?->role);

        // ...and existing members keep the role they have.
        $this->withHeaders($write)->patchJson("/v3/organizations/{$org->id}/members/{$jane->id}", ['role' => 'owner'])->assertOk();
        $this->withHeaders($write)->postJson("/v3/organizations/{$org->id}/members", ['user_ids' => [$jane->id], 'role' => ''])->assertOk();
        $this->assertSame('owner', $pivot($jane)?->role);

        // Changing a member to an empty role, or the primary flag to "", is refused and changes nothing.
        $this->withHeaders($write)->patchJson("/v3/organizations/{$org->id}/members/{$jane->id}", ['role' => ''])
            ->assertStatus(412)->assertJsonStructure(['message' => ['role']]);
        $this->withHeaders($write)->patchJson("/v3/organizations/{$org->id}/members/{$jane->id}", ['is_primary' => ''])
            ->assertStatus(412)->assertJsonStructure(['message' => ['is_primary']]);
        $this->assertSame('owner', $pivot($jane)?->role);
        $this->assertSame(1, (int) $pivot($jane)?->is_primary);

        // The same refusal on the admin screen's session routes.
        $this->actingAs($this->admin);
        $this->patchJson("/organizations/{$org->id}/members/{$jane->id}", ['role' => ''])->assertStatus(412);
        $this->assertSame('owner', $pivot($jane)?->role);
        $this->assertNull($pivot($john));
    }

    public function test_the_service_refuses_a_role_outside_the_list(): void
    {
        $service = app(OrganizationService::class);
        $jane = $this->client('jane@service-role.test');
        $org = Organization::factory()->create(['name' => 'Acme Service Role']);

        foreach (['', 'admin'] as $role) {
            try {
                $service->addMembers($org, [$jane->id], $role, $this->admin);
                $this->fail("addMembers accepted role '{$role}'");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('role', $e->errors());
            }
        }
        $this->assertSame([], $org->members()->pluck('users.id')->all());

        $service->addMembers($org, [$jane->id], null, $this->admin);
        $member = $org->members()->where('users.id', $jane->id)->firstOrFail();
        foreach (['', null, 'admin'] as $role) {
            try {
                $service->updateMember($org, $member, ['role' => $role], $this->admin);
                $this->fail('updateMember accepted role '.var_export($role, true));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('role', $e->errors());
            }
        }
        $this->assertSame('member', (string) DB::table('organization_user')->where(['organization_id' => $org->id, 'user_id' => $jane->id])->value('role'));
    }

    public function test_empty_strings_on_organisation_writes_are_refused_not_saved_or_crashing(): void
    {
        $this->actingAs($this->admin);
        $org = Organization::factory()->create(['name' => 'Acme Blank']);

        $this->patchJson("/organizations/{$org->id}", ['name' => ''])->assertStatus(412)->assertJsonStructure(['message' => ['name']]);
        $this->patchJson("/organizations/{$org->id}", ['domains' => ''])->assertStatus(412)->assertJsonStructure(['message' => ['domains']]);
        $this->postJson('/organizations', ['name' => 'Acme Blank Refs', 'external_refs' => ''])->assertStatus(412)->assertJsonStructure(['message' => ['external_refs']]);
        $this->assertSame('Acme Blank', $org->fresh()?->name);

        // An empty optional field clears it.
        $org->forceFill(['notes' => 'Old note'])->save();
        $this->patchJson("/organizations/{$org->id}", ['notes' => ''])->assertOk();
        $this->assertNull($org->fresh()?->notes);
    }

    public function test_bulk_delete_says_how_many_were_deleted(): void
    {
        $this->actingAs($this->admin);
        $one = Organization::factory()->create(['name' => 'Acme Bulk One']);
        $two = Organization::factory()->create(['name' => 'Acme Bulk Two']);
        $three = Organization::factory()->create(['name' => 'Acme Bulk Three']);

        $this->deleteJson('/organizations', ['ids' => [$one->id, $two->id]])->assertOk()
            ->assertJsonPath('data.deleted', 2)->assertJsonPath('message', '2 organisations deleted.');
        $this->deleteJson('/organizations', ['ids' => [$three->id]])->assertOk()
            ->assertJsonPath('data.deleted', 1)->assertJsonPath('message', 'Organisation deleted.');
    }

    public function test_rollups_sum_across_members_and_currencies(): void
    {
        $this->actingAs($this->admin);
        $jane = $this->client('jane@acme.test');
        $john = $this->client('john@acme.test');
        $outsider = $this->client('x@else.test');
        $org = Organization::factory()->create();
        $org->members()->attach([$jane->id => ['role' => 'member'], $john->id => ['role' => 'member']]);

        $paidInvoice = Invoice::factory()->create(['user_id' => $jane->id, 'grand_total' => '100.00', 'currency' => 'USD', 'status' => 'success']);
        Invoice::factory()->create(['user_id' => $john->id, 'grand_total' => '50.00', 'currency' => 'USD', 'status' => 'pending']);
        Invoice::factory()->create(['user_id' => $john->id, 'grand_total' => '1000.00', 'currency' => 'INR', 'status' => 'pending']);
        Invoice::factory()->create(['user_id' => $outsider->id, 'grand_total' => '999.00', 'currency' => 'USD']);
        $payment = Payment::factory()->create(['user_id' => $jane->id, 'amount' => '100.00', 'payment_status' => 'success', 'currency' => 'USD']);
        DB::table('payment_invoice')->insert(['payment_id' => $payment->id, 'invoice_id' => $paidInvoice->id, 'amount' => '100.00', 'created_at' => now(), 'updated_at' => now()]);
        Order::factory()->create(['client' => $jane->id]);

        $summary = $this->getJson("/organizations/{$org->id}/summary")->assertOk();
        $summary->assertJsonPath('data.members_count', 2)
            ->assertJsonPath('data.invoice_count', 3)
            ->assertJsonPath('data.order_count', 1)
            ->assertJsonPath('data.overdue_invoice_count', 2);
        $usd = collect($summary->json('data.currencies'))->firstWhere('currency', 'USD');
        $this->assertSame(['currency' => 'USD', 'invoice_total' => '150.00', 'amount_paid' => '100.00', 'payments_received' => '100.00', 'balance' => '50.00'], $usd);

        $this->getJson("/organizations/{$org->id}/invoices")->assertOk()->assertJsonPath('data.total', 3)
            ->assertJsonStructure(['data' => ['data' => [['id', 'number', 'status', 'grand_total', 'paid', 'balance', 'currency', 'client' => ['id', 'email']]]]]);
        $this->getJson("/organizations/{$org->id}/payments")->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.invoices.0.id', $paidInvoice->id);
        $orders = $this->getJson("/organizations/{$org->id}/orders")->assertOk()->assertJsonPath('data.total', 1);
        $this->assertArrayNotHasKey('serial_key', $orders->json('data.data.0'));
        $this->assertStringStartsWith('XXXX-XXXX-XXXX-', (string) $orders->json('data.data.0.licence_code_masked'));
    }

    public function test_invoices_marked_paid_without_allocations_owe_nothing(): void
    {
        $this->actingAs($this->admin);
        $jane = $this->client('jane@acme.test');
        $org = Organization::factory()->create();
        $org->members()->attach([$jane->id => ['role' => 'member']]);

        // Marked paid with no payment_invoice rows (older invoices, or paid outside the allocation flow).
        $settled = Invoice::factory()->create(['user_id' => $jane->id, 'grand_total' => '236.00', 'currency' => 'USD', 'status' => 'success', 'date' => now()->subDays(2)]);
        // Partly allocated and still open.
        $open = Invoice::factory()->create(['user_id' => $jane->id, 'grand_total' => '100.00', 'currency' => 'USD', 'status' => 'partially paid', 'date' => now()->subDay()]);
        // Overpaid: its extra does not reduce what the open invoice owes.
        $overpaid = Invoice::factory()->create(['user_id' => $jane->id, 'grand_total' => '10.00', 'currency' => 'USD', 'status' => 'success', 'date' => now()]);
        $payment = Payment::factory()->create(['user_id' => $jane->id, 'amount' => '55.00', 'payment_status' => 'success', 'currency' => 'USD']);
        DB::table('payment_invoice')->insert([
            ['payment_id' => $payment->id, 'invoice_id' => $open->id, 'amount' => '40.00', 'created_at' => now(), 'updated_at' => now()],
            ['payment_id' => $payment->id, 'invoice_id' => $overpaid->id, 'amount' => '15.00', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $usd = collect($this->getJson("/organizations/{$org->id}/summary")->assertOk()->json('data.currencies'))->firstWhere('currency', 'USD');
        // Settled (amount_paid) counts the invoice marked paid in full; payments_received only what
        // was actually paid (40 + 15), as the client's profile shows it.
        $this->assertSame(['currency' => 'USD', 'invoice_total' => '346.00', 'amount_paid' => '291.00', 'payments_received' => '55.00', 'balance' => '60.00'], $usd);

        $rows = collect($this->getJson("/organizations/{$org->id}/invoices")->assertOk()->json('data.data'))->keyBy('id');
        $this->assertSame(['success', '236.00', '0.00'], [$rows[$settled->id]['status'], $rows[$settled->id]['paid'], $rows[$settled->id]['balance']]);
        $this->assertSame(['partially paid', '40.00', '60.00'], [$rows[$open->id]['status'], $rows[$open->id]['paid'], $rows[$open->id]['balance']]);
        $this->assertSame(['15.00', '0.00'], [$rows[$overpaid->id]['paid'], $rows[$overpaid->id]['balance']]);
    }

    public function test_activity_trail(): void
    {
        $this->actingAs($this->admin);
        $id = $this->postJson('/organizations', ['name' => 'Acme'])->json('data.id');
        $this->patchJson('/organizations/'.$id, ['notes' => 'x']);

        $this->getJson("/organizations/{$id}/activity")->assertOk()->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.data.0.description', 'Organisation updated');
    }

    public function test_member_update_says_what_changed_for_the_member_not_organisation_updated(): void
    {
        $this->actingAs($this->admin);
        $jane = $this->client('jane.doe@acme-member-msg.test');
        $jane->forceFill(['first_name' => 'Jane', 'last_name' => 'Doe'])->save();
        $id = $this->postJson('/organizations', ['name' => 'Acme Ltd'])->json('data.id');
        $this->postJson("/organizations/{$id}/members", ['user_ids' => [$jane->id]])->assertOk();

        $this->patchJson("/organizations/{$id}/members/{$jane->id}", ['role' => 'billing_contact'])->assertOk()
            ->assertJsonPath('message', 'Role changed: Jane Doe is now Billing contact.');
        $this->patchJson("/organizations/{$id}/members/{$jane->id}", ['is_primary' => true])->assertOk()
            ->assertJsonPath('message', 'Acme Ltd is now the primary organisation of Jane Doe.');
        $this->patchJson("/organizations/{$id}/members/{$jane->id}", ['is_primary' => false])->assertOk()
            ->assertJsonPath('message', 'Acme Ltd is no longer the primary organisation of Jane Doe.');
        $this->patchJson("/organizations/{$id}/members/{$jane->id}", ['role' => 'owner', 'is_primary' => true])->assertOk()
            ->assertJsonPath('message', 'Membership of Jane Doe updated.');

        // A member without a name is named by e-mail.
        $nameless = $this->client('nameless@acme-member-msg.test');
        $nameless->forceFill(['first_name' => '', 'last_name' => ''])->save();
        $this->postJson("/organizations/{$id}/members", ['user_ids' => [$nameless->id]])->assertOk();
        $this->patchJson("/organizations/{$id}/members/{$nameless->id}", ['role' => 'owner'])->assertOk()
            ->assertJsonPath('message', 'Role changed: nameless@acme-member-msg.test is now Owner.');
    }

    public function test_activity_and_external_refs_read_in_plain_words(): void
    {
        $this->actingAs($this->admin);
        $jane = $this->client('jane.doe@acme-words.test');
        $jane->forceFill(['first_name' => 'Jane', 'last_name' => 'Doe'])->save();
        $id = $this->postJson('/organizations', ['name' => 'Acme Ltd'])->json('data.id');
        $this->postJson("/organizations/{$id}/members", ['user_ids' => [$jane->id]])->assertOk();
        $this->putJson("/organizations/{$id}/external-refs/faveo_helpdesk", ['external_id' => '1207'])->assertOk();
        $this->getJson("/organizations/{$id}")->assertOk()
            ->assertJsonPath('data.external_refs.0.system', 'faveo')
            ->assertJsonPath('data.external_refs.0.system_label', 'Faveo Helpdesk');
        $this->patchJson("/organizations/{$id}/members/{$jane->id}", ['role' => 'technical_contact'])->assertOk();
        $this->patchJson("/organizations/{$id}/members/{$jane->id}", ['is_primary' => true])->assertOk();
        $this->deleteJson("/organizations/{$id}/external-refs/faveo_helpdesk")->assertOk();
        $this->deleteJson("/organizations/{$id}/members/{$jane->id}")->assertOk();

        $summaries = collect($this->getJson("/organizations/{$id}/activity")->assertOk()->json('data.data'))->pluck('summary')->all();

        $this->assertContains('Member added: Jane Doe <jane.doe@acme-words.test>', $summaries);
        $this->assertContains('Member removed: Jane Doe <jane.doe@acme-words.test>', $summaries);
        // A member update says what changed.
        $this->assertContains('Member updated: Jane Doe <jane.doe@acme-words.test> (role: Member → Technical contact)', $summaries);
        $this->assertContains('Member updated: Jane Doe <jane.doe@acme-words.test> (set as primary organisation)', $summaries);
        $this->assertContains('Linked to Faveo Helpdesk', $summaries);
        $this->assertContains('Unlinked from Faveo Helpdesk', $summaries);
        $this->assertStringNotContainsString('faveo_helpdesk', implode(' ', $summaries));
    }

    public function test_tokens_need_organisation_scopes(): void
    {
        $this->registerV3Routes();
        $org = Organization::factory()->create();
        $read = $this->issueToken($this->admin, [HelpdeskScopes::ORGANIZATIONS_READ], HelpdeskScopes::TOKEN_PREFIX.'R');
        $write = $this->issueToken($this->admin, [HelpdeskScopes::ORGANIZATIONS_WRITE], HelpdeskScopes::TOKEN_PREFIX.'W');

        $this->withHeaders($this->bearer($read))->getJson('/v3/organizations/'.$org->id)->assertOk();
        $this->withHeaders($this->bearer($read))->patchJson('/v3/organizations/'.$org->id, ['notes' => 'x'])->assertForbidden();
        $this->withHeaders($this->bearer($read))->getJson('/v3/organization-suggestions')->assertForbidden();
        $this->withHeaders($this->bearer($write))->patchJson('/v3/organizations/'.$org->id, ['notes' => 'x'])->assertOk();
        $this->withHeaders($this->bearer($write))->putJson("/v3/organizations/{$org->id}/external-refs/faveo", ['external_id' => '9'])
            ->assertOk()->assertJsonPath('data.linked_by', fn ($v): bool => str_starts_with((string) $v, 'api:token:'));

        $created = $this->withHeaders($this->bearer($write))->postJson('/v3/organizations', ['name' => 'Via API', 'external_refs' => ['faveo' => '77']])->assertCreated();
        $created->assertJsonPath('data.source', 'api')->assertJsonPath('data.external_refs.0.external_id', '77');
    }
}
