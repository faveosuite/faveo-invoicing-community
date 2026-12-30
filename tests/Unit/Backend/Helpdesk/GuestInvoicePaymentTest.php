<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Helpdesk;

use App\Model\Helpdesk\InvoicePaymentLink;
use App\Model\Order\Invoice;
use App\Plugins\Payment\Dto\PaymentRequest;
use App\Plugins\Payment\Dto\PaymentResult;
use App\Plugins\Payment\Dto\PaymentSession;
use App\Services\Helpdesk\PaymentLinkService;
use App\Services\Payment\PaymentService;
use App\Services\Payment\PostPaymentService;
use App\User;
use Mockery;
use Tests\Concerns\WithInstalledApplication;
use Tests\DBTestCase;

/**
 * Paying an invoice through a signed guest payment link, without logging in.
 */
class GuestInvoicePaymentTest extends DBTestCase
{
    use WithInstalledApplication;

    private User $client;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = User::factory()->create(['role' => 'user', 'email' => 'jane.doe@acme-guest.test', 'first_name' => 'Jane', 'last_name' => 'Doe']);
        $this->invoice = Invoice::factory()->create(['user_id' => $this->client->id, 'grand_total' => '250.00', 'currency' => 'USD', 'status' => 'pending']);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /**
     * @return array{link: InvoicePaymentLink, params: array<string, string>}
     */
    private function link(?Invoice $invoice = null, int $hours = 72): array
    {
        $created = resolve(PaymentLinkService::class)->create($invoice ?? $this->invoice, $hours, null);
        parse_str((string) parse_url($created['url'], PHP_URL_QUERY), $params);

        return ['link' => $created['link'], 'params' => array_map(strval(...), $params)];
    }

    private function linkQuery(array $params): string
    {
        return '?'.http_build_query($params);
    }

    public function test_a_valid_link_opens_the_pay_page_without_login(): void
    {
        ['params' => $params] = $this->link();

        $this->assertGuest();
        $this->getJson("/pay/invoice/{$this->invoice->id}/pay-init".$this->linkQuery($params + ['use_credit' => 1]))
            ->assertOk()
            ->assertJsonPath('data.invoice.id', $this->invoice->id)
            ->assertJsonPath('data.amount', currencyFormat(250, 'USD', includeSymbol: false))
            ->assertJsonPath('data.credit_applied', currencyFormat(0, 'USD', includeSymbol: false))
            ->assertJsonPath('data.credit_allowed', false)
            ->assertJsonMissingPath('data.available_credit')
            ->assertJsonPath('data.invoice.number', (string) $this->invoice->number)
            ->assertJsonStructure(['data' => ['invoice' => ['date'], 'gateways']]);
    }

    public function test_gateway_configuration_errors_are_not_shown_to_the_guest(): void
    {
        ['params' => $params] = $this->link();
        $payments = Mockery::mock(PaymentService::class);
        $payments->shouldReceive('startCardPayment')->andThrow(new \RuntimeException('Stripe secret key is not configured.'));
        $this->app->instance(PaymentService::class, $payments);

        $response = $this->postJson("/pay/invoice/{$this->invoice->id}/stripe/session", $params)->assertStatus(400)
            ->assertJsonPath('message', __('message.online_payment_unavailable'));
        $this->assertStringNotContainsString('secret key', (string) $response->getContent());
    }

    public function test_a_tampered_expired_revoked_or_foreign_link_is_refused(): void
    {
        ['link' => $link, 'params' => $params] = $this->link();
        $url = "/pay/invoice/{$this->invoice->id}/pay-init";

        $this->getJson($url.$this->linkQuery(['signature' => str_repeat('a', 64)] + $params))->assertStatus(403);
        $this->getJson($url.$this->linkQuery(['link' => 'guessed'] + $params))->assertStatus(403);
        $this->getJson($url)->assertStatus(403);

        $other = Invoice::factory()->create(['user_id' => $this->client->id, 'grand_total' => '99.00', 'currency' => 'USD', 'status' => 'pending']);
        $this->getJson("/pay/invoice/{$other->id}/pay-init".$this->linkQuery($params))->assertStatus(403);

        $this->travel(73)->hours();
        $this->getJson($url.$this->linkQuery($params))->assertStatus(403);
        $this->travelBack();

        $this->getJson($url.$this->linkQuery($params))->assertOk();
        resolve(PaymentLinkService::class)->revoke($link, null);
        $this->getJson($url.$this->linkQuery($params))->assertStatus(403);
    }

