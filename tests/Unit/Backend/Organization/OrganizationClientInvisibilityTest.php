<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Organization;

use App\Http\Controllers\LanguageController;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Organization\Organization;
use App\Services\Helpdesk\HelpdeskScopes;
use App\User;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\InteractsWithV3Api;
use Tests\Concerns\WithInstalledApplication;
use Tests\DBTestCase;

/**
 * Organisations are staff-only: clients never see them in any route, payload, translation or page.
 */
class OrganizationClientInvisibilityTest extends DBTestCase
{
    use InteractsWithV3Api;
    use WithInstalledApplication;

    private const ORG_NAME = 'Zyxwvut Holdings';

    private User $client;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = User::factory()->create(['role' => 'user', 'email' => 'member@zyxwvut.test', 'company' => 'Client Co']);
        $this->org = Organization::factory()->create(['name' => self::ORG_NAME, 'notes' => 'internal-note-zyx']);
        $this->org->domains()->create(['domain' => 'zyxwvut.test']);
        $this->org->externalRefs()->create(['system' => 'faveo', 'external_id' => '424242']);
        $this->org->members()->attach($this->client->id, ['role' => 'owner', 'is_primary' => true]);
    }

    public function test_client_panel_responses_never_mention_organisations(): void
    {
        $order = Order::factory()->create(['client' => $this->client->id]);
        $invoice = Invoice::factory()->create(['user_id' => $this->client->id]);
        $this->actingAs($this->client);

        $endpoints = [
            '/api/user',
            '/client-dashboard-details',
            '/get-my-profile',
            '/get-my-invoices',
            '/get-credit-balance',
            '/get-my-orders',
            '/get-my-order/'.$order->id,
            '/get-my-invoices/'.$order->id.'/'.$this->client->id,
            '/get-my-installations/'.$order->id,
            '/invoice/'.$invoice->id,
        ];

        foreach ($endpoints as $uri) {
            $response = $this->getJson($uri);
            $this->assertLessThan(500, $response->status(), $uri.' failed: '.$response->getContent());
            $this->assertNoOrganisationData((string) $response->getContent(), $uri);
        }
    }

    public function test_client_translator_has_no_staff_only_groups(): void
    {
        $controller = app(LanguageController::class);

        $clientArray = $this->getPrivateMethod($controller, 'translatorArray', [false]);
        $adminArray = $this->getPrivateMethod($controller, 'translatorArray', [true]);

        foreach (LanguageController::ADMIN_ONLY_GROUPS as $group) {
            $this->assertArrayNotHasKey($group, $clientArray);
        }
        $this->assertArrayHasKey('organizations', $adminArray);
        $this->assertArrayHasKey('message', $clientArray);
    }

    public function test_every_organisation_route_refuses_clients_by_session_and_by_token(): void
    {
        $this->registerV3Routes();
        $routes = collect(RouteFacade::getRoutes()->getRoutes())
            ->filter(fn (Route $route): bool => (bool) preg_match('#^(v3/)?(organizations|organization-suggestions|users/\{id\}/organizations|admin-search)#', $route->uri()));
        $this->assertGreaterThan(20, $routes->count());

        $token = $this->issueToken($this->client, [HelpdeskScopes::ORGANIZATIONS_READ, HelpdeskScopes::ORGANIZATIONS_WRITE], HelpdeskScopes::TOKEN_PREFIX.'Client');
        $legacyToken = $this->issueToken($this->client);

        foreach ($routes as $route) {
            $uri = '/'.str_replace(['{id}', '{userId}', '{system}'], [(string) $this->org->id, (string) $this->client->id, 'faveo'], $route->uri());
            if (str_ends_with($route->uri(), 'admin-search')) {
                $uri .= '?q='.urlencode(self::ORG_NAME);
            }
            $method = collect($route->methods())->reject(fn (string $m): bool => $m === 'HEAD')->first();

            if (str_starts_with($route->uri(), 'v3/')) {
                foreach ([$token, $legacyToken] as $bearer) {
                    $response = $this->withHeaders($this->bearer($bearer))->json($method, $uri, ['name' => 'Hacked', 'user_ids' => [$this->client->id], 'external_id' => '1']);
                    // Machine-to-machine: a JSON 401/403, never a redirect to the client panel.
                    $this->assertContains($response->status(), [401, 403], "$method $uri answered {$response->status()} to a client token");
                    $this->assertFalse($response->json('success') ?? false, $uri);
                    $this->assertNoOrganisationData((string) $response->getContent(), $uri);
                }
            } else {
                $this->app['auth']->forgetGuards();
                $response = $this->actingAs($this->client)->json($method, $uri, ['name' => 'Hacked']);
                $this->assertContains($response->status(), [302, 401, 403], "$method $uri answered {$response->status()} to a client session");
                $this->assertNoOrganisationData((string) $response->getContent(), $uri);
            }
        }

        $this->assertSame(self::ORG_NAME, $this->org->fresh()?->name);
        $this->assertSame(1, $this->org->members()->count());
    }

    public function test_client_token_gets_json_403_from_helpdesk_endpoints_whatever_the_accept_header(): void
    {
        $this->registerV3Routes();
        $legacyToken = $this->issueToken($this->client);
        $scopedToken = $this->issueToken($this->client, HelpdeskScopes::all(), HelpdeskScopes::TOKEN_PREFIX.'Client');

        $uris = [
            '/v3/organizations',
            '/v3/organizations/'.$this->org->id,
            '/v3/users/'.$this->client->id.'/organizations',
            '/v3/helpdesk/ping',
            '/v3/helpdesk/customer-context?email=member@zyxwvut.test',
            '/v3/settings/helpdesk-tokens',
        ];

        foreach ([$legacyToken, $scopedToken] as $bearer) {
            foreach ($uris as $uri) {
                foreach (['application/json', 'text/html'] as $accept) {
                    $this->app['auth']->forgetGuards();
                    $response = $this->withHeaders([...$this->bearer($bearer), 'Accept' => $accept])->get($uri);
                    $response->assertStatus(403);
                    $response->assertJson(['success' => false]);
                    // Token settings accept no Helpdesk scope at all, so a scoped token is refused before the role check.
                    $codes = str_starts_with($uri, '/v3/settings/') && $bearer === $scopedToken ? ['token_scope_insufficient'] : ['not_staff'];
                    $this->assertContains($response->json('code'), $codes, "$uri ($accept)");
                    $this->assertNoOrganisationData((string) $response->getContent(), $uri);
                }
            }
        }
    }

    public function test_client_cannot_list_clients_with_their_organisations(): void
    {
        $this->actingAs($this->client);

        $response = $this->getJson('/users?search-query=zyxwvut&with_organizations=1');

        $this->assertContains($response->status(), [302, 401, 403]);
        $this->assertNoOrganisationData((string) $response->getContent(), '/users');
    }

    public function test_client_panel_navigation_and_pages_never_load_the_admin_organisation_widgets(): void
    {
        $adminOnly = ['OrganizationChips', 'ClientOrganizations', 'UserOrganizationsCard', 'GlobalSearch', 'admin-search'];
        $files = (new Finder)->files()->in(array_filter([
            resource_path('assets/js/pages/client'),
            resource_path('assets/js/themes/porto'),
            resource_path('assets/js/components'),
        ], 'is_dir'))->name(['*.vue', '*.js']);

        foreach ($files as $file) {
            foreach ($adminOnly as $name) {
                $this->assertStringNotContainsString($name, $file->getContents(), $file->getRelativePathname().' uses the staff-only '.$name);
            }
        }
    }

    public function test_user_model_never_serialises_organisations(): void
    {
        $this->assertArrayNotHasKey('organizations', $this->client->fresh()?->toArray() ?? []);
        $this->assertNotContains('organizations', $this->client->getAppends());
    }

    public function test_client_frontend_has_no_organisation_references(): void
    {
        $roots = array_filter([
            resource_path('assets/js/pages/client'),
            resource_path('assets/js/themes/porto'),
        ], 'is_dir');
        $this->assertNotEmpty($roots);

        $files = (new Finder)->files()->in($roots)->name(['*.vue', '*.js']);
        foreach ($files as $file) {
            // The HTML autofill hint autocomplete="organization" (company field) is not our module.
            $contents = str_replace('autocomplete="organization"', '', $file->getContents());
            $this->assertDoesNotMatchRegularExpression('/organi[sz]ation/i', $contents, $file->getRelativePathname().' mentions organisations');
        }

        foreach (glob(resource_path('assets/js/routes/client*')) ?: [] as $path) {
            $contents = is_dir($path) ? '' : (string) file_get_contents($path);
            $this->assertDoesNotMatchRegularExpression('/organi[sz]ation/i', $contents, basename($path));
        }
    }

    private function assertNoOrganisationData(string $content, string $uri): void
    {
        $this->assertStringNotContainsString(self::ORG_NAME, $content, $uri.' leaks the organisation name');
        $this->assertStringNotContainsString('zyxwvut.test"', Str::replace('member@zyxwvut.test', '', $content), $uri.' leaks the organisation domain');
        $this->assertStringNotContainsString('internal-note-zyx', $content, $uri.' leaks organisation notes');
        $this->assertStringNotContainsString('424242', $content, $uri.' leaks the external reference');
        $this->assertDoesNotMatchRegularExpression('/"organi[sz]ations?(_[a-z]+)?"\s*:/i', $content, $uri.' has an organisation field');
    }
}
