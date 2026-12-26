<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Helpdesk;

use App\Comment;
use App\Model\License\LicensePermission;
use App\Model\License\LicenseType;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Organization\Organization;
use App\Model\Organization\OrganizationLinkDismissal;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\Helpdesk\HelpdeskScopes;
use App\Services\Organization\OrganizationMatcher;
use App\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\InteractsWithV3Api;
use Tests\Concerns\WithInstalledApplication;
use Tests\DBTestCase;

/**
 * Faveo Helpdesk joint QA round 1, on the Faveo Invoicing side: an unlinked organisation is not
 * offered for that helpdesk organisation again (and an organisation linked elsewhere is never taken
 * by a domain match), an agent's re-link moves the link, the helpdesk lists page, an order says which
 * dates can be extended and Extend says which moved, staff accounts are left out of client lookups,
 * and a note from the helpdesk names the agent who wrote it.
 */
class JointRoundOneTest extends DBTestCase
{
    use InteractsWithV3Api;
    use WithInstalledApplication;

    private User $admin;

    private User $client;

    private string $helpdeskToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registerV3Routes();
        $this->admin = User::factory()->create(['role' => 'admin', 'first_name' => 'Local', 'last_name' => 'Admin']);
        $this->client = User::factory()->create(['role' => 'user', 'email' => 'jane.doe@jr1-acme.test']);
        $this->helpdeskToken = $this->issueToken($this->admin, [HelpdeskScopes::READ, HelpdeskScopes::NOTES, HelpdeskScopes::SUBSCRIPTIONS, HelpdeskScopes::ORGANIZATIONS_READ, HelpdeskScopes::ORGANIZATIONS_WRITE],
            HelpdeskScopes::TOKEN_PREFIX.'JR1');
    }

    private function api(string $method, string $uri, array $body = []): TestResponse
    {
        $headers = $this->bearer($this->helpdeskToken) + [
            'Idempotency-Key' => (string) Str::uuid(),
            'X-Faveo-Agent' => json_encode(['id' => 30, 'name' => 'Orchestration QA', 'email' => 'orch.qa@helpdesk.example.test']),
        ];

        return $this->withHeaders($headers)->json($method, $uri, $body);
    }

    /** @return array<string, mixed> */
    private function match(string $faveoId, array $domains = ['jr1-acme.test']): array
    {
        return app(OrganizationMatcher::class)->match(['key' => $faveoId, 'external_id' => $faveoId, 'domains' => $domains]);
    }

    public function test_an_unlinked_organisation_is_not_offered_for_that_helpdesk_organisation_again(): void
    {
        $acme = Organization::factory()->create(['name' => 'Acme JR1']);
        $acme->domains()->create(['domain' => 'jr1-acme.test']);
        $this->api('PUT', "/v3/organizations/{$acme->id}/external-refs/faveo", ['external_id' => '19'])->assertOk();

        $this->api('DELETE', "/v3/organizations/{$acme->id}/external-refs/faveo")->assertOk();

        $this->assertSame([$acme->id], OrganizationLinkDismissal::organizationIds('faveo', '19'));
        $this->assertSame('none', $this->match('19')['status'], 'the domain does not link it again');
        $this->assertSame('matched', $this->match('20')['status'], 'another helpdesk organisation can still match it');

        // linking the two again (an agent's choice) is the only thing that undoes it
        $this->api('PUT', "/v3/organizations/{$acme->id}/external-refs/faveo", ['external_id' => '19'])->assertOk();
        $this->assertSame([], OrganizationLinkDismissal::organizationIds('faveo', '19'));
        $this->assertSame(['matched', 'external_ref'], [$this->match('19')['status'], $this->match('19')['matched_by']]);
    }

    public function test_a_relink_moves_the_link_only_when_asked_and_a_domain_match_never_takes_one(): void
    {
        $old = Organization::factory()->create(['name' => 'Acme Round3 Ltd']);
        $new = Organization::factory()->create(['name' => 'Acme R8 Two']);
        $old->domains()->create(['domain' => 'jr1-acme.test']);
        $this->api('PUT', "/v3/organizations/{$old->id}/external-refs/faveo", ['external_id' => '18'])->assertOk();

        $this->api('PUT', "/v3/organizations/{$new->id}/external-refs/faveo", ['external_id' => '18'])->assertStatus(409)->assertJsonPath('code', 'external_ref_taken');
        $this->api('PUT', "/v3/organizations/{$new->id}/external-refs/faveo", ['external_id' => '18', 'replace' => true])->assertOk();

        $this->assertSame([$new->id], $old->newQuery()->whereHas('externalRefs', fn ($q) => $q->where('external_id', '18'))->pluck('id')->all());
        $this->assertSame([$old->id], OrganizationLinkDismissal::organizationIds('faveo', '18'), 'the old one is not it');

        $this->assertSame(['external_ref', $new->id], [$this->match('18')['matched_by'], $this->match('18')['organization']['id']]);
        $this->assertSame(['matched', $old->id], [$this->match('21')['status'], $this->match('21')['organization']['id']], 'the old one is free for other helpdesk organisations');
        // a domain owned by an organisation linked to another helpdesk organisation: only a candidate
        $new->domains()->create(['domain' => 'jr1-new.test']);
        $taken = $this->match('22', ['jr1-new.test']);
        $this->assertSame(['ambiguous', $new->id], [$taken['status'], $taken['candidates'][0]['id']], 'never matched (and linked) away from helpdesk organisation 18');
    }

    public function test_context_lists_page_and_say_which_page_comes_next(): void
    {
        foreach (range(1, 3) as $i) {
            Invoice::factory()->create(['user_id' => $this->client->id, 'number' => '8020610'.$i, 'date' => now()->subDays($i), 'grand_total' => '10.00', 'currency' => 'USD', 'status' => 'pending']);
        }

        $first = $this->api('GET', '/v3/helpdesk/customer-context?client_id='.$this->client->id.'&invoices_limit=2')->assertOk();
        $this->assertSame(['80206101', '80206102'], array_column($first->json('data.invoices'), 'number'));
        $this->assertSame(2, $first->json('data.next_page.invoices'));
        $this->assertNull($first->json('data.next_page.orders'));

        $second = $this->api('GET', '/v3/helpdesk/customer-context?client_id='.$this->client->id.'&invoices_limit=2&invoices_page=2')->assertOk();
        $this->assertSame(['80206103'], array_column($second->json('data.invoices'), 'number'));
        $this->assertNull($second->json('data.next_page.invoices'));
        $this->api('GET', '/v3/helpdesk/customer-context?client_id='.$this->client->id.'&invoices_page=0')->assertStatus(412);
    }

    public function test_an_order_says_which_dates_can_be_extended_and_extend_says_which_moved(): void
    {
        $type = LicenseType::factory()->create();
        $type->permissions()->attach(LicensePermission::firstOrCreate(['permissions' => 'Generate License Expiry Date'])->id);
        $product = Product::factory()->create(['type' => $type->id]);
        $order = Order::factory()->create(['product' => $product->id, 'client' => $this->client->id, 'order_status' => 'executed']);
        Subscription::factory()->create(['order_id' => $order->id, 'product_id' => $product->id, 'user_id' => $this->client->id, 'is_deleted' => 0, 'ends_at' => now()->addDays(20)]);

        $this->api('GET', '/v3/helpdesk/customer-context?client_id='.$this->client->id)->assertOk()
            ->assertJsonPath('data.orders.0.subscription.extendable', ['ends_at']);

        $done = $this->api('POST', "/v3/helpdesk/orders/{$order->id}/extend", ['days' => 5, 'fields' => ['ends_at']])->assertOk();
        $this->assertSame(['ends_at'], array_keys((array) $done->json('data.dates')));
    }

    public function test_client_lookups_can_leave_out_staff_accounts(): void
    {
        User::factory()->create(['role' => 'admin', 'email' => 'staff@jr1-acme.test']);

        $this->api('GET', '/v3/users?email=staff@jr1-acme.test')->assertOk()->assertJsonCount(1, 'data.data');
        $this->api('GET', '/v3/users?email=staff@jr1-acme.test&clients_only=1')->assertOk()->assertJsonCount(0, 'data.data');
        $this->api('GET', '/v3/users?email=jane.doe@jr1-acme.test&clients_only=1')->assertOk()->assertJsonPath('data.data.0.id', $this->client->id);
    }

    public function test_a_note_from_the_helpdesk_names_the_agent_who_wrote_it(): void
    {
        $saved = $this->api('POST', "/v3/user/{$this->client->id}/comments", ['description' => 'Wants an invoice in EUR', 'source' => 'faveo_helpdesk'])->assertOk();

        $this->assertSame('Orchestration QA (helpdesk, via Local Admin)', $saved->json('data.author'));
        $comment = Comment::query()->findOrFail($saved->json('data.id'));
        $this->assertSame(['id' => 30, 'name' => 'Orchestration QA', 'email' => 'orch.qa@helpdesk.example.test'], $comment->meta['agent'] ?? null);
        $this->assertSame('Orchestration QA (helpdesk, via Local Admin)', collect($this->api('GET', "/v3/user/{$this->client->id}/comments")->json('data'))->firstWhere('id', $comment->id)['author']);
        $audit = Activity::query()->where('log_name', 'helpdesk')->latest('id')->firstOrFail();
        $properties = $audit->properties?->toArray() ?? [];
        $this->assertSame(['note_added', 'Orchestration QA'], [$properties['action'] ?? null, $properties['agent']['name'] ?? null]);

        // an admin in Faveo Invoicing itself is the author, whatever header comes along
        $this->actingAs($this->admin);
        $own = $this->withHeaders(['X-Faveo-Agent' => json_encode(['name' => 'Someone Else'])])->postJson("/user/{$this->client->id}/comments", ['description' => 'Own note'])->assertOk();
        $this->assertSame(['Local Admin', null], [$own->json('data.author'), $own->json('data.meta')]);
    }
}
