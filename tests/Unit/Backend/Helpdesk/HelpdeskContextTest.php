<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Helpdesk;

use App\License\Models\License;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\Payment;
use App\Model\Organization\Organization;
use App\Model\Product\Subscription;
use App\Services\Helpdesk\HelpdeskScopes;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithV3Api;
use Tests\Concerns\WithInstalledApplication;
use Tests\DBTestCase;

class HelpdeskContextTest extends DBTestCase
{
    use InteractsWithV3Api;
    use WithInstalledApplication;

    private User $admin;

    private User $client;

    private string $readToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registerV3Routes();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->client = User::factory()->create(['email' => 'jane.doe@acme-context.test', 'company' => 'Acme Ltd', 'mobile' => '9876543210', 'mobile_code' => '91']);
        $this->readToken = $this->issueToken($this->admin, [HelpdeskScopes::READ], HelpdeskScopes::TOKEN_PREFIX.'Context');
    }

    private function api(string $uri): TestResponse
    {
        return $this->withHeaders($this->bearer($this->readToken))->getJson($uri);
    }

    public function test_customer_context_by_exact_email(): void
    {
        $order = Order::factory()->create(['client' => $this->client->id, 'number' => '93744120', 'serial_key' => 'ABCDEFGHIJKL0025', 'order_status' => 'executed']);
        Subscription::factory()->create(['order_id' => $order->id, 'user_id' => $this->client->id, 'ends_at' => now()->addDays(20)]);
        $invoice = Invoice::factory()->create(['user_id' => $this->client->id, 'grand_total' => '1180.00', 'currency' => 'USD', 'status' => 'pending']);
        DB::table('order_invoice_relations')->insert(['order_id' => $order->id, 'invoice_id' => $invoice->id, 'created_at' => now(), 'updated_at' => now()]);
        Payment::factory()->create(['user_id' => $this->client->id, 'amount' => '10.00', 'payment_status' => 'success']);
        $org = Organization::factory()->create(['name' => 'Acme Ltd']);
        $org->members()->attach($this->client->id, ['role' => 'billing_contact', 'is_primary' => true]);
        $org->externalRefs()->create(['system' => 'faveo', 'external_id' => '1207']);

        $response = $this->api('/v3/helpdesk/customer-context?email=JANE.DOE@acme-context.test')->assertOk();

        $response->assertJsonPath('data.match.by', 'email')
            ->assertJsonPath('data.match.ambiguous', false)
            ->assertJsonPath('data.client.id', $this->client->id)
            ->assertJsonPath('data.client.mobile', '+91 9876543210')
            ->assertJsonPath('data.organizations.0.role', 'billing_contact')
            ->assertJsonPath('data.organizations.0.external_refs.faveo', '1207')
            ->assertJsonPath('data.summary.invoice_count', 1)
            ->assertJsonPath('data.summary.overdue_invoice_count', 1)
            ->assertJsonPath('data.orders.0.number', '93744120')
            ->assertJsonPath('data.orders.0.licence_code_masked', 'XXXX-XXXX-XXXX-0025')
            ->assertJsonPath('data.orders.0.subscription.expiring', true)
            ->assertJsonPath('data.invoices.0.status', 'pending')
            ->assertJsonPath('data.invoices.0.balance', '1180.00')
            ->assertJsonPath('data.invoices.0.order_numbers', ['93744120'])
            ->assertJsonPath('data.invoices.0.due_at', null)
            ->assertJsonStructure(['data' => ['invoices' => [['id', 'number', 'date', 'status', 'grand_total', 'paid', 'balance', 'currency', 'due_at', 'updated_at', 'links']]]])
            ->assertJsonPath('data.payments.0.amount', '10.00')
            ->assertJsonPath('data.has_more.orders', false);
        $this->assertStringNotContainsString('ABCDEFGHIJKL0025', (string) $response->getContent());
        $this->assertStringContainsString('/admin/users/'.$this->client->id, (string) $response->json('data.client.links.admin_url'));
    }

    public function test_not_found_is_an_empty_200_and_one_key_is_required(): void
    {
        $this->api('/v3/helpdesk/customer-context?email=nobody@acme-context.test')->assertOk()
            ->assertExactJson(['success' => true, 'data' => ['match' => null, 'client' => null]]);
        $this->api('/v3/helpdesk/customer-context')->assertStatus(412);
        $this->api('/v3/helpdesk/customer-context?email=a@b.test&client_id=1')->assertStatus(412);
    }

    public function test_staff_are_never_returned_and_suspended_clients_are_flagged(): void
    {
        $this->api('/v3/helpdesk/customer-context?email='.urlencode($this->admin->email))->assertOk()->assertJsonPath('data.client', null);

        $this->client->delete();
        $suspendedList = url('admin/users/suspended?search='.urlencode((string) $this->client->email));
        // A suspended client has no profile page: their admin link opens the suspended list.
        $this->api('/v3/helpdesk/customer-context?client_id='.$this->client->id)->assertOk()
            ->assertJsonPath('data.client.suspended', true)
            ->assertJsonPath('data.client.links.admin_url', $suspendedList);
        $this->api('/v3/helpdesk/search?q='.urlencode((string) $this->client->email))->assertOk()
            ->assertJsonPath('data.results.0.suspended', true)
            ->assertJsonPath('data.results.0.links.admin_url', $suspendedList);
    }

    public function test_mobile_lookup_reports_ambiguity(): void
    {
        $this->api('/v3/helpdesk/customer-context?mobile=%2B91 98765 43210')->assertOk()->assertJsonPath('data.client.id', $this->client->id);

        User::factory()->create(['mobile' => '919876543210', 'mobile_code' => '']);
        $this->api('/v3/helpdesk/customer-context?mobile=919876543210')->assertOk()
            ->assertJsonPath('data.match.ambiguous', true)
            ->assertJsonPath('data.client', null)
            ->assertJsonCount(2, 'data.candidates');
    }

    public function test_limits_and_inactive_orders(): void
    {
        foreach (range(1, 3) as $i) {
            $order = Order::factory()->create(['client' => $this->client->id, 'order_status' => 'executed']);
            Subscription::factory()->create(['order_id' => $order->id, 'user_id' => $this->client->id, 'ends_at' => now()->addDays(10 * $i)]);
        }
        $expired = Order::factory()->create(['client' => $this->client->id, 'order_status' => 'executed']);
        Subscription::factory()->create(['order_id' => $expired->id, 'user_id' => $this->client->id, 'ends_at' => now()->subYear()]);

        $this->api('/v3/helpdesk/customer-context?client_id='.$this->client->id.'&orders_limit=2')->assertOk()
            ->assertJsonCount(2, 'data.orders')->assertJsonPath('data.has_more.orders', true);
        $all = $this->api('/v3/helpdesk/customer-context?client_id='.$this->client->id.'&orders_limit=25&include_inactive_orders=1')->assertOk();
        $this->assertCount(4, $all->json('data.orders'));
        $this->api('/v3/helpdesk/customer-context?client_id='.$this->client->id.'&orders_limit=26')->assertStatus(412);
    }

    public function test_query_count_does_not_grow_with_orders(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->api('/v3/helpdesk/customer-context?client_id='.$this->client->id.'&orders_limit=25&include_inactive_orders=1')->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        Order::factory()->count(2)->create(['client' => $this->client->id]);
        $few = $count();
        Order::factory()->count(8)->create(['client' => $this->client->id]);
        $many = $count();

        // Per-order Gate checks may run a query each; everything else must be eager-loaded.
        $this->assertLessThanOrEqual($few + 8 * 2, $many);
    }

    public function test_invoices_marked_paid_without_allocations_read_as_paid_and_empty_refs_stay_an_object(): void
    {
        Invoice::factory()->create(['user_id' => $this->client->id, 'grand_total' => '236.00', 'currency' => 'USD', 'status' => 'success']);
        Invoice::factory()->create(['user_id' => $this->client->id, 'grand_total' => '50.00', 'currency' => 'USD', 'status' => 'pending']);
        $org = Organization::factory()->create(['name' => 'Acme Ltd']);
        $org->members()->attach($this->client->id, ['role' => 'member', 'is_primary' => true]);

        $response = $this->api('/v3/helpdesk/customer-context?email=jane.doe@acme-context.test')->assertOk();

        $response->assertJsonPath('data.summary.invoice_total', '286.00')
            ->assertJsonPath('data.summary.amount_paid', '236.00')
            ->assertJsonPath('data.summary.balance', '50.00');
        $settled = collect($response->json('data.invoices'))->firstWhere('status', 'success');
        $this->assertSame(['236.00', '0.00'], [$settled['paid'], $settled['balance']]);

        // external_refs is a {system: id} map: an organisation with no links sends {}, not [].
        $this->assertStringContainsString('"external_refs":{}', (string) $response->getContent());
        $this->assertStringNotContainsString('"external_refs":[]', (string) $response->getContent());
    }

    public function test_organization_context_by_id_and_external_ref(): void
    {
        $org = Organization::factory()->create(['name' => 'Acme Ltd']);
        $org->domains()->create(['domain' => 'acme-context.test']);
        $org->externalRefs()->create(['system' => 'faveo', 'external_id' => '1207']);
        $org->members()->attach($this->client->id, ['role' => 'owner']);
        Invoice::factory()->create(['user_id' => $this->client->id, 'grand_total' => '50.00', 'currency' => 'USD']);

        $this->api('/v3/helpdesk/organization-context?external_system=faveo&external_id=1207')->assertOk()
            ->assertJsonPath('data.match.by', 'external_ref')
            ->assertJsonPath('data.organization.id', $org->id)
            ->assertJsonPath('data.organization.domains', ['acme-context.test'])
            ->assertJsonPath('data.members.0.email', 'jane.doe@acme-context.test')
            ->assertJsonPath('data.summary.invoice_count', 1)
            ->assertJsonPath('data.invoices.0.client.id', $this->client->id);

        $this->api('/v3/helpdesk/organization-context?organization_id='.$org->id)->assertOk()->assertJsonPath('data.match.by', 'organization_id');
        $this->api('/v3/helpdesk/organization-context?external_id=999')->assertOk()->assertJsonPath('data.organization', null);
        // Another spelling of the Helpdesk system names the same link.
        $this->api('/v3/helpdesk/organization-context?external_system=faveo_helpdesk&external_id=1207')->assertOk()->assertJsonPath('data.organization.id', $org->id);
        $this->api('/v3/helpdesk/organization-context')->assertStatus(412);
    }

    public function test_search_detects_order_invoice_licence_email_domain_and_name(): void
    {
        $order = Order::factory()->create(['client' => $this->client->id, 'number' => '55500011']);
        $invoice = Invoice::factory()->create(['user_id' => $this->client->id, 'number' => 'INV-SEARCH-1']);
        License::create(['license_code' => 'LICSEARCH0000025', 'license_order_number' => '55500011', 'license_domain' => 'helpdesk.acme-context.test', 'product_id' => $order->product]);
        $org = Organization::factory()->create(['name' => 'Acme Context Group']);
        $org->domains()->create(['domain' => 'acme-context.test']);

        $this->api('/v3/helpdesk/search?q=55500011')->assertOk()->assertJsonPath('data.results.0.type', 'order')->assertJsonPath('data.results.0.id', $order->id);
        $this->api('/v3/helpdesk/search?q=INV-SEARCH-1')->assertOk()->assertJsonPath('data.results.0.type', 'invoice')->assertJsonPath('data.results.0.id', $invoice->id);
        // Numbers are shown as "#55500011": typed with the "#", they are still found.
        $this->api('/v3/helpdesk/search?q='.urlencode('#55500011'))->assertOk()->assertJsonPath('data.results.0.type', 'order')->assertJsonPath('data.results.0.id', $order->id);
        $this->api('/v3/helpdesk/search?q='.urlencode('#INV-SEARCH-1'))->assertOk()->assertJsonPath('data.results.0.type', 'invoice')->assertJsonPath('data.results.0.id', $invoice->id);

        $licence = $this->api('/v3/helpdesk/search?q=LICSEARCH0000025')->assertOk()->assertJsonPath('data.results.0.type', 'licence');
        $this->assertStringNotContainsString('LICSEARCH0000025', (string) $licence->getContent());
        $this->assertStringContainsString('XXXX-XXXX-XXXX-', (string) $licence->json('data.results.0.label'));

        $this->api('/v3/helpdesk/search?q=Jane.Doe@acme-context.test')->assertOk()->assertJsonPath('data.results.0.type', 'client');
        $this->api('/v3/helpdesk/search?q=helpdesk.acme-context.test&types=order')->assertOk()->assertJsonPath('data.results.0.id', $order->id);
        $this->api('/v3/helpdesk/search?q=www.acme-context.test&types=organization')->assertOk()->assertJsonPath('data.results.0.id', $org->id);
        $this->api('/v3/helpdesk/search?q=Acme Context&types=organization')->assertOk()->assertJsonPath('data.results.0.type', 'organization');
        $this->api('/v3/helpdesk/search?q=x')->assertStatus(412);
    }

    public function test_search_shows_an_invoice_amount_and_status_as_the_invoice_page_does(): void
    {
        Invoice::factory()->create(['user_id' => $this->client->id, 'number' => 'INV-LABEL-1', 'grand_total' => '1500.00', 'currency' => 'INR', 'status' => 'pending']);

        $label = (string) $this->api('/v3/helpdesk/search?q=INV-LABEL-1&types=invoice')->assertOk()->json('data.results.0.label');

        $this->assertSame('#INV-LABEL-1 · ₹1,500.00 · Pending', $label);
    }

    public function test_name_search_matches_any_word_and_lists_names_that_start_with_it_first(): void
    {
        $jane = User::factory()->create(['role' => 'user', 'first_name' => 'Jane', 'last_name' => 'Wordsearch', 'email' => 'jane@wordsearch-one.test', 'company' => 'Example Traders']);
        $starts = Organization::factory()->create(['name' => 'Wordsearch Holdings']);
        $middle = Organization::factory()->create(['name' => 'Acme Wordsearch Ltd']);
        Organization::factory()->create(['name' => 'Acmewordsearch Ltd']);

        // A surname (or any later word) finds the client, not only the start of the full name.
        $clients = $this->api('/v3/helpdesk/search?q=wordsearch&types=client')->assertOk()->json('data.results');
        $this->assertSame([$jane->id], array_column($clients, 'id'));

        // Later words of an organisation name match; names starting with the text come first; a
        // match inside a word does not count.
        $orgs = $this->api('/v3/helpdesk/search?q=Wordsearch&types=organization')->assertOk()->json('data.results');
        $this->assertSame([$starts->id, $middle->id], array_column($orgs, 'id'));

        // A company's later word finds the client too, and "%" is a literal character.
        $this->assertSame([$jane->id], array_column($this->api('/v3/helpdesk/search?q=Traders&types=client')->assertOk()->json('data.results'), 'id'));
        $this->assertSame([], $this->api('/v3/helpdesk/search?q='.urlencode('%ordsearch').'&types=client,organization')->assertOk()->json('data.results'));
    }

    public function test_pdf_link_is_signed_and_expires(): void
    {
        $invoice = Invoice::factory()->create(['user_id' => $this->client->id]);

        $url = (string) $this->api('/v3/helpdesk/invoices/'.$invoice->id.'/pdf-link')->assertOk()->json('data.url');

        $this->assertStringContainsString('/helpdesk/invoice-pdf/'.$invoice->id, $url);
        // An unknown invoice is a 404 with the documented code, like every other Helpdesk 404.
        $this->api('/v3/helpdesk/invoices/987654321/pdf-link')->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->assertStringNotContainsString('/v3/', $url);
        $this->assertTrue(URL::hasValidSignature(Request::create($url)));

        $tampered = str_replace('invoice-pdf/'.$invoice->id, 'invoice-pdf/'.($invoice->id + 1), $url);
        $this->app['auth']->forgetGuards();
        $this->api(parse_url($tampered, PHP_URL_PATH).'?'.parse_url($tampered, PHP_URL_QUERY))->assertForbidden();

        $this->travel(6)->minutes();
        $this->assertFalse(URL::hasValidSignature(Request::create($url)));
    }

    public function test_context_needs_read_scope_and_staff(): void
    {
        $notes = $this->issueToken($this->admin, [HelpdeskScopes::NOTES], HelpdeskScopes::TOKEN_PREFIX.'Notes');
        $this->withHeaders($this->bearer($notes))->getJson('/v3/helpdesk/customer-context?client_id=1')->assertForbidden();

        $clientToken = $this->issueToken($this->client, [HelpdeskScopes::READ], HelpdeskScopes::TOKEN_PREFIX.'Client');
        $status = $this->withHeaders($this->bearer($clientToken))->getJson('/v3/helpdesk/customer-context?client_id='.$this->client->id)->status();
        $this->assertContains($status, [302, 401, 403]);
    }
}
