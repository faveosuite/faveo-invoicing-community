<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Helpdesk;

use App\Model\Order\Order;
use App\Services\Helpdesk\HelpdeskScopes;
use App\User;
use Tests\Concerns\InteractsWithV3Api;
use Tests\DBTestCase;

/**
 * Scoped Helpdesk tokens reach only routes that declare a scope; everything else behaves as before.
 */
class ScopedTokenTest extends DBTestCase
{
    use InteractsWithV3Api;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registerV3Routes();
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    public function test_unscoped_token_keeps_full_access(): void
    {
        $token = $this->issueToken($this->admin);

        $this->withHeaders($this->bearer($token))->getJson('/v3/users')->assertOk()->assertJsonPath('success', true);
        $this->withHeaders($this->bearer($token))->getJson('/v3/products')->assertOk();
    }

    public function test_scoped_token_reaches_declared_routes_only(): void
    {
        $token = $this->issueToken($this->admin, [HelpdeskScopes::READ], HelpdeskScopes::TOKEN_PREFIX.'Test');

        $this->withHeaders($this->bearer($token))->getJson('/v3/users')->assertOk();
        $this->withHeaders($this->bearer($token))->getJson('/v3/api/user')->assertOk();
        $this->withHeaders($this->bearer($token))->getJson('/v3/products')
            ->assertForbidden()->assertJsonPath('code', 'token_scope_insufficient');
        $this->withHeaders($this->bearer($token))->getJson('/v3/settings/system-data')->assertForbidden();
    }

    public function test_scoped_token_needs_the_declared_scope(): void
    {
        $token = $this->issueToken($this->admin, [HelpdeskScopes::READ], HelpdeskScopes::TOKEN_PREFIX.'Test');
        $client = User::factory()->create(['role' => 'user']);

        $this->withHeaders($this->bearer($token))->postJson('/v3/user/'.$client->id.'/comments', ['description' => 'x'])
            ->assertForbidden()->assertJsonPath('code', 'token_scope_insufficient');

        $notes = $this->issueToken($this->admin, [HelpdeskScopes::NOTES], HelpdeskScopes::TOKEN_PREFIX.'Notes');
        $this->withHeaders($this->bearer($notes))->getJson('/v3/users')->assertForbidden();
    }

    public function test_session_admin_is_not_affected_by_scope_declarations(): void
    {
        $this->actingAs($this->admin);

        $this->getJson('/users')->assertOk();
        $this->getJson('/products')->assertOk();
    }

    public function test_scoped_requests_use_the_helpdesk_rate_limit(): void
    {
        $token = $this->issueToken($this->admin, [HelpdeskScopes::READ], HelpdeskScopes::TOKEN_PREFIX.'Test');

        $this->withHeaders($this->bearer($token))->getJson('/v3/users')
            ->assertOk()->assertHeader('X-RateLimit-Limit', '300');

        $unscoped = $this->issueToken($this->admin);
        $this->withHeaders($this->bearer($unscoped))->getJson('/v3/users')
            ->assertOk()->assertHeader('X-RateLimit-Limit', '60');
    }

    public function test_licence_is_masked_for_scoped_tokens_without_subscription_scope(): void
    {
        $order = Order::factory()->create(['serial_key' => 'ABCDEFGHIJKL0025']);

        $read = $this->issueToken($this->admin, [HelpdeskScopes::READ], HelpdeskScopes::TOKEN_PREFIX.'Read');
        $response = $this->withHeaders($this->bearer($read))->getJson('/v3/order/'.$order->id)->assertOk();
        $this->assertNull($response->json('data.license_details.licence_code'));
        $this->assertSame('XXXX-XXXX-XXXX-0025', $response->json('data.license_details.licence_code_masked'));
        $this->assertArrayNotHasKey('serial_key', $response->json('data.order'));
        $this->assertStringNotContainsString('ABCDEFGHIJKL0025', (string) $response->getContent());

        $full = $this->issueToken($this->admin, [HelpdeskScopes::READ, HelpdeskScopes::SUBSCRIPTIONS], HelpdeskScopes::TOKEN_PREFIX.'Full');
        $this->withHeaders($this->bearer($full))->getJson('/v3/order/'.$order->id)
            ->assertOk()->assertJsonPath('data.license_details.licence_code', 'ABCDEFGHIJKL0025');
    }

    public function test_admin_session_sees_full_licence_unless_masking_is_requested(): void
    {
        $order = Order::factory()->create(['serial_key' => 'ABCDEFGHIJKL0007']);
        $this->actingAs($this->admin);

        $this->getJson('/order/'.$order->id)->assertOk()
            ->assertJsonPath('data.license_details.licence_code', 'ABCDEFGHIJKL0007')
            ->assertJsonPath('data.order.serial_key', 'ABCDEFGHIJKL0007');

        $masked = $this->getJson('/order/'.$order->id.'?mask_licence=1')->assertOk();
        $this->assertNull($masked->json('data.license_details.licence_code'));
        $this->assertSame('XXXX-XXXX-XXXX-0007', $masked->json('data.license_details.licence_code_masked'));
    }

    public function test_ping_reports_scopes_and_features(): void
    {
        $token = $this->issueToken($this->admin, [HelpdeskScopes::NOTES], HelpdeskScopes::TOKEN_PREFIX.'Ping');

        $this->withHeaders($this->bearer($token))->getJson('/v3/helpdesk/ping')
            ->assertOk()
            ->assertJsonPath('data.scopes', [HelpdeskScopes::NOTES])
            ->assertJsonPath('data.features.scoped_tokens', true)
            ->assertJsonPath('data.user.email', $this->admin->email);

        $this->withHeaders($this->bearer($this->issueToken($this->admin)))->getJson('/v3/helpdesk/ping')
            ->assertOk()->assertJsonPath('data.scopes', ['*']);
    }

    public function test_client_token_cannot_use_helpdesk_routes(): void
    {
        $client = User::factory()->create(['role' => 'user']);
        $token = $this->issueToken($client, [HelpdeskScopes::READ], HelpdeskScopes::TOKEN_PREFIX.'Client');

        $response = $this->withHeaders($this->bearer($token))->getJson('/v3/helpdesk/ping');

        $this->assertContains($response->status(), [302, 401, 403]);
    }

    public function test_unauthenticated_helpdesk_requests_get_401_without_an_accept_header(): void
    {
        $this->get('/v3/helpdesk/ping')->assertStatus(401);
        $this->withHeaders(['Authorization' => 'Bearer not-a-real-token'])->get('/v3/helpdesk/ping')->assertStatus(401);
        $this->get('/v3/organizations')->assertStatus(401);
        $this->getJson('/v3/helpdesk/ping')->assertStatus(401);
    }
}