    public function test_the_gateway_session_is_for_the_client_and_never_uses_credit(): void
    {
        ['params' => $params] = $this->link();
        $payments = Mockery::mock(PaymentService::class);
        $payments->shouldReceive('checkoutFlow')->andReturn('card_element');
        $payments->shouldReceive('startCardPayment')->once()
            ->withArgs(function (string $gateway, PaymentRequest $request): bool {
                return $gateway === 'Stripe'
                    && $request->customer?->email === 'jane.doe@acme-guest.test'
                    && (float) $request->metadata['credit_applied'] === 0.0
                    && (int) $request->metadata['invoice_id'] === $this->invoice->id;
            })
            ->andReturn(new PaymentSession('Stripe', 'pi_guest', ['client_secret' => 'cs_test', 'payment_intent_id' => 'pi_guest']));
        $this->app->instance(PaymentService::class, $payments);

        $this->postJson("/pay/invoice/{$this->invoice->id}/stripe/session", $params + ['use_credit' => true])
            ->assertOk()->assertJsonPath('data.payment_intent_id', 'pi_guest');
    }

    public function test_a_confirmed_guest_payment_marks_the_invoice_paid_and_the_link_used(): void
    {
        ['link' => $link, 'params' => $params] = $this->link();
        $payments = Mockery::mock(PaymentService::class);
        $payments->shouldReceive('capture')->once()->andReturn(new PaymentResult(
            paid: true,
            gateway: 'Stripe',
            reference: 'pi_guest',
            raw: ['metadata' => ['invoice_id' => $this->invoice->id, 'credit_applied' => 0], 'amount_received' => 100000000, 'currency' => 'usd'],
        ));
        $post = Mockery::mock(PostPaymentService::class);
        $post->shouldReceive('handle')->once();
        $this->app->instance(PaymentService::class, $payments);
        $this->app->instance(PostPaymentService::class, $post);

        $this->postJson("/pay/invoice/{$this->invoice->id}/stripe/confirm", $params + ['payment_intent' => 'pi_guest'])
            ->assertOk()->assertJson(['success' => true]);

        $this->assertSame('success', strtolower((string) $this->invoice->fresh()?->status));
        $this->assertNotNull($link->fresh()?->used_at);

        // The success page still opens with the same link once the invoice is paid.
        $this->getJson("/pay/invoice/{$this->invoice->id}/pay-success".$this->linkQuery($params))->assertOk();
    }

    public function test_paying_through_a_link_never_saves_the_card_or_turns_auto_renewal_on(): void
    {
        ['params' => $params] = $this->link();
        $this->invoice->update(['metadata' => ['auto_renew_opt_in' => true, 'kept' => 1]]);
        $payments = Mockery::mock(PaymentService::class);
        $payments->shouldReceive('checkoutFlow')->andReturn('card_element');
        $payments->shouldReceive('startCardPayment')->once()->withArgs(fn (string $gateway, PaymentRequest $request): bool => ! $request->saveForFutureUse)
            ->andReturn(new PaymentSession('Stripe', 'pi_guest_2', ['payment_intent_id' => 'pi_guest_2']));
        $this->app->instance(PaymentService::class, $payments);

        $this->postJson("/pay/invoice/{$this->invoice->id}/stripe/session", $params)->assertOk();

        $this->assertSame(['kept' => 1], $this->invoice->fresh()?->metadata);
    }

    public function test_apply_credit_is_not_offered_to_guests(): void
    {
        ['params' => $params] = $this->link();

        $this->assertContains($this->postJson("/pay/invoice/{$this->invoice->id}/apply-credit", $params)->status(), [404, 405]);
    }
}
