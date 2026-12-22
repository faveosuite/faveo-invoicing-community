<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Organization;

use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Organization\Organization;
use App\User;
use Tests\Concerns\WithInstalledApplication;
use Tests\DBTestCase;

/**
 * Where staff see a client's organisation outside the organisation pages: the client list (rows and
 * filter), and the admin search box (organisations by name or domain).
 */
class OrganizationLinksTest extends DBTestCase
{
    use WithInstalledApplication;

    private User $admin;

    private User $jane;

    private User $john;

    private Organization $acme;

    private Organization $globex;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->jane = User::factory()->create(['role' => 'user', 'email' => 'jane@qwertylinks.test', 'first_name' => 'Jane', 'last_name' => 'Linkstest']);
        $this->john = User::factory()->create(['role' => 'user', 'email' => 'john@qwertylinks.test', 'first_name' => 'John', 'last_name' => 'Linkstest']);
        $this->acme = Organization::factory()->create(['name' => 'Qwerty Acme Ltd']);
        $this->acme->domains()->create(['domain' => 'qwertylinks.test']);
        $this->globex = Organization::factory()->create(['name' => 'Qwerty Globex']);
        $this->acme->members()->attach($this->jane->id, ['role' => 'owner', 'is_primary' => true]);
        $this->globex->members()->attach($this->jane->id, ['role' => 'member', 'is_primary' => false]);
    }

    public function test_client_list_rows_carry_their_organisations_primary_first(): void
    {
        $this->actingAs($this->admin);

        $rows = collect($this->getJson('/users?search-query=Linkstest&limit=50&with_organizations=1')->assertOk()->json('data.data'))->keyBy('id');

        $this->assertSame([
            ['id' => $this->acme->id, 'name' => 'Qwerty Acme Ltd', 'is_primary' => true],
            ['id' => $this->globex->id, 'name' => 'Qwerty Globex', 'is_primary' => false],
        ], $rows[$this->jane->id]['organizations']);
        $this->assertSame([], $rows[$this->john->id]['organizations']);

        // Without asking, the list keeps its existing shape (integrations rely on it).
        $plain = $this->getJson('/users?search-query=Linkstest')->assertOk()->json('data.data.0');
        $this->assertArrayNotHasKey('organizations', $plain);
    }

    public function test_deleted_organisations_are_left_out_of_the_client_list(): void
    {
        $this->actingAs($this->admin);
        $this->globex->delete();

        $row = collect($this->getJson('/users?search-query=Linkstest&with_organizations=1')->assertOk()->json('data.data'))->firstWhere('id', $this->jane->id);

        $this->assertSame(['Qwerty Acme Ltd'], array_column($row['organizations'], 'name'));
    }

    public function test_client_list_filters_by_organisation(): void
    {
        $this->actingAs($this->admin);

        $ids = collect($this->getJson("/users?organization_id={$this->acme->id}&limit=50")->assertOk()->json('data.data'))->pluck('id')->all();

        $this->assertSame([$this->jane->id], $ids);
    }

    public function test_admin_search_finds_organisations_by_name_and_domain(): void
    {
        $this->actingAs($this->admin);

        $byName = $this->getJson('/admin-search?q=Qwerty Ac')->assertOk()->json('data.results');
        $this->assertContains(['type' => 'organization', 'id' => $this->acme->id, 'label' => 'Qwerty Acme Ltd (qwertylinks.test)', 'path' => '/organizations/'.$this->acme->id], $byName);

        $byDomain = collect($this->getJson('/admin-search?q=qwertylinks.test')->assertOk()->json('data.results'));
        $this->assertSame('/organizations/'.$this->acme->id, $byDomain->firstWhere('type', 'organization')['path']);

        // Listed before clients whose company starts the same way, however many there are.
        foreach (range(1, 16) as $i) {
            User::factory()->create(['role' => 'user', 'company' => 'Qwerty Acme Ltd', 'email' => "staff{$i}@elsewhere-qwerty.test"]);
        }
        $this->assertSame(['type' => 'organization', 'id' => $this->acme->id], array_intersect_key($this->getJson('/admin-search?q=Qwerty Acme')->assertOk()->json('data.results.0'), ['type' => 1, 'id' => 1]));

        // A domain prefix finds it too.
        $byPrefix = collect($this->getJson('/admin-search?q=qwertylink')->assertOk()->json('data.results'));
        $this->assertTrue($byPrefix->contains(fn (array $r): bool => $r['type'] === 'organization' && $r['id'] === $this->acme->id));
    }

    public function test_admin_search_finds_clients_orders_and_invoices_with_admin_paths(): void
    {
        $this->actingAs($this->admin);
        $order = Order::factory()->create(['client' => $this->jane->id, 'number' => 98765431]);
        // Order numbers are integers: a word must never match an order numbered 0.
        Order::factory()->create(['client' => $this->john->id, 'number' => 0]);
        $invoice = Invoice::factory()->create(['user_id' => $this->jane->id, 'number' => 'QWLINK-INV-1']);

        $this->getJson('/admin-search?q=jane@qwertylinks.test')->assertOk()
            ->assertJsonPath('data.results.0.type', 'client')
            ->assertJsonPath('data.results.0.path', '/users/'.$this->jane->id);
        $this->getJson('/admin-search?q=98765431')->assertOk()->assertJsonPath('data.results.0.path', '/orders/'.$order->id);
        $this->getJson('/admin-search?q=QWLINK-INV-1')->assertOk()->assertJsonPath('data.results.0.path', '/invoices/'.$invoice->id);
        // Typed as the app shows them ("#98765431"), numbers are still found.
        $this->getJson('/admin-search?q='.urlencode('#98765431'))->assertOk()->assertJsonPath('data.results.0.path', '/orders/'.$order->id);
        $this->getJson('/admin-search?q='.urlencode('#QWLINK-INV-1'))->assertOk()->assertJsonPath('data.results.0.path', '/invoices/'.$invoice->id);
        $this->getJson('/admin-search?q=a')->assertStatus(412);
    }

    public function test_a_suspended_client_is_labelled_and_opens_the_suspended_list(): void
    {
        $this->actingAs($this->admin);
        $this->john->delete();

        // A suspended client has no profile page (users/{id} is a 404): the result says so and
        // links to the suspended list filtered to their address.
        $this->getJson('/admin-search?q=john@qwertylinks.test')->assertOk()
            ->assertJsonPath('data.results.0.type', 'client')
            ->assertJsonPath('data.results.0.id', $this->john->id)
            ->assertJsonPath('data.results.0.suspended', true)
            ->assertJsonPath('data.results.0.path', '/users/suspended?search=john%40qwertylinks.test');

        $this->getJson('/admin-search?q=jane@qwertylinks.test')->assertOk()
            ->assertJsonPath('data.results.0.suspended', false)
            ->assertJsonPath('data.results.0.path', '/users/'.$this->jane->id);
    }

    public function test_clients_cannot_use_the_admin_search(): void
    {
        $this->actingAs($this->jane);

        $response = $this->getJson('/admin-search?q=Qwerty');

        $this->assertNotSame(200, $response->status());
        $this->assertStringNotContainsString('Qwerty Acme Ltd', (string) $response->getContent());
    }
}
