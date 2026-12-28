<?php

namespace App\Plugins\Payment\Gateways;

use App\Plugins\Payment\Contracts\CardPaymentGateway;
use App\Plugins\Payment\Contracts\GatewayDescriptor;
use App\Plugins\Payment\Contracts\PaymentGateway;
use App\Plugins\Payment\Contracts\RecurringPaymentGateway;
use App\Plugins\Payment\Dto\ChargeOutcome;
use App\Plugins\Payment\Dto\ChargeRequest;
use App\Plugins\Payment\Dto\ChargeResult;
use App\Plugins\Payment\Dto\Customer;
use App\Plugins\Payment\Dto\LegacySubscriptionCharge;
use App\Plugins\Payment\Dto\MethodEvent;
use App\Plugins\Payment\Dto\PaymentEvent;
use App\Plugins\Payment\Dto\PaymentRequest;
use App\Plugins\Payment\Dto\PaymentResult;
use App\Plugins\Payment\Dto\PaymentSession;
use App\Plugins\Payment\Dto\RecurringCapabilities;
use App\Plugins\Payment\Dto\SavedMethod;
use App\Plugins\Payment\Dto\SetupOptions;
use App\Plugins\Payment\Dto\SetupSession;
use App\Plugins\Payment\Exceptions\PaymentException;
use App\Plugins\Payment\Support\Money;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\CardException;
use Stripe\StripeClient;
use Stripe\Webhook;
use Throwable;

/**
 * Stripe driver — embedded Checkout Session.
 *
 * Checkout is Stripe's recommended integration surface; embedded mode keeps the
 * payer inside the host page. Dynamic payment methods are enabled by NOT passing
 * `payment_method_types` (methods are configured from the Stripe Dashboard), and
 * no raw card data (PAN) ever reaches the server, so there is no PCI surface and
 * no deprecated Tokens/Charges API usage.
 *
 * Depends only on stripe/stripe-php. Construct it with a secret key, the
 * publishable key (passed back to the client for Stripe.js), and optionally the
 * webhook signing secret (only needed for verifyWebhook()).
 *
 * Usage (standalone):
 *   $stripe  = new StripeGateway($secretKey, $publishableKey);
 *   $session = $stripe->createPayment(new PaymentRequest(49.99, 'USD', 'INV-1001'));
 *   // hand $session->clientConfig to the browser; later, on completion:
 *   $result  = $stripe->capturePayment(['session_id' => $session->id]);
 *   if ($result->paid) { ... }
 */
