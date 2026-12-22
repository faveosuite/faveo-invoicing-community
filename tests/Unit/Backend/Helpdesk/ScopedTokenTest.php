<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Helpdesk;

use App\Model\Order\Order;
use App\Services\Helpdesk\HelpdeskScopes;
use App\User;
use Illuminate\Routing\Route as IlluminateRoute;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\InteractsWithV3Api;
use Tests\Concerns\WithInstalledApplication;
use Tests\DBTestCase;

/**
 * Scoped Helpdesk tokens reach only routes that declare a scope; everything else behaves as before.
 */
class ScopedTokenTest extends DBTestCase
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

    public function test_an_unknown_v3_path_is_a_404_json_not_found_never_the_spa_page(): void
    {
        // As on a real /v3 request, only the mirror is registered (RouteServiceProvider::mapWebRoutes):
        // the web routes' SPA fallback must not be there to answer for it.
        Route::setRoutes(new RouteCollection);
        $this->registerV3Routes();

        $v3 = collect(Route::getRoutes()->getRoutes())->filter(fn (IlluminateRoute $r): bool => str_starts_with($r->uri(), 'v3'));
        $this->assertNotEmpty($v3);
        $this->assertFalse($v3->contains(fn (IlluminateRoute $r): bool => $r->isFallback), 'The /v3 mirror registers no SPA fallback.');
        $this->assertFalse($v3->contains(fn (IlluminateRoute $r): bool => in_array($r->uri(), ['v3/admin/{any?}', 'v3', 'v3/my-orders'], true)), 'The /v3 mirror registers no SPA shell routes.');

        $notFound = fn ($response) => $response->assertNotFound()->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('success', false)->assertJsonPath('code', 'not_found');

        // No token, with and without Accept: application/json.
        $notFound($this->getJson('/v3/helpdesk/nonexistent'));
        $notFound($this->get('/v3/helpdesk/nonexistent'));

        $unscoped = $this->issueToken($this->admin);
        $notFound($this->withHeaders($this->bearer($unscoped))->getJson('/v3/helpdesk/nonexistent'));
        $notFound($this->withHeaders($this->bearer($unscoped))->getJson('/v3/organizations/999999/nonsense'));
        $notFound($this->withHeaders($this->bearer($unscoped))->getJson('/v3/admin/users'));

        // A scoped token is told the path does not exist, not that its scope is too small.
        $scoped = $this->issueToken($this->admin, [HelpdeskScopes::READ], HelpdeskScopes::TOKEN_PREFIX.'Test');
        $notFound($this->withHeaders($this->bearer($scoped))->getJson('/v3/helpdesk/context?email=jane%40acme.test'));

        // Real routes still answer.
        $this->withHeaders($this->bearer($scoped))->getJson('/v3/users')->assertOk();
        $this->withHeaders($this->bearer($unscoped))->getJson('/v3/products')->assertOk();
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

    /**
     * @return array<string, mixed>
     */
    private function newClient(string $email, array $overrides = []): array
    {
        return [
            'first_name' => 'Jane', 'last_name' => 'Doe', 'company' => 'Acme Ltd', 'email' => $email,
            'address' => '1 Example Street', 'mobile' => '9876543210', 'mobile_country_iso' => 'IN', 'mobile_code' => '91',
            'country' => 'IN', 'timezone_id' => 1, 'role' => 'user', ...$overrides,
        ];
    }

    public function test_a_helpdesk_connection_can_create_clients_but_never_staff_or_verified_accounts(): void
    {
        Mail::fake();
        Queue::fake();
        $notes = $this->bearer($this->issueToken($this->admin, [HelpdeskScopes::NOTES], HelpdeskScopes::TOKEN_PREFIX.'Notes'));

        // role=admin is refused and nothing is created (the welcome mail would carry an admin password).
        $this->withHeaders($notes)->postJson('/v3/users', $this->newClient('admin.probe@example.test', ['role' => 'admin', 'position' => 'manager']))
            ->assertStatus(412)->assertJsonPath('message.role', __('helpdesk.connection_creates_clients_only'));
        $this->assertDatabaseMissing('users', ['email' => 'admin.probe@example.test']);

        // A client is created, but the token cannot vouch for the e-mail address or mobile number.
        $this->withHeaders($notes)->postJson('/v3/users', $this->newClient('jane.doe@example.test', ['email_verified' => 1, 'mobile_verified' => 1]))
            ->assertOk()->assertJsonPath('data.role', 'user');
        $created = User::where('email', 'jane.doe@example.test')->firstOrFail();
        $this->assertSame('user', $created->role);
        $this->assertFalse((bool) $created->email_verified);
        $this->assertFalse((bool) $created->mobile_verified);

        // An admin's own (unscoped) token keeps the full form.
        $full = $this->bearer($this->issueToken($this->admin));
        $this->withHeaders($full)->postJson('/v3/users', $this->newClient('staff.member@example.test', ['role' => 'admin', 'email_verified' => 1]))
            ->assertOk()->assertJsonPath('data.role', 'admin');
        $this->assertTrue((bool) User::where('email', 'staff.member@example.test')->value('email_verified'));
    }

    public function test_a_client_token_gets_json_403_not_staff_from_staff_endpoints_never_a_redirect(): void
    {
        $client = User::factory()->create(['role' => 'user']);
        $order = Order::factory()->create(['client' => $client->id]);
        $tokens = [
            'scoped' => $this->issueToken($client, HelpdeskScopes::all(), HelpdeskScopes::TOKEN_PREFIX.'Client'),
            'unscoped' => $this->issueToken($client),
        ];

        foreach ($tokens as $kind => $token) {
            foreach (['/v3/users', '/v3/orders', '/v3/order/'.$order->id, '/v3/invoices', '/v3/user/'.$client->id.'/comments'] as $uri) {
                foreach (['application/json', 'text/html'] as $accept) {
                    $this->app['auth']->forgetGuards();
                    $response = $this->withHeaders([...$this->bearer($token), 'Accept' => $accept])->get($uri);
                    $this->assertSame(403, $response->status(), "$kind token, $uri ($accept)");
                    $this->assertSame(['success' => false, 'code' => 'not_staff'], ['success' => $response->json('success'), 'code' => $response->json('code')], "$kind token, $uri ($accept)");
                }
            }
        }
    }

    public function test_unauthenticated_helpdesk_requests_get_401_without_an_accept_header(): void
    {
        $this->get('/v3/helpdesk/ping')->assertStatus(401);
        $this->withHeaders(['Authorization' => 'Bearer not-a-real-token'])->get('/v3/helpdesk/ping')->assertStatus(401);
        $this->get('/v3/organizations')->assertStatus(401);
        $this->getJson('/v3/helpdesk/ping')->assertStatus(401);
    }
}
