<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Helpdesk;

use App\Comment;
use App\Model\Order\Invoice;
use App\Model\Order\UserCreditBalance;
use App\Model\Organization\Organization;
use App\Services\Helpdesk\HelpdeskScopes;
use App\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithV3Api;
use Tests\Concerns\WithInstalledApplication;
use Tests\DBTestCase;

/**
 * Faveo Helpdesk joint QA round 2, on the Faveo Invoicing side: a client's summary never adds up
 * amounts in different currencies, linking an organisation again says it changed nothing (the
 * helpdesk then notes no new "linked automatically"), and a helpdesk token adds notes to clients
 * only, never to a staff account.
 */
class JointRoundTwoTest extends DBTestCase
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
        $this->client = User::factory()->create(['role' => 'user', 'email' => 'jane.doe@jr2-acme.test', 'country' => 'US']);
        $this->helpdeskToken = $this->issueToken($this->admin, [HelpdeskScopes::READ, HelpdeskScopes::NOTES, HelpdeskScopes::ORGANIZATIONS_READ, HelpdeskScopes::ORGANIZATIONS_WRITE],
            HelpdeskScopes::TOKEN_PREFIX.'JR2');
    }

    private function api(string $method, string $uri, array $body = []): TestResponse
    {
        $headers = $this->bearer($this->helpdeskToken) + [
            'Idempotency-Key' => (string) Str::uuid(),
            'X-Faveo-Agent' => json_encode(['id' => 30, 'name' => 'Orchestration QA', 'email' => 'orch.qa@helpdesk.example.test']),
        ];

        return $this->withHeaders($headers)->json($method, $uri, $body);
    }

    private function summary(): TestResponse
    {
        return $this->api('GET', '/v3/helpdesk/customer-context?client_id='.$this->client->id)->assertOk();
    }

    public function test_a_client_summary_in_one_currency_has_its_totals_in_that_currency(): void
    {
        // invoices in USD for a client whose country's default is something else: the totals say USD
        $this->client->update(['country' => 'IN']);
        Invoice::factory()->create(['user_id' => $this->client->id, 'grand_total' => '100.00', 'currency' => 'USD', 'status' => 'success']);
        Invoice::factory()->create(['user_id' => $this->client->id, 'grand_total' => '50.00', 'currency' => 'USD', 'status' => 'pending']);

        $summary = $this->summary()->json('data.summary');

        $this->assertSame(['USD', '150.00', '100.00', '50.00', '0.00'], [$summary['currency'], $summary['invoice_total'], $summary['amount_paid'], $summary['balance'], $summary['credit_balance']]);
        $this->assertSame([['currency' => 'USD', 'invoice_total' => '150.00', 'amount_paid' => '100.00', 'balance' => '50.00', 'credit_balance' => '0.00', 'unapplied_balance' => '0.00']], $summary['currencies']);
    }

    public function test_a_client_summary_never_adds_up_amounts_in_different_currencies(): void
    {
        Invoice::factory()->create(['user_id' => $this->client->id, 'grand_total' => '5285998.69', 'currency' => 'INR', 'status' => 'success']);
        Invoice::factory()->create(['user_id' => $this->client->id, 'grand_total' => '37898.00', 'currency' => 'USD', 'status' => 'pending']);
        Invoice::factory()->create(['user_id' => $this->client->id, 'grand_total' => '569.00', 'currency' => 'GBP', 'status' => 'success']);

        $summary = $this->summary()->json('data.summary');

        // no "$5,324,465.69": the totals are only per currency
        $this->assertSame([null, null, null, null, null], [$summary['currency'], $summary['invoice_total'], $summary['amount_paid'], $summary['balance'], $summary['credit_balance']]);
        $this->assertSame(['GBP', 'INR', 'USD'], array_column($summary['currencies'], 'currency'));
        $byCurrency = array_column($summary['currencies'], null, 'currency');
        $this->assertSame(['5285998.69', '5285998.69', '0.00'], [$byCurrency['INR']['invoice_total'], $byCurrency['INR']['amount_paid'], $byCurrency['INR']['balance']]);
        $this->assertSame(['37898.00', '0.00', '37898.00'], [$byCurrency['USD']['invoice_total'], $byCurrency['USD']['amount_paid'], $byCurrency['USD']['balance']]);
        $this->assertSame(3, $summary['invoice_count']);
        $this->assertSame(1, $summary['overdue_invoice_count']);
    }

    public function test_credit_in_another_currency_is_not_shown_in_the_invoices_currency(): void
    {
        Invoice::factory()->create(['user_id' => $this->client->id, 'grand_total' => '80.00', 'currency' => 'USD', 'status' => 'pending']);
        UserCreditBalance::query()->create(['user_id' => $this->client->id, 'currency' => 'EUR', 'balance' => '25.00']);

        $summary = $this->summary()->json('data.summary');

        $this->assertNull($summary['credit_balance'], 'EUR credit is not "$25.00"');
        $byCurrency = array_column($summary['currencies'], null, 'currency');
        $this->assertSame(['25.00', '0.00'], [$byCurrency['EUR']['credit_balance'], $byCurrency['EUR']['invoice_total']]);
        $this->assertSame(['0.00', '80.00'], [$byCurrency['USD']['credit_balance'], $byCurrency['USD']['balance']]);
    }

    public function test_a_client_with_nothing_billed_reads_zero_in_their_own_currency(): void
    {
        $summary = $this->summary()->json('data.summary');

        $this->assertSame(['USD', '0.00', '0.00', '0.00', []], [$summary['currency'], $summary['invoice_total'], $summary['balance'], $summary['credit_balance'], $summary['currencies']]);
    }

    public function test_linking_an_organisation_again_says_nothing_changed(): void
    {
        $acme = Organization::factory()->create(['name' => 'Acme JR2']);
        $link = ['external_id' => '25', 'external_url' => 'https://helpdesk.example.test/panel/organizations/25'];

        $this->api('PUT', "/v3/organizations/{$acme->id}/external-refs/faveo", $link)->assertOk()->assertJsonPath('data.changed', true);
        $this->api('PUT', "/v3/organizations/{$acme->id}/external-refs/faveo", $link)->assertOk()->assertJsonPath('data.changed', false);
        $this->api('PUT', "/v3/organizations/{$acme->id}/external-refs/faveo", ['external_id' => '26'] + $link)->assertOk()->assertJsonPath('data.changed', true);
    }

    public function test_a_helpdesk_token_adds_notes_to_clients_only(): void
    {
        $staff = User::factory()->create(['role' => 'admin', 'email' => 'staff@jr2-acme.test']);

        $this->api('POST', "/v3/user/{$staff->id}/comments", ['description' => 'Not for staff'])->assertNotFound();
        $this->api('POST', '/v3/user/99999999/comments', ['description' => 'Nobody'])->assertNotFound();
        $this->assertSame(0, Comment::query()->where('user_id', $staff->id)->count());

        $this->api('POST', "/v3/user/{$this->client->id}/comments", ['description' => 'Wants a call'])->assertOk();

        // an admin in Faveo Invoicing itself still writes notes on any account
        $this->actingAs($this->admin);
        $this->postJson("/user/{$staff->id}/comments", ['description' => 'Own note on a colleague'])->assertOk();
    }
}
