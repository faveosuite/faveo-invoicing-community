<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Helpdesk;

use App\Services\Helpdesk\HelpdeskScopes;
use App\User;
use Laravel\Passport\Token;
use Tests\Concerns\InteractsWithV3Api;
use Tests\Concerns\WithInstalledApplication;
use Tests\DBTestCase;

class HelpdeskTokenControllerTest extends DBTestCase
{
    use InteractsWithV3Api;
    use WithInstalledApplication;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registerV3Routes();
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    public function test_admin_issues_a_token_shown_once_and_listed_without_secret(): void
    {
        $this->actingAs($this->admin);

        $created = $this->postJson('/settings/helpdesk-tokens', [
            'name' => 'Support desk',
            'scopes' => [HelpdeskScopes::READ, HelpdeskScopes::NOTES],
        ])->assertCreated();

        $plain = (string) $created->json('data.token');
        $this->assertNotSame('', $plain);
        $this->assertSame('Support desk', $created->json('data.name'));
        $this->assertSame([HelpdeskScopes::READ, HelpdeskScopes::NOTES], $created->json('data.scopes'));

        $list = $this->getJson('/settings/helpdesk-tokens')->assertOk();
        $this->assertStringNotContainsString($plain, (string) $list->getContent());
        $this->assertContains($created->json('data.id'), array_column($list->json('data.tokens'), 'id'));
        $this->assertCount(count(HelpdeskScopes::all()), $list->json('data.scopes'));

        $token = Token::find($created->json('data.id'));
        $this->assertSame($this->admin->id, (int) $token->user_id);
        $this->assertSame(HelpdeskScopes::TOKEN_PREFIX.'Support desk', $token->name);
    }

    public function test_validation_rejects_unknown_scopes_and_missing_name(): void
    {
        $this->actingAs($this->admin);

        $this->postJson('/settings/helpdesk-tokens', ['name' => 'x', 'scopes' => ['admin.everything']])->assertStatus(412);
        $this->postJson('/settings/helpdesk-tokens', ['scopes' => [HelpdeskScopes::READ]])->assertStatus(412);
        $this->postJson('/settings/helpdesk-tokens', ['name' => 'x', 'scopes' => []])->assertStatus(412);
    }

    public function test_revoked_token_stops_working(): void
    {
        $this->actingAs($this->admin);
        $created = $this->postJson('/settings/helpdesk-tokens', ['name' => 'Desk', 'scopes' => [HelpdeskScopes::READ]])->assertCreated();
        $plain = (string) $created->json('data.token');

        $this->deleteJson('/settings/helpdesk-tokens/'.$created->json('data.id'))->assertOk();

        $this->assertTrue((bool) Token::find($created->json('data.id'))->revoked);
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($plain))->getJson('/v3/users')->assertUnauthorized();
    }

    public function test_a_revoked_token_gets_the_documented_error_body_with_an_unauthenticated_code(): void
    {
        $this->actingAs($this->admin);
        $created = $this->postJson('/settings/helpdesk-tokens', ['name' => 'Desk', 'scopes' => [HelpdeskScopes::ORGANIZATIONS_READ]])->assertCreated();
        $plain = (string) $created->json('data.token');
        $this->deleteJson('/settings/helpdesk-tokens/'.$created->json('data.id'))->assertOk();
        $this->app['auth']->forgetGuards();

        $expected = ['success' => false, 'message' => 'Unauthenticated.', 'code' => 'unauthenticated'];
        // With and without an Accept header (the two ways the exception handler answers).
        $this->withHeaders($this->bearer($plain))->getJson('/v3/organizations/1')->assertUnauthorized()->assertJson($expected);
        $this->withHeaders($this->bearer($plain))->get('/v3/organizations/1')->assertUnauthorized()->assertJson($expected);
        $this->withHeaders($this->bearer($plain))->getJson('/v3/helpdesk/ping')->assertUnauthorized()->assertJson($expected);
    }

    public function test_only_helpdesk_tokens_can_be_revoked_here(): void
    {
        $this->actingAs($this->admin);
        $billing = $this->admin->createToken('Billing')->getToken();

        $this->deleteJson('/settings/helpdesk-tokens/'.$billing->id)->assertNotFound();
        $this->assertFalse((bool) $billing->fresh()->revoked);
    }

    public function test_tokens_cannot_be_managed_with_a_bearer_token(): void
    {
        $unscoped = $this->issueToken($this->admin);
        $this->withHeaders($this->bearer($unscoped))->postJson('/v3/settings/helpdesk-tokens', ['name' => 'x', 'scopes' => [HelpdeskScopes::READ]])
            ->assertForbidden();

        $scoped = $this->issueToken($this->admin, HelpdeskScopes::all(), HelpdeskScopes::TOKEN_PREFIX.'All');
        $this->withHeaders($this->bearer($scoped))->getJson('/v3/settings/helpdesk-tokens')->assertForbidden();
    }

    public function test_clients_cannot_manage_tokens(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'user']));

        $this->assertNotSame(200, $this->getJson('/settings/helpdesk-tokens')->status());
        $this->assertNotSame(201, $this->postJson('/settings/helpdesk-tokens', ['name' => 'x', 'scopes' => [HelpdeskScopes::READ]])->status());
    }
}
