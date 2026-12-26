<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Organization;

use App\Events\Organization\OrganizationChanged;
use App\Model\Organization\Organization;
use App\Model\Webhook\WebhookEndpoint;
use App\Services\Helpdesk\HelpdeskScopes;
use App\Services\Organization\OrganizationService;
use App\Services\Organization\SalesManagerChange;
use App\Services\Webhooks\WebhookEvents;
use App\Services\Webhooks\WebhookPayloads;
use App\Services\Webhooks\WebhookSigner;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\InteractsWithV3Api;
use Tests\Concerns\WithInstalledApplication;
use Tests\DBTestCase;

/**
 * An organisation's sales manager: a staff member, set from the admin screens or the /v3 API,
 * shown in every organisation payload (admin, Helpdesk API, webhooks) and recorded in the trail.
 */
class OrganizationSalesManagerTest extends DBTestCase
{
    use InteractsWithV3Api;
    use WithInstalledApplication;

    private const RECEIVER = 'https://hooks.example.test/faveo-invoicing/sales-manager';

    private User $admin;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->seller = $this->staff('Sam', 'Seller', 'sam.seller@sales-manager.test');
    }

    private function staff(string $first, string $last, string $email): User
    {
        return User::factory()->create(['role' => 'admin', 'first_name' => $first, 'last_name' => $last, 'email' => $email]);
    }

    /**
     * @return array{id: int, name: string, email: string}
     */
    private function shape(User $user): array
    {
        return ['id' => $user->id, 'name' => trim($user->first_name.' '.$user->last_name), 'email' => $user->email];
    }

    public function test_the_column_is_a_nullable_key_to_users_and_the_relation_reads_it(): void
    {
        $this->assertTrue(Schema::hasColumn('organizations', 'sales_manager_id'));
        $org = Organization::factory()->create(['sales_manager_id' => $this->seller->id]);

        $this->assertTrue($org->salesManager->is($this->seller));
        $this->assertSame($this->seller->id, $org->fresh()->sales_manager_id);
        $this->assertNull(Organization::factory()->create()->salesManager);
    }

    public function test_removing_the_staff_account_leaves_the_organisation_without_a_sales_manager(): void
    {
        $org = Organization::factory()->create(['sales_manager_id' => $this->seller->id]);

        // The row goes for good (not a suspension): the foreign key empties the column.
        DB::table('users')->where('id', $this->seller->id)->delete();

        $this->assertNull($org->fresh()->sales_manager_id);
    }

    public function test_admin_sets_changes_and_clears_the_sales_manager(): void
    {
        Event::fake([OrganizationChanged::class]);
        $this->actingAs($this->admin);
        $other = $this->staff('Alex', 'Closer', 'alex.closer@sales-manager.test');

        $id = $this->postJson('/organizations', ['name' => 'Acme Ltd', 'sales_manager_id' => $this->seller->id])->assertCreated()
            ->assertJsonPath('data.sales_manager', $this->shape($this->seller))
            ->json('data.id');
        $this->getJson('/organizations/'.$id)->assertOk()->assertJsonPath('data.sales_manager', $this->shape($this->seller));

        $this->patchJson('/organizations/'.$id, ['sales_manager_id' => $other->id])->assertOk()
            ->assertJsonPath('data.sales_manager', $this->shape($other));
        Event::assertDispatched(OrganizationChanged::class, fn (OrganizationChanged $e): bool => $e->type === OrganizationChanged::UPDATED && $e->changed === ['sales_manager_id']);

        // Editing other fields keeps it; null removes it.
        $this->patchJson('/organizations/'.$id, ['notes' => 'Reseller'])->assertOk()->assertJsonPath('data.sales_manager.id', $other->id);
        $this->patchJson('/organizations/'.$id, ['sales_manager_id' => null])->assertOk()->assertJsonPath('data.sales_manager', null);
        $this->assertNull(Organization::findOrFail($id)->sales_manager_id);
    }

    public function test_only_staff_can_be_the_sales_manager(): void
    {
        $this->actingAs($this->admin);
        $client = User::factory()->create(['role' => 'user', 'email' => 'jane.doe@sales-manager.test']);
        $id = $this->postJson('/organizations', ['name' => 'Acme Ltd', 'sales_manager_id' => $this->seller->id])->json('data.id');
        $message = __('organizations.sales_manager_not_staff');

        $this->postJson('/organizations', ['name' => 'Client Managed', 'sales_manager_id' => $client->id])->assertStatus(412)
            ->assertJsonPath('message.sales_manager_id', fn ($m): bool => in_array($message, (array) $m, true));
        $this->patchJson('/organizations/'.$id, ['sales_manager_id' => $client->id])->assertStatus(412);
        $this->patchJson('/organizations/'.$id, ['sales_manager_id' => 999999999])->assertStatus(412);
        $this->patchJson('/organizations/'.$id, ['sales_manager_id' => 'abc'])->assertStatus(412);

        $this->assertDatabaseMissing('organizations', ['name' => 'Client Managed']);
        $this->assertSame($this->seller->id, Organization::findOrFail($id)->sales_manager_id);
    }

    public function test_the_list_shows_and_filters_by_sales_manager(): void
    {
        $this->actingAs($this->admin);
        $other = $this->staff('Alex', 'Closer', 'alex.closer@sales-manager.test');
        $mine = Organization::factory()->create(['name' => 'Sold By Sam', 'sales_manager_id' => $this->seller->id]);
        Organization::factory()->create(['name' => 'Sold By Alex', 'sales_manager_id' => $other->id]);
        Organization::factory()->create(['name' => 'Nobody Sells']);

        $rows = $this->getJson('/organizations?limit=100&sales_manager_id='.$this->seller->id)->assertOk()->json('data.data');

        $this->assertSame([$mine->id], array_column($rows, 'id'));
        $this->assertSame($this->shape($this->seller), $rows[0]['sales_manager']);
        $this->assertContains(null, array_column($this->getJson('/organizations?limit=100')->json('data.data'), 'sales_manager'));
    }

    public function test_the_trail_names_who_the_sales_manager_was_and_became(): void
    {
        $this->actingAs($this->admin);
        $other = $this->staff('Alex', 'Closer', 'alex.closer@sales-manager.test');
        $id = $this->postJson('/organizations', ['name' => 'Acme Ltd', 'sales_manager_id' => $this->seller->id])->json('data.id');
        $this->patchJson('/organizations/'.$id, ['sales_manager_id' => $other->id])->assertOk();
        $this->patchJson('/organizations/'.$id, ['sales_manager_id' => null])->assertOk();
        // The same id again is no change and writes nothing.
        $this->patchJson('/organizations/'.$id, ['sales_manager_id' => null])->assertOk();

        $summaries = collect($this->getJson("/organizations/{$id}/activity")->assertOk()->json('data.data'))->pluck('summary')->all();

        $this->assertSame([
            'Sales manager removed: Alex Closer <alex.closer@sales-manager.test>',
            'Sales manager changed: Sam Seller <sam.seller@sales-manager.test> → Alex Closer <alex.closer@sales-manager.test>',
            'Sales manager set: Sam Seller <sam.seller@sales-manager.test>',
            'Organisation created',
        ], $summaries);
    }

    public function test_a_change_with_other_fields_keeps_the_generic_line_for_those(): void
    {
        $org = app(OrganizationService::class)->create(['name' => 'Acme Ltd'], $this->admin);

        app(OrganizationService::class)->update($org, ['notes' => 'VIP', 'sales_manager_id' => $this->seller->id], $this->admin);

        $lines = DB::table('activity_log')->where('subject_id', $org->id)->where('log_name', 'organization')->orderBy('id')->pluck('properties', 'description')->all();
        $this->assertSame(['changed' => ['notes'], 'name' => 'Acme Ltd'], json_decode((string) $lines['Organisation updated'], true));
        $this->assertSame($this->shape($this->seller), json_decode((string) $lines[SalesManagerChange::DESCRIPTION], true)['to']);
    }

    public function test_the_summary_ignores_other_entries(): void
    {
        $this->assertNull(SalesManagerChange::summary('Organisation updated', []));
        $this->assertSame('Sales manager set: <x@example.test>', SalesManagerChange::summary(SalesManagerChange::DESCRIPTION, ['to' => ['email' => 'x@example.test']]));
    }

    public function test_the_v3_api_reads_and_writes_it_with_organisation_scopes(): void
    {
        $this->registerV3Routes();
        $org = Organization::factory()->create();
        $client = User::factory()->create(['role' => 'user']);
        $read = $this->issueToken($this->admin, [HelpdeskScopes::ORGANIZATIONS_READ], HelpdeskScopes::TOKEN_PREFIX.'R');
        $write = $this->issueToken($this->admin, [HelpdeskScopes::ORGANIZATIONS_WRITE], HelpdeskScopes::TOKEN_PREFIX.'W');

        $this->withHeaders($this->bearer($read))->patchJson('/v3/organizations/'.$org->id, ['sales_manager_id' => $this->seller->id])->assertForbidden();
        $this->withHeaders($this->bearer($write))->patchJson('/v3/organizations/'.$org->id, ['sales_manager_id' => $client->id])->assertStatus(412);
        $this->withHeaders($this->bearer($write))->patchJson('/v3/organizations/'.$org->id, ['sales_manager_id' => $this->seller->id])->assertOk()
            ->assertJsonPath('data.sales_manager', $this->shape($this->seller));

        $this->withHeaders($this->bearer($read))->getJson('/v3/organizations/'.$org->id)->assertOk()
            ->assertJsonPath('data.sales_manager', $this->shape($this->seller));
        $this->withHeaders($this->bearer($read))->getJson('/v3/organizations?sales_manager_id='.$this->seller->id)->assertOk()
            ->assertJsonPath('data.data.0.id', $org->id)->assertJsonPath('data.total', 1);

        $created = $this->withHeaders($this->bearer($write))->postJson('/v3/organizations', ['name' => 'Via API', 'sales_manager_id' => $this->seller->id])->assertCreated();
        $created->assertJsonPath('data.sales_manager.id', $this->seller->id);
    }

    public function test_helpdesk_context_search_and_client_organisations_name_the_sales_manager(): void
    {
        $this->registerV3Routes();
        $client = User::factory()->create(['role' => 'user', 'email' => 'jane.doe@acme-sales.test']);
        $org = Organization::factory()->create(['name' => 'Acme Sales Ltd', 'sales_manager_id' => $this->seller->id]);
        $org->domains()->create(['domain' => 'acme-sales.test']);
        $org->members()->attach($client->id, ['role' => 'member', 'is_primary' => true]);
        $bare = Organization::factory()->create(['name' => 'Acme Sales Bare']);
        $bare->members()->attach($client->id, ['role' => 'member', 'is_primary' => false]);
        $helpdesk = $this->bearer($this->issueToken($this->admin, [HelpdeskScopes::READ], HelpdeskScopes::TOKEN_PREFIX.'Ctx'));
        $expected = $this->shape($this->seller);

        $this->withHeaders($helpdesk)->getJson('/v3/helpdesk/organization-context?organization_id='.$org->id)->assertOk()
            ->assertJsonPath('data.organization.sales_manager', $expected);

        $organizations = $this->withHeaders($helpdesk)->getJson('/v3/helpdesk/customer-context?email=jane.doe@acme-sales.test')->assertOk()->json('data.organizations');
        $this->assertSame([$expected, null], array_column($organizations, 'sales_manager'));

        $results = collect($this->withHeaders($helpdesk)->getJson('/v3/helpdesk/search?types=organization&q=acme-sales.test')->assertOk()->json('data.results'));
        $this->assertSame($expected, $results->firstWhere('id', $org->id)['sales_manager']);
        $results = collect($this->withHeaders($helpdesk)->getJson('/v3/helpdesk/search?types=organization&q=Acme Sales')->assertOk()->json('data.results'));
        $this->assertNull($results->firstWhere('id', $bare->id)['sales_manager']);

        $this->withHeaders($helpdesk)->getJson("/v3/users/{$client->id}/organizations")->assertOk()
            ->assertJsonPath('data.0.sales_manager', $expected)->assertJsonPath('data.1.sales_manager', null);
    }

    public function test_organisation_webhooks_carry_the_sales_manager(): void
    {
        config(['helpdesk.webhooks.allow_private' => true]);
        Http::preventStrayRequests();
        WebhookEndpoint::create(['url' => self::RECEIVER, 'secret' => WebhookSigner::newSecret(), 'events' => [WebhookEvents::ORGANIZATION_UPDATED, WebhookEvents::ORGANIZATION_MEMBER_ADDED], 'active' => true]);
        Http::fake([self::RECEIVER => Http::response('', 204)]);
        $service = app(OrganizationService::class);
        $org = $service->create(['name' => 'Acme Hooks Ltd'], $this->admin);
        $client = User::factory()->create(['role' => 'user', 'email' => 'jane.doe@acme-hooks-sales.test']);

        $service->update($org, ['sales_manager_id' => $this->seller->id], $this->admin);
        $service->addMembers($org->fresh(), [$client->id], null, $this->admin);

        $updated = $this->sent(WebhookEvents::ORGANIZATION_UPDATED);
        $this->assertSame($this->shape($this->seller), $updated[0]['data']['organization']['sales_manager']);
        $this->assertSame(['sales_manager_id'], $updated[0]['data']['changed']);
        $this->assertSame($this->shape($this->seller), $this->sent(WebhookEvents::ORGANIZATION_MEMBER_ADDED)[0]['data']['organization']['sales_manager']);
    }

    public function test_client_payload_organisations_carry_the_sales_manager(): void
    {
        $client = User::factory()->create(['role' => 'user']);
        Organization::factory()->create(['sales_manager_id' => $this->seller->id])->members()->attach($client->id, ['role' => 'member']);

        $organizations = WebhookPayloads::organizations($client);

        $this->assertSame($this->shape($this->seller), $organizations[0]['sales_manager']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sent(string $event): array
    {
        return Http::recorded()
            ->filter(fn (array $pair): bool => $pair[0]->header('X-Faveo-Event')[0] === $event)
            ->map(fn (array $pair): array => json_decode($pair[0]->body(), true))
            ->values()->all();
    }
}
