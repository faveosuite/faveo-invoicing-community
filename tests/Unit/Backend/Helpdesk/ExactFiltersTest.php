<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Helpdesk;

use App\Comment;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Organization\Organization;
use App\Model\Product\Subscription;
use App\Services\Helpdesk\HelpdeskScopes;
use App\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithV3Api;
use Tests\Concerns\WithInstalledApplication;
use Tests\DBTestCase;

/**
 * Backwards-compatible exact filters on users / orders / invoices, list masking and note meta.
 */
class ExactFiltersTest extends DBTestCase
{
    use InteractsWithV3Api;
    use WithInstalledApplication;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($this->admin);
    }

    public function test_users_exact_email_is_case_insensitive_and_search_query_is_unchanged(): void
    {
        $jane = User::factory()->create(['email' => 'jane.doe@acme-filters.test']);
        User::factory()->create(['email' => 'jane.doe.other@acme-filters.test']);

        $this->getJson('/users?email=JANE.DOE@acme-filters.test')->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.id', $jane->id);
        // The substring search still matches both.
        $this->getJson('/users?search-query=jane.doe')->assertOk()->assertJsonPath('data.total', 2);
    }

    public function test_users_exact_email_can_include_suspended_clients(): void
    {
        $gone = User::factory()->create(['email' => 'gone@acme-filters.test']);
        $gone->delete();

        $this->getJson('/users?email=gone@acme-filters.test')->assertOk()->assertJsonPath('data.total', 0);
        $response = $this->getJson('/users?email=gone@acme-filters.test&with_trashed=1')->assertOk()->assertJsonPath('data.total', 1);
        $this->assertNotNull($response->json('data.data.0.deleted_at'));
    }

    public function test_users_by_email_domain_mobile_and_organisation(): void
    {
        $a = User::factory()->create(['email' => 'a@globex-filters.test', 'mobile' => '98765 43210', 'mobile_code' => '91']);
        $b = User::factory()->create(['email' => 'b@globex-filters.test', 'mobile' => '1234567']);
        User::factory()->create(['email' => 'c@other-filters.test']);
        $org = Organization::factory()->create();
        $org->members()->attach($b->id);

        $this->getJson('/users?email_domain=www.Globex-Filters.test')->assertOk()->assertJsonPath('data.total', 2);
        $this->getJson('/users?mobile=%2B91 98765-43210')->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.id', $a->id);
        $this->getJson('/users?mobile=9876543210')->assertOk()->assertJsonPath('data.data.0.id', $a->id);
        $this->getJson('/users?mobile=12')->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson('/users?organization_id='.$org->id)->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.id', $b->id);
    }

    public function test_orders_exact_number_organisation_subscription_and_masked_licence(): void
    {
        $client = User::factory()->create();
        $order = Order::factory()->create(['client' => $client->id, 'number' => '93744120', 'serial_key' => 'ABCDEFGHIJKL0025']);
        Order::factory()->create(['number' => '937441201']);
        Subscription::factory()->create(['order_id' => $order->id, 'user_id' => $client->id, 'ends_at' => now()->addDays(10)]);
        $org = Organization::factory()->create();
        $org->members()->attach($client->id);

        $row = $this->getJson('/orders?order_no_exact=93744120')->assertOk()->assertJsonPath('data.total', 1)->json('data.data.0');
        $this->assertSame('XXXX-XXXX-XXXX-0025', $row['licence_code_masked']);
        $this->assertArrayNotHasKey('subscription', $row);
        $this->assertStringNotContainsString('ABCDEFGHIJKL0025', (string) json_encode($row));

        $this->getJson('/orders?organization_id='.$org->id)->assertOk()->assertJsonPath('data.total', 1);
        $withSub = $this->getJson('/orders?order_no=93744120&include=subscription')->assertOk()->json('data.data.0.subscription');
        $this->assertTrue($withSub['expiring']);
        $this->assertContains($withSub['days_left'], [9, 10]);
        $this->assertArrayHasKey('auto_renew_state', $withSub);
    }

    public function test_invoices_exact_number_organisation_and_updated_since(): void
    {
        $client = User::factory()->create();
        $recent = Invoice::factory()->create(['user_id' => $client->id, 'number' => 'INV-2026-0331']);
        $old = Invoice::factory()->create(['number' => 'INV-2026-03310']);
        DB::table('invoices')->where('id', $old->id)->update(['updated_at' => now()->subDays(10)]);
        $org = Organization::factory()->create();
        $org->members()->attach($client->id);

        $this->getJson('/invoices?invoice_no_exact=INV-2026-0331')->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.id', $recent->id);
        $this->getJson('/invoices?organization_id='.$org->id)->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson('/invoices?client='.$client->id)->assertOk()->assertJsonPath('data.total', 1);
        $since = $this->getJson('/invoices?updated_since='.urlencode(now()->subDay()->toIso8601String()).'&search-query=INV-2026-0331')->assertOk();
        $this->assertSame([$recent->id], collect($since->json('data.data'))->pluck('id')->all());
        $this->getJson('/invoices?updated_since=not-a-date')->assertStatus(412)->assertJsonStructure(['message' => ['updated_since']]);
    }

    public function test_a_deleted_organisation_filters_to_nobody_on_users_orders_and_invoices(): void
    {
        $client = User::factory()->create(['email' => 'former.member@acme-filters.test']);
        Order::factory()->create(['client' => $client->id]);
        Invoice::factory()->create(['user_id' => $client->id]);
        $org = Organization::factory()->create(['name' => 'Acme Ltd']);
        $org->members()->attach($client->id);
        $org->delete();

        // Soft delete keeps the membership rows; the filter must still behave as for an unknown id.
        $this->assertTrue(DB::table('organization_user')->where('organization_id', $org->id)->exists());
        $this->getJson('/users?organization_id='.$org->id)->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson('/orders?organization_id='.$org->id)->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson('/invoices?organization_id='.$org->id)->assertOk()->assertJsonPath('data.total', 0);

        $org->restore();
        $this->getJson('/users?organization_id='.$org->id)->assertOk()->assertJsonPath('data.total', 1);
    }

    public function test_existing_list_shapes_keep_their_keys(): void
    {
        $client = User::factory()->create();
        Order::factory()->create(['client' => $client->id]);
        Invoice::factory()->create(['user_id' => $client->id]);

        $order = $this->getJson('/orders?client='.$client->id)->assertOk()->json('data.data.0');
        foreach (['id', 'number', 'order_status', 'product_name', 'plan', 'versions', 'agents', 'installed', 'order_date', 'update_ends_at', 'can_renew', 'user'] as $key) {
            $this->assertArrayHasKey($key, $order);
        }
        $invoice = $this->getJson('/invoices?name=')->assertOk()->json('data.data.0');
        foreach (['id', 'user', 'number', 'products', 'created_at', 'grand_total', 'status', 'is_executed', 'type'] as $key) {
            $this->assertArrayHasKey($key, $invoice);
        }
        $user = $this->getJson('/users?search-query='.urlencode($client->email))->assertOk()->json('data.data.0');
        $this->assertSame(['id', 'first_name', 'last_name', 'email', 'mobile', 'mobile_code', 'country', 'created_at', 'email_verified', 'mobile_verified', 'is_2fa_enabled'], array_keys($user));
    }

    public function test_notes_store_source_and_reference(): void
    {
        $client = User::factory()->create();

        // A link that is not http(s) is refused (412), not dropped without a word.
        foreach (['javascript:alert(1)', 'ftp://files.example.test/x', 'not a url', 'https://desk.example.test/'.str_repeat('a', 520)] as $bad) {
            $this->postJson("/user/{$client->id}/comments", ['description' => 'Refused', 'reference_url' => $bad])
                ->assertStatus(412)->assertJsonStructure(['message' => ['reference_url']]);
        }
        $this->assertSame(0, Comment::where('user_id', $client->id)->count());

        $this->postJson("/user/{$client->id}/comments", [
            'description' => 'Customer asked for a refund',
            'source' => 'faveo_helpdesk',
            'reference' => 'Ticket #123',
            'reference_url' => 'https://desk.example.test/tickets/123',
        ])->assertOk()->assertJsonPath('data.meta', ['source' => 'faveo_helpdesk', 'reference' => 'Ticket #123', 'reference_url' => 'https://desk.example.test/tickets/123']);

        $this->postJson("/user/{$client->id}/comments", ['description' => 'Plain note'])->assertOk()->assertJsonPath('data.meta', null);

        $this->getJson("/user/{$client->id}/comments")->assertOk()->assertJsonFragment(['reference' => 'Ticket #123']);
        $this->assertSame(2, Comment::where('user_id', $client->id)->count());
    }

    public function test_scoped_token_uses_the_exact_filters(): void
    {
        $this->registerV3Routes();
        $jane = User::factory()->create(['email' => 'token@acme-filters.test']);
        $token = $this->issueToken($this->admin, [HelpdeskScopes::READ], HelpdeskScopes::TOKEN_PREFIX.'Filters');

        $this->withHeaders($this->bearer($token))->getJson('/v3/users?email=token@acme-filters.test')
            ->assertOk()->assertJsonPath('data.data.0.id', $jane->id);
    }
}