final readonly class StripeGateway implements GatewayDescriptor, CardPaymentGateway, PaymentGateway, RecurringPaymentGateway // NOSONAR - one method per gateway feature, kept whole
{
    /**
     * Set here, not taken from the package, so a package update can't change how payments behave. Versions from
     * 2026-09-30 refuse `payment_method_types`: send `allowed_payment_method_types` before moving on, and test it in the sandbox.
     */
    public const string API_VERSION = '2026-08-26.dahlia';

    /** @var array<int, string> */
    private const array SUPPORTED = [
        'AED', 'AFN', 'ALL', 'AMD', 'ANG', 'AOA', 'ARS', 'AUD', 'AWG', 'AZN', 'BAM', 'BBD',
        'BDT', 'BGN', 'BIF', 'BMD', 'BND', 'BOB', 'BRL', 'BSD', 'BWP', 'BYN', 'BZD', 'CAD',
        'CDF', 'CHF', 'CLP', 'CNY', 'COP', 'CRC', 'CVE', 'CZK', 'DJF', 'DKK', 'DOP', 'DZD',
        'EGP', 'ETB', 'EUR', 'FJD', 'FKP', 'GBP', 'GEL', 'GIP', 'GMD', 'GNF', 'GTQ', 'GYD',
        'HKD', 'HNL', 'HTG', 'HUF', 'IDR', 'ILS', 'INR', 'ISK', 'JMD', 'JPY', 'KES', 'KGS',
        'KHR', 'KMF', 'KRW', 'KYD', 'KZT', 'LAK', 'LBP', 'LKR', 'LRD', 'LSL', 'MAD', 'MDL',
        'MGA', 'MKD', 'MMK', 'MNT', 'MOP', 'MUR', 'MVR', 'MWK', 'MXN', 'MYR', 'MZN', 'NAD',
        'NGN', 'NIO', 'NOK', 'NPR', 'NZD', 'PAB', 'PEN', 'PGK', 'PHP', 'PKR', 'PLN', 'PYG',
        'QAR', 'RON', 'RSD', 'RUB', 'RWF', 'SAR', 'SBD', 'SCR', 'SEK', 'SGD', 'SHP', 'SOS',
        'SRD', 'SZL', 'THB', 'TJS', 'TOP', 'TRY', 'TTD', 'TWD', 'TZS', 'UAH', 'UGX', 'USD',
        'UYU', 'UZS', 'VND', 'VUV', 'WST', 'XAF', 'XCD', 'XOF', 'XPF', 'YER', 'ZAR', 'ZMW',
    ];

    public function __construct(
        private string $secretKey,
        private string $publishableKey = '',
        private string $webhookSecret = '',
        private bool $dynamicPaymentMethods = false,
    ) {
    }

    public function name(): string
    {
        return 'Stripe';
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        try {
            $params = [
                'mode' => 'payment',
                'ui_mode' => 'embedded',
                // Completion is handled by the embedded checkout onComplete
                // callback, not a redirect — keeps the payer in the host page.
                'redirect_on_completion' => 'never',
                'customer_email' => $request->customer?->email,
                // India export regulations require the customer's name + address;
                // Checkout collects the billing address for export transactions.
                'billing_address_collection' => 'required',
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => strtolower($request->currency),
                        'unit_amount' => Money::toMinor($request->amount, $request->currency),
                        'product_data' => [
                            'name' => $request->description ?: $request->reference,
                        ],
                    ],
                ]],
                'payment_intent_data' => array_filter([
                    'description' => $request->description,
                    'setup_future_usage' => $request->saveForFutureUse ? 'off_session' : null,
                    'metadata' => $this->stringMetadata($request->metadata),
                ]),
                'customer_creation' => $request->saveForFutureUse ? 'always' : null,
                'metadata' => $this->stringMetadata($request->metadata),
            ];

            $session = $this->client()->checkout->sessions->create($params, [ // @phpstan-ignore argument.type
                'idempotency_key' => $this->idempotencyKey('pay', $request->reference, $params),
            ]);

            return new PaymentSession(
                gateway: $this->name(),
                id: $session->id,
                clientConfig: [
                    'client_secret' => $session->client_secret,
                    'session_id' => $session->id,
                    'publishable_key' => $this->publishableKey,
                ],
                raw: $session->toArray(),
            );
        } catch (ApiErrorException $apiErrorException) {
            throw new PaymentException(self::message($apiErrorException), (int) $apiErrorException->getCode(), $apiErrorException);
        }
    }

    /**
     * Open a card payment via a PaymentIntent, for a custom in-page card UI.
     *
     * Card-only (no redirect-based methods), so the browser can confirm it with
     * Stripe Elements + confirmCardPayment; 3D Secure is handled by that call.
     */
    public function createCardPayment(PaymentRequest $request): PaymentSession
    {
        try {
            $params = [
                'amount' => Money::toMinor($request->amount, $request->currency),
                'currency' => strtolower($request->currency),
                'description' => $request->description ?: $request->reference,
                ...($this->dynamicPaymentMethods ? ['automatic_payment_methods' => ['enabled' => true]] : ['payment_method_types' => ['card']]),
                'receipt_email' => $request->customer?->email,
                'metadata' => $this->stringMetadata($request->metadata),
            ];

            $shipping = $this->shippingFrom($request->customer);

            // Saving the card for a later off-session charge (e.g. auto-renewal)
            // requires a Customer object to attach the payment method to —
            // setup_future_usage alone is not reusable without one.
            if ($request->saveForFutureUse) {
                $customerParams = array_filter([
                    'name' => $request->customer?->name,
                    'email' => $request->customer?->email,
                ]);

                // Same address as the shipping field below — a Customer reused
                // later for a Stripe Subscription (auto-renewal) needs it on the
                // Customer record itself, not just this one-off PaymentIntent,
                // or subscription creation fails with "export transactions
                // require a customer name and address" months down the line.
                if ($shipping) {
                    $customerParams['address'] = $shipping['address'];
                }

                // Keyed like the intent below: clicking Pay again gets the same Customer back
                // instead of a new one, which would change the intent's params under its key.
                $params['customer'] = $this->client()->customers->create($customerParams, [
                    'idempotency_key' => $this->idempotencyKey('cus', $request->reference, $customerParams),
                ])->id;
                $params['setup_future_usage'] = 'off_session';
                // Indian cards need a bank mandate to be charged later: room for renewals up to 2× this payment when the app gives none.
                $minor = Money::toMinor($request->amount, $request->currency);
                $params += $this->mandateOptions($request->mandateMaxMinor ?? max(2 * $minor, strtoupper($request->currency) === 'INR' ? 1500000 : 0), 'pay'.$request->reference);
            }

            // India export regulations require the customer's name + address on
            // export transactions; supply it as shipping (the description above
            // covers the required goods/services description). Stripe declines an
            // export charge without it.
            if ($shipping) {
                $params['shipping'] = $shipping;
            }

            $intent = $this->liveIntent($this->client()->paymentIntents->create($params, [ // @phpstan-ignore argument.type
                'idempotency_key' => $this->idempotencyKey('pi', $request->reference, $params),
            ]));
            // The key hands back the same intent, even one Stripe has since cancelled (it does after 10 failed
            // attempts): that one can never be paid, so start the next one, keyed by the cancelled one.
            while ($intent->status === 'canceled') {
                $intent = $this->liveIntent($this->client()->paymentIntents->create($params, [ // @phpstan-ignore argument.type
                    'idempotency_key' => $this->idempotencyKey('pi', $request->reference.':after:'.$intent->id, $params),
                ]));
            }

            return new PaymentSession(
                gateway: $this->name(),
                id: $intent->id,
                clientConfig: [
                    'client_secret' => $intent->client_secret,
                    'payment_intent_id' => $intent->id,
                    'publishable_key' => $this->publishableKey,
                    // So the client can skip re-confirming an intent that an
                    // earlier (idempotent) attempt already completed.
                    'status' => (string) $intent->status,
                ],
                raw: $intent->toArray(),
            );
        } catch (ApiErrorException $apiErrorException) {
            throw new PaymentException(self::message($apiErrorException), (int) $apiErrorException->getCode(), $apiErrorException);
        }
    }

    /**
     * Verify a completed payment. Accepts either a Checkout Session
     * ({session_id}) or a PaymentIntent ({payment_intent}, custom card UI).
     *
     * @param  array{session_id?: string, payment_intent?: string}  $payload
     */
    public function capturePayment(array $payload): PaymentResult
    {
        try {
            if (! empty($payload['payment_intent'])) {
                $intent = $this->client()->paymentIntents->retrieve($payload['payment_intent']);

                return new PaymentResult(
                    paid: $intent->status === 'succeeded',
                    gateway: $this->name(),
                    reference: $intent->id,
                    status: (string) $intent->status,
                    raw: $intent->toArray(),
                );
            }

            $sessionId = $payload['session_id'] ?? null;
            if (! $sessionId) {
                throw new PaymentException('Missing Stripe session_id or payment_intent.');
            }

            $session = $this->client()->checkout->sessions->retrieve($sessionId);
        } catch (ApiErrorException $apiErrorException) {
            throw new PaymentException(self::message($apiErrorException), (int) $apiErrorException->getCode(), $apiErrorException);
        }

        return new PaymentResult(
            paid: $session->payment_status === 'paid',
            gateway: $this->name(),
            reference: $this->paymentIntentId($session->payment_intent),
            status: (string) $session->payment_status,
            raw: $session->toArray(),
        );
    }

    public function refundPayment(string $reference, ?float $amount = null): PaymentResult
    {
        try {
            $params = ['payment_intent' => $reference];

            if ($amount !== null) {
                // Refund amount must be in the original PaymentIntent's currency.
                $intent = $this->client()->paymentIntents->retrieve($reference);
                $params['amount'] = Money::toMinor($amount, (string) $intent->currency);
            }

            $refund = $this->client()->refunds->create($params);
        } catch (ApiErrorException $apiErrorException) {
            throw new PaymentException(self::message($apiErrorException), (int) $apiErrorException->getCode(), $apiErrorException);
        }

        return new PaymentResult(
            paid: false,
            gateway: $this->name(),
            reference: $refund->id,
            status: (string) $refund->status,
            raw: $refund->toArray(),
        );
    }

    /**
     * @param  array<mixed>  $event
     * @return list<PaymentEvent|LegacySubscriptionCharge|ChargeResult|MethodEvent>
     */
    public function parseWebhook(array $event): array
    {
        $type = (string) ($event['type'] ?? '');
        if (str_starts_with($type, 'invoice.')) {
            return $this->renewalEvents($type, (string) ($event['data']['object']['id'] ?? ''));
        }

        $o = $event['data']['object'] ?? [];
        if ($type === 'mandate.updated') {
            $kind = match ($o['status'] ?? null) {
                'active' => MethodEvent::CONFIRMED,
                'inactive' => MethodEvent::INVALIDATED,
                default => null,
            };
            $pm = $o['payment_method'] ?? null;
            $pm = is_array($pm) ? ($pm['id'] ?? null) : $pm;

            return $kind === null || ! is_string($pm) ? [] : [new MethodEvent($kind, $pm, 'mandate_'.$o['status'])];
        }
        $meta = (array) ($o['metadata'] ?? []);
        // A charge billing started on a saved card: answered by our attempt key, not as a checkout payment.
        if (isset($meta['attempt_key']) && str_starts_with($type, 'payment_intent.')) {
            $result = $this->intentResult($o);

            return [new ChargeResult($result->outcome, $result->gatewayRef, $result->declineCode, $result->hardDecline, amountMinor: $result->amountMinor,
                currency: $result->currency, raw: ['attempt_key' => (string) $meta['attempt_key'], 'client_secret' => $o['client_secret'] ?? null])];
        }
        $currency = strtoupper((string) ($o['currency'] ?? ''));
        $make = fn (string $type, string $ref, ?string $charge, int $amount, ?string $reason = null, ?string $refundId = null): PaymentEvent => new PaymentEvent($type, $ref, $charge, $amount, $currency, $meta, $reason, $refundId);

        return match ($event['type'] ?? '') {
            'payment_intent.succeeded' => [$make(PaymentEvent::SUCCEEDED, $o['id'], $o['id'], (int) ($o['amount_received'] ?? $o['amount'] ?? 0))],
            'payment_intent.payment_failed' => [$make(PaymentEvent::FAILED, $o['id'], null, (int) ($o['amount'] ?? 0), $o['last_payment_error']['message'] ?? null)],
            'checkout.session.completed', 'checkout.session.async_payment_succeeded' => ($o['payment_status'] ?? '') === 'paid'
                ? [$make(PaymentEvent::SUCCEEDED, $o['id'], $this->paymentIntentId($o['payment_intent'] ?? null), (int) ($o['amount_total'] ?? 0))]
                : [],
            'checkout.session.async_payment_failed' => [$make(PaymentEvent::FAILED, $o['id'], null, (int) ($o['amount_total'] ?? 0))],
            // One event per refund on the charge; the processor ignores refund ids it already recorded.
            'charge.refunded' => array_values(array_map(
                fn (array $r): PaymentEvent => $make(PaymentEvent::REFUNDED, (string) $o['payment_intent'], (string) $o['payment_intent'], (int) $r['amount'], null, $r['id']),
                $o['refunds']['data'] ?? [],
            )),
            // Current API versions no longer list refunds on the charge: the refund's own events carry them.
            'refund.created', 'refund.updated' => ($o['status'] ?? '') === 'succeeded'
                ? [$make(PaymentEvent::REFUNDED, (string) ($o['payment_intent'] ?? ''), (string) ($o['payment_intent'] ?? ''), (int) ($o['amount'] ?? 0), null, (string) $o['id'])]
                : [],
            'charge.dispute.created', 'charge.dispute.closed' => [$make(PaymentEvent::DISPUTED, (string) $o['payment_intent'], (string) $o['payment_intent'], (int) ($o['amount'] ?? 0), $o['status'] ?? null)],
            default => [],
        };
    }

    /**
     * A renewal charged by a subscription from before the billing engine (re-read by id, so the
     * webhook endpoint's API version never matters). Other subscription events are not ours to act on.
     *
     * @return list<LegacySubscriptionCharge>
     */
    private function renewalEvents(string $type, string $id): array
    {
        if ($id === '' || ! in_array($type, ['invoice.paid', 'invoice.payment_succeeded'], true)) {
            return [];
        }
        $invoice = $this->fetchInvoice($id);
        $subscriptionId = (string) ($invoice['parent']['subscription_details']['subscription'] ?? $invoice['subscription'] ?? '');
        $charge = $this->cycleCharge($invoice);

        return $subscriptionId === '' || $charge === null ? [] : [new LegacySubscriptionCharge($subscriptionId, $charge['id'], $charge['amount'], $charge['currency'])];
    }

    /**
     * A paid renewal invoice (not the first, zero-amount trial invoice), or null.
     *
     * @param  array<mixed>  $invoice
     * @return array{id: string, amount: int, currency: string, period_end: int|null}|null
     */
    private function cycleCharge(array $invoice): ?array
    {
        if (($invoice['status'] ?? '') !== 'paid' || ($invoice['billing_reason'] ?? '') !== 'subscription_cycle' || (int) ($invoice['amount_paid'] ?? 0) <= 0) {
            return null;
        }

        $periodEnd = $invoice['lines']['data'][0]['period']['end'] ?? null;

        return ['id' => (string) $invoice['id'], 'amount' => (int) $invoice['amount_paid'],
            'currency' => strtoupper((string) $invoice['currency']), 'period_end' => $periodEnd === null ? null : (int) $periodEnd];
    }

    /**
     * The invoice as our pinned API version shapes it, whatever version the webhook endpoint uses.
     *
     * @return array<mixed>
     */
    public function fetchInvoice(string $invoiceId): array
    {
        try {
            return $this->client()->invoices->retrieve($invoiceId)->toArray();
        } catch (ApiErrorException $apiErrorException) {
            throw new PaymentException(self::message($apiErrorException), (int) $apiErrorException->getCode(), $apiErrorException);
        }
    }

    /** PaymentIntent (pi_…) or Checkout Session (cs_…), same shape as capturePayment. */
    public function fetchPayment(string $reference): PaymentResult
    {
        return $this->capturePayment(str_starts_with($reference, 'cs_') ? ['session_id' => $reference] : ['payment_intent' => $reference]);
    }

    public function getPaymentStatus(string $reference): string
    {
        try {
            return (string) $this->client()->paymentIntents->retrieve($reference)->status;
        } catch (ApiErrorException $apiErrorException) {
            throw new PaymentException(self::message($apiErrorException), (int) $apiErrorException->getCode(), $apiErrorException);
        }
    }

    public function verifyWebhook(string $rawPayload, string $signature): bool
    {
        if ($this->webhookSecret === '') {
            return false;
        }

        try {
            Webhook::constructEvent($rawPayload, $signature, $this->webhookSecret);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function supportedCurrencies(): array
    {
        return self::SUPPORTED;
    }

    /**
     * A replayed create (same idempotency key) returns the intent as it was when first made, not as it
     * is now: fetch it again then, so a cancelled one is seen as cancelled.
     */
    private function liveIntent(\Stripe\PaymentIntent $intent): \Stripe\PaymentIntent
    {
        $replayed = $intent->getLastResponse()?->headers['Idempotent-Replayed'] ?? null;

        return $replayed === 'true' ? $this->client()->paymentIntents->retrieve($intent->id) : $intent;
    }

    private function createCustomer(?Customer $customer, string $rowKey): string
    {
        // Name and address on the Customer itself: India export rules (see createCardPayment).
        $params = array_filter(['name' => $customer?->name, 'email' => $customer?->email]);
        $shipping = $this->shippingFrom($customer);
        if ($shipping !== null) {
            $params['address'] = $shipping['address'];
        }

        return $this->client()->customers->create($params, ['idempotency_key' => $this->idempotencyKey('cus', $rowKey, $params)])->id;
    }

    /** Decline codes after which the same card will not work: stop retrying and ask for a new one. */
    private const array HARD_DECLINES = ['expired_card', 'lost_card', 'stolen_card', 'fraudulent', 'pickup_card', 'restricted_card',
        'revocation_of_authorization', 'invalid_account', 'incorrect_number'];

    public function checkoutFlow(): string
    {
        return 'card_element';
    }

    public function webhookSignatureHeader(): string
    {
        return 'Stripe-Signature';
    }

    public function webhookEventIdHeader(): ?string
    {
        return null;
    }

    public function webhookEventId(array $payload, ?string $headerValue): string
    {
        return (string) ($payload['id'] ?? '');
    }

    public function recurringCapabilities(): RecurringCapabilities
    {
        return new RecurringCapabilities(self::SUPPORTED, ['card'], false, 0, null, null, 3);
    }

    public function startMethodSetup(Customer $customer, ?string $customerRef, SetupOptions $options): SetupSession
    {
        try {
            $customerRef ??= $this->createCustomer($customer, 'pm'.md5((string) $customer->email)); // NOSONAR - names a request or mandate at Stripe, protects nothing
            $mandate = [];
            if ($options->maxAmountMinor !== null) {
                $mandate = $this->mandateOptions($options->maxAmountMinor, 'pm'.$customerRef);
                $mandate['payment_method_options']['card']['mandate_options']['currency'] = strtolower($options->currency);
            }
            $setup = $this->client()->setupIntents->create([
                'customer' => $customerRef,
                'usage' => 'off_session',
                ...($this->dynamicPaymentMethods ? ['automatic_payment_methods' => ['enabled' => true]] : ['payment_method_types' => ['card']]),
                ...$mandate,
                'metadata' => $this->stringMetadata($options->metadata),
            ]);

            return new SetupSession($setup->id, ['client_secret' => $setup->client_secret, 'publishable_key' => $this->publishableKey, 'customer_ref' => $customerRef]);
        } catch (ApiErrorException $apiErrorException) {
            throw new PaymentException(self::message($apiErrorException), (int) $apiErrorException->getCode(), $apiErrorException);
        }
    }

    /** $reference: a SetupIntent (card saved on its own) or a PaymentIntent paid with "save for later" at checkout. */
    public function completeMethodSetup(string $reference): SavedMethod
    {
        try {
            $setup = str_starts_with($reference, 'pi_')
                ? $this->client()->paymentIntents->retrieve($reference, ['expand' => ['payment_method', 'latest_charge']])
                : $this->client()->setupIntents->retrieve($reference, ['expand' => ['payment_method']]);
        } catch (ApiErrorException $apiErrorException) {
            throw new PaymentException(self::message($apiErrorException), (int) $apiErrorException->getCode(), $apiErrorException);
        }
        $method = $setup->payment_method;
        if ($setup->status !== 'succeeded' || ! $method instanceof \Stripe\PaymentMethod || $setup->customer === null) {
            throw new PaymentException('The card was not saved for later payments.');
        }
        $card = $method->card;
        $mandate = $this->mandateOf($setup);
        // The maximum the customer agreed to is kept on the intent that set the mandate up, not on the mandate.
        $details = $mandate !== null ? ($setup->payment_method_options->card->mandate_options ?? null) : null;

        return new SavedMethod(
            customerRef: (string) (is_string($setup->customer) ? $setup->customer : $setup->customer->id),
            methodRef: $method->id,
            type: (string) $method->type,
            brand: $card?->brand,
            last4: $card?->last4,
            expMonth: $card?->exp_month !== null ? (int) $card->exp_month : null,
            expYear: $card?->exp_year !== null ? (int) $card->exp_year : null,
            mandateRef: $mandate?->id,
            mandateMaxMinor: isset($details->amount) ? (int) $details->amount : null,
            mandateCurrency: isset($details->currency) ? strtoupper((string) $details->currency) : null,
            mandateStatus: match (true) {
                $mandate === null => null,
                $mandate->status === 'inactive' => 'revoked',
                default => (string) $mandate->status,
            },
            // An India-issued card is charged later only under its bank mandate (RBI e-mandate rules).
            offSessionCapable: strtoupper((string) $card?->country) !== 'IN' || $mandate !== null,
            fingerprint: $card !== null ? ($card->toArray()['fingerprint'] ?? null) : null,
        );
    }

    /** The India e-mandate the bank registered while the card was saved, if any. */
    private function mandateOf(\Stripe\SetupIntent|\Stripe\PaymentIntent $setup): ?\Stripe\Mandate
    {
        $charge = $setup instanceof \Stripe\PaymentIntent && isset($setup->latest_charge) ? $setup->latest_charge : null;
        $id = match (true) {
            $setup instanceof \Stripe\SetupIntent => $setup->mandate ?? null,
            $charge instanceof \Stripe\Charge => $charge->payment_method_details->card->mandate ?? null,
            default => null,
        };
        $id = $id instanceof \Stripe\Mandate ? $id->id : $id;
        if (! is_string($id) || $id === '') {
            return null;
        }
        try {
            return $this->client()->mandates->retrieve($id);
        } catch (ApiErrorException $apiErrorException) {
            throw new PaymentException(self::message($apiErrorException), (int) $apiErrorException->getCode(), $apiErrorException);
        }
    }

    /**
     * Asks the bank for an India e-mandate while the card is saved: any amount up to $maxMinor, whenever
     * we charge. Stripe ignores it for cards that need no mandate. Deterministic per day, since it is
     * part of params hashed into idempotency keys.
     *
     * No currency: a PaymentIntent's mandate takes the payment's (Stripe rejects the param there); a SetupIntent adds its own.
     *
     * @return array{payment_method_options: array{card: array{mandate_options: array{amount: int, amount_type: string, interval: string, reference: string, start_date: int, supported_types: array<string>}}}}
     */
    private function mandateOptions(int $maxMinor, string $reference): array
    {
        return ['payment_method_options' => ['card' => ['mandate_options' => [
            'amount' => $maxMinor,
            'amount_type' => 'maximum',
            'interval' => 'sporadic',
            'reference' => substr(md5($reference), 0, 20), // NOSONAR - names a request or mandate at Stripe, protects nothing
            'start_date' => now()->startOfDay()->getTimestamp(),
            'supported_types' => ['india'],
        ]]]];
    }

    public function removeMethod(string $customerRef, string $methodRef): void
    {
        try {
            $this->client()->paymentMethods->detach($methodRef);
        } catch (ApiErrorException $apiErrorException) {
            throw new PaymentException(self::message($apiErrorException), (int) $apiErrorException->getCode(), $apiErrorException);
        }
    }

    /**
     * A subscription made before the billing engine, as plain facts for moving it over.
     *
     * @return array{status: string, customer: string|null, payment_method: string|null, period_end: int|null}
     */
    public function legacySubscription(string $id): array
    {
        try {
            $sub = $this->client()->subscriptions->retrieve($id);
        } catch (ApiErrorException $apiErrorException) {
            throw new PaymentException(self::message($apiErrorException), (int) $apiErrorException->getCode(), $apiErrorException);
        }
        $pm = $sub->default_payment_method;
        $item = $sub->items->data[0] ?? null;
        $end = $sub->current_period_end ?? ($item !== null ? $item->current_period_end : null); // moved onto items in newer API versions

        return [
            'status' => (string) $sub->status,
            'customer' => is_string($sub->customer) ? $sub->customer : $sub->customer->id,
            'payment_method' => is_string($pm) ? $pm : $pm?->id,
            'period_end' => $end !== null ? (int) $end : null,
        ];
    }

    /** A card already saved on a customer, as a SavedMethod. */
    public function savedMethodFor(string $customerRef, string $methodRef): SavedMethod
    {
        try {
            $method = $this->client()->paymentMethods->retrieve($methodRef);
        } catch (ApiErrorException $apiErrorException) {
            throw new PaymentException(self::message($apiErrorException), (int) $apiErrorException->getCode(), $apiErrorException);
        }
        $card = $method->card;

        return new SavedMethod($customerRef, $method->id, (string) $method->type, $card?->brand, $card?->last4,
            $card?->exp_month !== null ? (int) $card->exp_month : null, $card?->exp_year !== null ? (int) $card->exp_year : null,
            offSessionCapable: strtoupper((string) $card?->country) !== 'IN', fingerprint: $card !== null ? ($card->toArray()['fingerprint'] ?? null) : null);
    }

    /** Cancels a pre-engine subscription and says whether it is now really ended. */
    public function cancelLegacySubscription(string $id): bool
    {
        try {
            $this->client()->subscriptions->cancel($id, []);
        } catch (ApiErrorException $apiErrorException) {
            if ($apiErrorException->getStripeCode() !== 'resource_missing') {
                return false;
            }

            return true;
        }
        try {
            return in_array((string) $this->client()->subscriptions->retrieve($id)->status, ['canceled', 'incomplete_expired'], true);
        } catch (ApiErrorException) {
            return false;
        }
    }

    public function charge(ChargeRequest $request): ChargeResult
    {
        try {
            $intent = $this->client()->paymentIntents->create([
                'amount' => $request->amountMinor,
                'currency' => strtolower($request->currency),
                'customer' => $request->customerRef,
                'payment_method' => $request->methodRef,
                'off_session' => true,
                'confirm' => true,
                ...($request->mandateRef !== null ? ['mandate' => $request->mandateRef] : []),
                'description' => $request->description,
                'metadata' => $this->stringMetadata($request->metadata),
            ], ['idempotency_key' => $request->idempotencyKey]);

            return $this->intentResult($intent->toArray());
        } catch (CardException $e) {
            $intent = $e->getJsonBody()['error']['payment_intent'] ?? [];
            $code = (string) ($e->getDeclineCode() ?? $e->getStripeCode());
            if ($e->getStripeCode() === 'authentication_required' || $code === 'authentication_required') {
                return new ChargeResult(ChargeOutcome::RequiresAction, $intent['id'] ?? null, $code,
                    reason: self::message($e), raw: ['client_secret' => $intent['client_secret'] ?? null]);
            }
            $advice = (string) ($e->getJsonBody()['error']['advice_code'] ?? '');

            return new ChargeResult(ChargeOutcome::Declined, $intent['id'] ?? null, $code,
                hardDecline: $advice === 'do_not_try_again' || in_array($code, self::HARD_DECLINES, true), reason: self::message($e));
        } catch (PaymentException|\Stripe\Exception\AuthenticationException|\Stripe\Exception\PermissionException $e) {
            return new ChargeResult(ChargeOutcome::TechnicalError, null, ChargeResult::GATEWAY_SETUP, reason: self::message($e));
        } catch (\Stripe\Exception\RateLimitException $e) {
            // Refused before anything was attempted: safe to try again later.
            return new ChargeResult(ChargeOutcome::TechnicalError, null, (string) $e->getStripeCode(), reason: self::message($e));
        } catch (\Stripe\Exception\InvalidRequestException $e) {
            return $this->rejectedRequest($e);
        } catch (ApiConnectionException $e) {
            // Could not resolve or connect: the request never reached Stripe. Anything else (a timeout,
            // a dropped connection) may have charged, so it is looked up rather than retried.
            $neverSent = preg_match('/errno [67]\b/', $e->getMessage()) === 1;

            return new ChargeResult($neverSent ? ChargeOutcome::TechnicalError : ChargeOutcome::Unknown, null, reason: self::message($e));
        } catch (Throwable $e) {
            return new ChargeResult(ChargeOutcome::Unknown, null, reason: self::message($e));
        }
    }

    /**
     * Stripe rejected the request: no money moved. Only an error about the card itself (removed, used up)
     * says the card is dead; anything else (an amount too small, a wrong account) is ours to fix.
     */
    private function rejectedRequest(\Stripe\Exception\InvalidRequestException $e): ChargeResult
    {
        $error = $e->getJsonBody()['error'] ?? [];
        $intent = $error['payment_intent'] ?? [];
        if (! in_array($error['param'] ?? null, ['payment_method', 'mandate'], true) && ! str_starts_with((string) $e->getStripeCode(), 'payment_method_')) {
            return new ChargeResult(ChargeOutcome::TechnicalError, $intent['id'] ?? null, ChargeResult::BAD_REQUEST, reason: self::message($e));
        }

        return new ChargeResult(ChargeOutcome::Declined, $intent['id'] ?? null, (string) ($e->getStripeCode() ?? 'invalid_request'), hardDecline: true, reason: self::message($e));
    }

    public function fetchCharge(string $idempotencyKey, ?string $gatewayRef): ChargeResult
    {
        if ($gatewayRef === null) {
            return $this->findCharge($idempotencyKey);
        }
        if (! str_starts_with($gatewayRef, 'pi_')) {
            return new ChargeResult(ChargeOutcome::Unknown, $gatewayRef);
        }
        try {
            return $this->intentResult($this->client()->paymentIntents->retrieve($gatewayRef)->toArray());
        } catch (Throwable $e) {
            return new ChargeResult(ChargeOutcome::Unknown, $gatewayRef, reason: self::message($e));
        }
    }

    /**
     * A charge whose answer was lost (a timeout), found by the attempt key in its metadata.
     * Stripe Search is not offered to India businesses, so recent PaymentIntents are scanned.
     * ponytail: last 3 days, up to 500 intents; a busier account would need a narrower filter (customer).
     */
    private function findCharge(string $attemptKey): ChargeResult
    {
        try {
            $page = $this->client()->paymentIntents->all(['limit' => 100, 'created' => ['gte' => now()->subDays(3)->getTimestamp()]]);
            $seen = 0;
            foreach ($page->autoPagingIterator() as $intent) {
                if (($intent->metadata['attempt_key'] ?? null) === $attemptKey) {
                    return $this->intentResult($intent->toArray());
                }
                if (++$seen >= 500) {
                    return new ChargeResult(ChargeOutcome::Unknown, null); // not all of them were seen
                }
            }
        } catch (Throwable $e) {
            return new ChargeResult(ChargeOutcome::Unknown, null, reason: self::message($e));
        }

        return new ChargeResult(ChargeOutcome::Unknown, null, ChargeResult::NOT_FOUND);
    }

    public function cancelCharge(?string $gatewayRef): bool
    {
        if ($gatewayRef === null) {
            return false;
        }
        try {
            return $this->client()->paymentIntents->cancel($gatewayRef)->status === 'canceled';
        } catch (Throwable) {
            // Already cancelled, or already paid: Stripe's own record decides.
        }
        try {
            return $this->client()->paymentIntents->retrieve($gatewayRef)->status === 'canceled';
        } catch (Throwable) {
            return false;
        }
    }

    /** @param array<string, mixed> $intent */
    private function intentResult(array $intent): ChargeResult
    {
        $outcome = match ($intent['status'] ?? null) {
            'succeeded' => ChargeOutcome::Succeeded,
            'processing' => ChargeOutcome::Pending,
            'requires_action', 'requires_confirmation' => ChargeOutcome::RequiresAction,
            'requires_payment_method', 'canceled' => ChargeOutcome::Declined,
            default => ChargeOutcome::Unknown,
        };
        $error = is_array($intent['last_payment_error'] ?? null) ? $intent['last_payment_error'] : [];
        $code = match (true) {
            isset($error['decline_code']) => (string) $error['decline_code'],
            isset($error['code']) => (string) $error['code'],
            default => null,
        };
        // An off-session charge the bank wants the customer to authenticate is not a decline: the customer can still approve it.
        if ($outcome === ChargeOutcome::Declined && ($code === 'authentication_required' || ($error['code'] ?? null) === 'authentication_required')) {
            $outcome = ChargeOutcome::RequiresAction;
        }

        return new ChargeResult(
            outcome: $outcome,
            gatewayRef: isset($intent['id']) ? (string) $intent['id'] : null,
            declineCode: $outcome === ChargeOutcome::Declined ? $code : null,
            hardDecline: $outcome === ChargeOutcome::Declined && in_array($code, self::HARD_DECLINES, true),
            amountMinor: isset($intent['amount']) ? (int) $intent['amount'] : null,
            currency: isset($intent['currency']) ? strtoupper((string) $intent['currency']) : null,
            raw: ['client_secret' => $intent['client_secret'] ?? null, 'status' => $intent['status'] ?? null],
        );
    }

    /**
     * Stripe replays a request sent again with the same key, but rejects the key when the
     * params differ ("Keys for idempotent requests can only be used with the same parameters").
     * Hashing everything sent means a repeat Pay click reuses the same object, while any change
     * (amount, credit, auto-renew, the customer's name/email/address) gets a fresh one.
     *
     * @param  array<string, mixed>  $params
     */
    private function idempotencyKey(string $prefix, string $reference, array $params): string
    {
        return $prefix.'_'.$reference.'_'.md5(json_encode($params, JSON_THROW_ON_ERROR)); // NOSONAR - names a request at Stripe, protects nothing
    }

    /** The error in words, without the "[req_…]" Stripe's package puts in front: customers read it. */
    private static function message(Throwable $e): string
    {
        return (string) preg_replace('/^\[req_\w+\] /', '', $e->getMessage());
    }

    private function client(): StripeClient
    {
        if ($this->secretKey === '') {
            throw new PaymentException('Stripe secret key is not configured.');
        }

        return new StripeClient(['api_key' => $this->secretKey, 'stripe_version' => self::API_VERSION]);
    }

    /** A Checkout Session's payment_intent may be an id string or an expanded object. */
    private function paymentIntentId(mixed $paymentIntent): ?string
    {
        if (is_string($paymentIntent)) {
            return $paymentIntent;
        }

        return $paymentIntent->id ?? null;
    }

    /**
     * Stripe metadata values must be strings.
     *
     * @param  array<string, scalar>  $metadata
     * @return array<string, string>
     */
    private function stringMetadata(array $metadata): array
    {
        return array_map(static fn (bool|float|int|string $v): string => (string) $v, $metadata);
    }

    /**
     * Build a Stripe shipping object (name + address) from a customer, for
     * India export compliance. Returns null when there isn't enough to be useful
     * (a name and at least a street line) so domestic charges aren't sent a
     * malformed shipping block.
     *
     * @return array{name: string, address: array<string, string>}|null
     */
    private function shippingFrom(?Customer $customer): ?array
    {
        if (! $customer instanceof Customer || ! $customer->name || ! $customer->line1) {
            return null;
        }

        return [
            'name' => $customer->name,
            'address' => array_filter([
                'line1' => $customer->line1,
                'city' => $customer->city,
                'state' => $customer->state,
                'postal_code' => $customer->postalCode,
                'country' => $customer->country,
            ], static fn (?string $v): bool => $v !== null && $v !== ''),
        ];
    }
}
