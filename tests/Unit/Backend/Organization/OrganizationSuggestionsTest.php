<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Organization;

use App\Model\Organization\Organization;
use App\Model\Organization\OrganizationSuggestion;
use App\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\WithInstalledApplication;
use Tests\DBTestCase;

class OrganizationSuggestionsTest extends DBTestCase
{
    use WithInstalledApplication;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        // Suggestions are rebuilt from every client; start from a known set.
        OrganizationSuggestion::query()->delete();
        User::query()->where('role', '!=', 'admin')->update(['company' => 'n/a', 'email' => DB::raw("CONCAT('u', id, '@gmail.com')")]);
        $this->admin = User::factory()->create(['role' => 'admin']);

        User::factory()->create(['email' => 'jane@acme-suggest.test', 'company' => 'Acme Ltd']);
        User::factory()->create(['email' => 'john@acme-suggest.test', 'company' => 'ACME Limited']);
        User::factory()->create(['email' => 'a@globex-suggest.test', 'company' => 'n/a']);
        User::factory()->create(['email' => 'b@globex-suggest.test', 'company' => 'Freelance']);
        User::factory()->create(['email' => 'p@gmail.com', 'company' => 'Initech Solutions']);
        User::factory()->create(['email' => 'q@yahoo.com', 'company' => 'Initech Solutions']);
        User::factory()->create(['email' => 'lonely@solo-suggest.test', 'company' => 'Solo']);
    }

    public function test_command_builds_strong_medium_and_weak_suggestions_without_creating_organisations(): void
    {
        $before = Organization::count();

        $this->artisan('organizations:suggest')->assertSuccessful();

        $this->assertSame($before, Organization::count());
        $strong = OrganizationSuggestion::where('key', 'domain:acme-suggest.test')->firstOrFail();
        $this->assertSame(OrganizationSuggestion::STRONG, $strong->score);
        $this->assertSame('Acme Ltd', $strong->name);
        $this->assertCount(2, $strong->user_ids);

        $medium = OrganizationSuggestion::where('key', 'domain:globex-suggest.test')->firstOrFail();
        $this->assertSame(OrganizationSuggestion::MEDIUM, $medium->score);
        $this->assertSame('Globex Suggest', $medium->name);

        $weak = OrganizationSuggestion::where('key', 'company:initech solutions')->firstOrFail();
        $this->assertSame(OrganizationSuggestion::WEAK, $weak->score);
        $this->assertNull($weak->domain);

        $this->assertNull(OrganizationSuggestion::where('key', 'like', '%solo%')->first());
    }

    public function test_regional_free_mail_providers_are_never_suggested(): void
    {
        foreach (['hotmail.fr', 'libero.it', 'yahoo.co.id', 'outlook.com.br', 'mvrht.net'] as $domain) {
            User::factory()->create(['email' => 'one@'.$domain, 'company' => 'Freelance']);
            User::factory()->create(['email' => 'two@'.$domain, 'company' => 'n/a']);
        }

        $this->artisan('organizations:suggest')->assertSuccessful();

        foreach (['hotmail.fr', 'libero.it', 'yahoo.co.id', 'outlook.com.br', 'mvrht.net'] as $domain) {
            $this->assertNull(OrganizationSuggestion::where('key', 'domain:'.$domain)->first(), $domain.' must not be suggested');
        }
    }

    public function test_dry_run_saves_nothing_and_auto_accept_creates_strong_only(): void
    {
        $this->artisan('organizations:suggest', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, OrganizationSuggestion::count());

        $this->artisan('organizations:suggest', ['--auto-accept-strong' => true])->assertSuccessful();
        $org = Organization::where('source', 'backfill')->firstOrFail();
        $this->assertSame('Acme Ltd', $org->name);
        $this->assertSame(['acme-suggest.test'], $org->domains()->pluck('domain')->all());
        $this->assertSame(2, $org->members()->count());
        $this->assertSame(OrganizationSuggestion::PENDING, OrganizationSuggestion::where('key', 'domain:globex-suggest.test')->value('status'));
    }

    public function test_accept_merge_and_ignore_from_the_admin_page(): void
    {
        $this->artisan('organizations:suggest')->assertSuccessful();
        $this->actingAs($this->admin);
        $strong = OrganizationSuggestion::where('key', 'domain:acme-suggest.test')->firstOrFail();
        $medium = OrganizationSuggestion::where('key', 'domain:globex-suggest.test')->firstOrFail();
        $weak = OrganizationSuggestion::where('key', 'company:initech solutions')->firstOrFail();

        $this->getJson('/organization-suggestions')->assertOk()->assertJsonPath('data.data.0.id', $strong->id)
            ->assertJsonPath('data.data.0.strength', 'strong')->assertJsonPath('data.data.0.members_count', 2);
        $this->getJson('/organization-suggestions?strength=weak')->assertOk()->assertJsonPath('data.total', 1);

        $orgId = $this->postJson("/organization-suggestions/{$strong->id}/accept", ['name' => 'Acme'])->assertCreated()->json('data.organization_id');
        $this->assertSame('Acme', Organization::findOrFail($orgId)->name);
        $this->assertSame('accepted', $strong->fresh()?->status);
        $this->postJson("/organization-suggestions/{$strong->id}/accept")->assertNotFound();

        $this->postJson("/organization-suggestions/{$medium->id}/merge", ['organization_id' => $orgId])->assertOk();
        $org = Organization::findOrFail($orgId);
        $this->assertSame(4, $org->members()->count());
        $this->assertEqualsCanonicalizing(['acme-suggest.test', 'globex-suggest.test'], $org->domains()->pluck('domain')->all());
        // A merge is told apart from an accepted suggestion.
        $this->assertSame('merged', $medium->fresh()?->status);
        $this->getJson('/organization-suggestions?status=merged')->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.id', $medium->id);
        $this->getJson('/organization-suggestions?status=accepted')->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.id', $strong->id);

        $this->postJson("/organization-suggestions/{$weak->id}/ignore")->assertOk();
        $this->assertSame('ignored', $weak->fresh()?->status);

        // Re-running keeps decisions and drops suggestions whose clients are now members.
        $this->artisan('organizations:suggest')->assertSuccessful();
        $this->assertSame('ignored', $weak->fresh()?->status);
        $this->assertSame(0, OrganizationSuggestion::where('status', 'pending')->count());
    }

    public function test_deleting_an_organisation_reopens_its_accepted_and_merged_suggestions(): void
    {
        $this->artisan('organizations:suggest')->assertSuccessful();
        $this->actingAs($this->admin);
        $strong = OrganizationSuggestion::where('key', 'domain:acme-suggest.test')->firstOrFail();
        $medium = OrganizationSuggestion::where('key', 'domain:globex-suggest.test')->firstOrFail();
        $weak = OrganizationSuggestion::where('key', 'company:initech solutions')->firstOrFail();

        $orgId = $this->postJson("/organization-suggestions/{$strong->id}/accept")->assertCreated()->json('data.organization_id');
        $this->postJson("/organization-suggestions/{$medium->id}/merge", ['organization_id' => $orgId])->assertOk();
        $this->postJson("/organization-suggestions/{$weak->id}/ignore")->assertOk();

        $this->deleteJson("/organizations/{$orgId}")->assertOk();

        foreach ([$strong, $medium] as $suggestion) {
            $fresh = $suggestion->fresh();
            $this->assertSame('pending', $fresh?->status);
            $this->assertNull($fresh?->organization_id);
            $this->assertNull($fresh?->resolved_at);
        }
        // An ignored suggestion is a staff decision unrelated to the organisation: it stays.
        $this->assertSame('ignored', $weak->fresh()?->status);
        $this->getJson('/organization-suggestions?status=accepted')->assertOk()->assertJsonPath('data.total', 0);

        // The deleted organisation's former members are suggested again, and can be accepted again.
        $this->artisan('organizations:suggest')->assertSuccessful();
        $this->assertSame(2, OrganizationSuggestion::where('status', 'pending')->count());
        $this->postJson("/organization-suggestions/{$strong->id}/accept")->assertCreated();
    }

    public function test_a_suggestion_whose_domain_an_organisation_owns_is_merged_not_duplicated(): void
    {
        $this->actingAs($this->admin);
        // Created by hand after (or before) the backfill ran: it owns the suggestion's domain.
        $ownerId = $this->postJson('/organizations', ['name' => 'Acme Again', 'domains' => ['acme-suggest.test']])
            ->assertSuccessful()->json('data.id');
        $this->artisan('organizations:suggest')->assertSuccessful();
        $strong = OrganizationSuggestion::where('key', 'domain:acme-suggest.test')->firstOrFail();

        // The list says which organisation it matches, so staff merge instead of creating another.
        $row = collect($this->getJson('/organization-suggestions')->assertOk()->json('data.data'))->firstWhere('id', $strong->id);
        $this->assertSame(['id' => $ownerId, 'name' => 'Acme Again'], $row['matches_organization']);
        $globex = collect($this->getJson('/organization-suggestions')->json('data.data'))->firstWhere('domain', 'globex-suggest.test');
        $this->assertNull($globex['matches_organization']);

        $organisations = Organization::count();
        $this->postJson("/organization-suggestions/{$strong->id}/accept")
            ->assertStatus(409)
            ->assertJsonPath('code', 'domain_taken')
            ->assertJsonPath('data.organization.id', $ownerId)
            ->assertJsonPath('data.organization.name', 'Acme Again');
        $this->assertSame($organisations, Organization::count());
        $this->assertSame('pending', $strong->fresh()?->status);

        // Auto-accept leaves it for staff too.
        $this->artisan('organizations:suggest', ['--auto-accept-strong' => true])->assertSuccessful();
        $this->assertSame($organisations, Organization::count());

        $this->postJson("/organization-suggestions/{$strong->id}/merge", ['organization_id' => $ownerId])->assertOk();
        $this->assertSame(2, Organization::findOrFail($ownerId)->members()->count());
        $this->assertSame('merged', $strong->fresh()?->status);
    }

    public function test_each_suggestion_says_why_in_plain_words(): void
    {
        $this->actingAs($this->admin);
        $ownerId = $this->postJson('/organizations', ['name' => 'Globex Group', 'domains' => ['globex-suggest.test']])->assertSuccessful()->json('data.id');
        $this->artisan('organizations:suggest')->assertSuccessful();

        $rows = collect($this->getJson('/organization-suggestions')->assertOk()->json('data.data'))->keyBy('domain');

        $this->assertSame([
            '2 clients use e-mail addresses at acme-suggest.test',
            'Their company name matches ("Acme Ltd")',
        ], $rows['acme-suggest.test']['reasons']);
        $this->assertSame('2 clients use e-mail addresses at globex-suggest.test', $rows['globex-suggest.test']['reasons'][0]);
        $this->assertStringContainsString('name comes from the domain', $rows['globex-suggest.test']['reasons'][1]);
        $this->assertSame('globex-suggest.test already belongs to Globex Group, so these clients can join it', $rows['globex-suggest.test']['reasons'][2]);
        $this->assertSame($ownerId, $rows['globex-suggest.test']['matches_organization']['id']);

        $weak = collect($this->getJson('/organization-suggestions?strength=weak')->json('data.data'))->first();
        $this->assertSame('2 clients give the company name "Initech Solutions"', $weak['reasons'][0]);
        $this->assertStringContainsString('personal e-mail addresses', $weak['reasons'][1]);
    }

    public function test_free_mail_domains_are_never_listed_even_if_stored(): void
    {
        $this->actingAs($this->admin);
        OrganizationSuggestion::create(['key' => 'domain:gmail.com', 'name' => 'Gmail', 'domain' => 'gmail.com', 'user_ids' => [1, 2], 'score' => OrganizationSuggestion::MEDIUM, 'status' => 'pending']);

        $domains = collect($this->getJson('/organization-suggestions?search-query=gmail')->assertOk()->json('data.data'))->pluck('domain');

        $this->assertNotContains('gmail.com', $domains);
        $this->artisan('organizations:suggest')->assertSuccessful();
        $this->assertNull(OrganizationSuggestion::where('domain', 'gmail.com')->first());
    }

    public function test_undo_takes_back_accept_merge_and_ignore(): void
    {
        $this->artisan('organizations:suggest')->assertSuccessful();
        $this->actingAs($this->admin);
        $strong = OrganizationSuggestion::where('key', 'domain:acme-suggest.test')->firstOrFail();
        $medium = OrganizationSuggestion::where('key', 'domain:globex-suggest.test')->firstOrFail();
        $weak = OrganizationSuggestion::where('key', 'company:initech solutions')->firstOrFail();

        // Accept, then undo: the organisation it created goes away and the suggestion is pending.
        $created = $this->postJson("/organization-suggestions/{$strong->id}/accept")->assertCreated()->json('data.organization_id');
        $this->getJson('/organization-suggestions?status=accepted')->assertOk()
            ->assertJsonPath('data.data.0.can_undo', true)
            ->assertJsonPath('data.data.0.organization_name', 'Acme Ltd');
        $this->postJson("/organization-suggestions/{$strong->id}/undo")->assertOk()->assertJsonPath('message', 'Undone. The suggestion is pending again.');
        $this->assertSoftDeleted('organizations', ['id' => $created]);
        $this->assertSame(0, DB::table('organization_user')->where('organization_id', $created)->count());
        $this->assertSame('pending', $strong->fresh()?->status);
        $this->assertNull($strong->fresh()?->resolution);
        $this->postJson("/organization-suggestions/{$strong->id}/undo")->assertNotFound();

        // Merge into an existing organisation, then undo: only what the merge added is removed.
        $existing = User::factory()->create(['email' => 'boss@hooli-suggest.test']);
        $targetId = $this->postJson('/organizations', ['name' => 'Hooli', 'domains' => ['hooli-suggest.test']])->assertSuccessful()->json('data.id');
        $this->postJson("/organizations/{$targetId}/members", ['user_ids' => [$existing->id]])->assertOk();
        $this->postJson("/organization-suggestions/{$medium->id}/merge", ['organization_id' => $targetId])->assertOk();
        $target = Organization::findOrFail($targetId);
        $this->assertSame(3, $target->members()->count());
        $this->postJson("/organization-suggestions/{$medium->id}/undo")->assertOk();
        $this->assertSame([$existing->id], $target->members()->pluck('users.id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame(['hooli-suggest.test'], $target->domains()->pluck('domain')->all());
        $this->assertNull($target->fresh()?->deleted_at);
        $this->assertSame('pending', $medium->fresh()?->status);

        // Ignore, then undo.
        $this->postJson("/organization-suggestions/{$weak->id}/ignore")->assertOk();
        $this->postJson("/organization-suggestions/{$weak->id}/undo")->assertOk();
        $this->assertSame('pending', $weak->fresh()?->status);
    }

    public function test_merging_keeps_the_role_of_a_client_who_is_already_a_member(): void
    {
        $this->artisan('organizations:suggest')->assertSuccessful();
        $this->actingAs($this->admin);
        $medium = OrganizationSuggestion::where('key', 'domain:globex-suggest.test')->firstOrFail();
        $owner = User::where('email', 'a@globex-suggest.test')->firstOrFail();
        $targetId = $this->postJson('/organizations', ['name' => 'Globex'])->assertCreated()->json('data.id');
        $this->postJson("/organizations/{$targetId}/members", ['user_ids' => [$owner->id], 'role' => 'owner'])->assertOk();
        $role = fn (): string => (string) DB::table('organization_user')->where(['organization_id' => $targetId, 'user_id' => $owner->id])->value('role');

        $this->postJson("/organization-suggestions/{$medium->id}/merge", ['organization_id' => $targetId])->assertOk();
        $this->assertSame('owner', $role());
        $this->assertNotContains($owner->id, (array) $medium->fresh()?->resolution['added_user_ids']);

        // Undo removes only the clients the merge added; the owner stays, still an owner.
        $this->postJson("/organization-suggestions/{$medium->id}/undo")->assertOk();
        $this->assertSame('owner', $role());
    }

    public function test_undo_refuses_to_delete_an_organisation_changed_since(): void
    {
        $this->artisan('organizations:suggest')->assertSuccessful();
        $this->actingAs($this->admin);
        $strong = OrganizationSuggestion::where('key', 'domain:acme-suggest.test')->firstOrFail();
        $created = $this->postJson("/organization-suggestions/{$strong->id}/accept")->assertCreated()->json('data.organization_id');
        $newcomer = User::factory()->create(['email' => 'new@elsewhere-suggest.test']);
        $this->postJson("/organizations/{$created}/members", ['user_ids' => [$newcomer->id]])->assertOk();

        $this->postJson("/organization-suggestions/{$strong->id}/undo")
            ->assertStatus(409)
            ->assertJsonPath('code', 'undo_blocked')
            ->assertJsonPath('data.organization.id', $created);
        $this->assertNull(Organization::find($created)?->deleted_at);
        $this->assertSame(3, Organization::findOrFail($created)->members()->count());
        $this->assertSame('accepted', $strong->fresh()?->status);
    }

    public function test_refresh_endpoint_and_client_cannot_reach_suggestions(): void
    {
        $this->actingAs($this->admin);
        $this->postJson('/organization-suggestions/refresh')->assertOk()->assertJsonPath('data.strong', 1);

        $suggestion = OrganizationSuggestion::firstOrFail();
        $this->postJson("/organization-suggestions/{$suggestion->id}/ignore")->assertOk();

        $this->actingAs(User::factory()->create(['role' => 'user']));
        $this->assertNotSame(200, $this->getJson('/organization-suggestions')->status());
        $this->assertNotSame(200, $this->postJson("/organization-suggestions/{$suggestion->id}/undo")->status());
        $this->assertSame('ignored', $suggestion->fresh()?->status);
    }
}
