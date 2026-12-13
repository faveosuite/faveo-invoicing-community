<?php

namespace App\Plugins\Payment\Gateways;

use App\Plugins\Payment\Contracts\CardPaymentGateway;
use App\Plugins\Payment\Contracts\PaymentGateway;
use App\Plugins\Payment\Contracts\SubscriptionGateway;
use App\Plugins\Payment\Dto\Customer;
use App\Plugins\Payment\Dto\PaymentEvent;
use App\Plugins\Payment\Dto\PaymentMethodInfo;
use App\Plugins\Payment\Dto\PaymentRequest;
use App\Plugins\Payment\Dto\PaymentResult;
use App\Plugins\Payment\Dto\PaymentSession;
use App\Plugins\Payment\Dto\RenewalEvent;
use App\Plugins\Payment\Dto\SubscriptionApproval;
use App\Plugins\Payment\Dto\SubscriptionCapabilities;
use App\Plugins\Payment\Dto\SubscriptionRequest;
use App\Plugins\Payment\Dto\SubscriptionResult;
use App\Plugins\Payment\Dto\SubscriptionSnapshot;
use App\Plugins\Payment\Exceptions\PaymentException;
use App\Plugins\Payment\Support\Money;
use Stripe\Exception\ApiErrorException;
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
final readonly class StripeGateway implements CardPaymentGateway, PaymentGateway, SubscriptionGateway
{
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
            throw new PaymentException($apiErrorException->getMessage(), (int) $apiErrorException->getCode(), $apiErrorException);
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
            throw new PaymentException($apiErrorException->getMessage(), (int) $apiErrorException->getCode(), $apiErrorException);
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
            throw new PaymentException($apiErrorException->getMessage(), (int) $apiErrorException->getCode(), $apiErrorException);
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
            throw new PaymentException($apiErrorException->getMessage(), (int) $apiErrorException->getCode(), $apiErrorException);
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
     * @return list<PaymentEvent|RenewalEvent>
     */
    public function parseWebhook(array $event): array
    {
        $type = (string) ($event['type'] ?? '');
        if (str_starts_with($type, 'invoice.') || str_starts_with($type, 'customer.subscription.')) {
            return $this->renewalEvents($type, (string) ($event['data']['object']['id'] ?? ''));
        }

        $o = $event['data']['object'] ?? [];
        $meta = (array) ($o['metadata'] ?? []);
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
     * Renewal facts from invoice and subscription webhooks. The object is always re-read by id, so the
     * webhook endpoint's API version never matters.
     *
     * @return list<RenewalEvent>
     */
    private function renewalEvents(string $type, string $id): array
    {
        if ($id === '') {
            return [];
        }

        if (str_starts_with($type, 'customer.subscription.')) {
            $snap = $this->fetchSubscription($id);
            $eventType = match ($snap->status) {
                'active' => RenewalEvent::ACTIVATED,
                'past_due' => RenewalEvent::PAYMENT_FAILED,
                'action_required' => RenewalEvent::ACTION_REQUIRED,
                'cancelled' => RenewalEvent::CANCELLED,
                default => null,
            };

            return $eventType === null ? [] : [new RenewalEvent($eventType, $snap->id, periodEnd: $snap->currentPeriodEnd,
                actionUrl: $snap->actionUrl, paymentMethodLabel: $snap->paymentMethodLabel, occurredAt: time())];
        }

        $kind = match ($type) {
            'invoice.paid', 'invoice.payment_succeeded' => RenewalEvent::RENEWED,
            'invoice.payment_action_required' => RenewalEvent::ACTION_REQUIRED,
            'invoice.payment_failed' => RenewalEvent::PAYMENT_FAILED,
            default => null,
        };
        if ($kind === null) {
            return [];
        }

        $invoice = $this->fetchInvoice($id);
        $subscriptionId = (string) ($invoice['parent']['subscription_details']['subscription'] ?? '');
        if ($subscriptionId === '') {
            return [];
        }

        return match ($kind) {
            RenewalEvent::RENEWED => ($charge = $this->cycleCharge($invoice)) === null ? [] : [new RenewalEvent(RenewalEvent::RENEWED, $subscriptionId,
                $charge['id'], $charge['amount'], $charge['currency'], $charge['period_end'], occurredAt: time())],
            RenewalEvent::ACTION_REQUIRED => [new RenewalEvent(RenewalEvent::ACTION_REQUIRED, $subscriptionId,
                actionUrl: $invoice['hosted_invoice_url'] ?? null, occurredAt: time())],
            default => [new RenewalEvent(RenewalEvent::PAYMENT_FAILED, $subscriptionId,
                reason: 'Payment attempt '.(int) ($invoice['attempt_count'] ?? 1).' failed', occurredAt: time())],
        };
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
            throw new PaymentException($apiErrorException->getMessage(), (int) $apiErrorException->getCode(), $apiErrorException);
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
            throw new PaymentException($apiErrorException->getMessage(), (int) $apiErrorException->getCode(), $apiErrorException);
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

    public function createSubscription(SubscriptionRequest $request): SubscriptionResult
    {
        return $this->createTrialSubscription($request);
    }

    /**
     * The customer approves now and the first charge happens at firstChargeAt (the order's expiry),
     * as the end of a free trial. Without a saved card Stripe returns a SetupIntent the customer confirms.
     */
    private function createTrialSubscription(SubscriptionRequest $request): SubscriptionResult
    {
        try {
            $client = $this->client();
            $rowKey = 'ar'.($request->metadata['auto_renewal_id'] ?? $request->priceKey);
            [$customerId, $paymentMethod] = $this->subscriptionCustomer($request, $rowKey);
            $priceId = $this->priceFor($request);

            $params = [
                'customer' => $customerId,
                'items' => [['price' => $priceId]],
                'trial_end' => $request->firstChargeAt,
                'proration_behavior' => 'none',
                'payment_behavior' => 'default_incomplete',
                'payment_settings' => ['save_default_payment_method' => 'on_subscription']
                    + ($this->dynamicPaymentMethods ? [] : ['payment_method_types' => ['card']]),
                'metadata' => $this->stringMetadata($request->metadata),
                'expand' => ['pending_setup_intent', 'default_payment_method'],
            ];
            if ($paymentMethod !== null) {
                $params['default_payment_method'] = $paymentMethod;
                $params['off_session'] = true;
                // The card is already set up for later charges (the purchase saved it): default_incomplete would
                // still open a SetupIntent the customer must confirm, leaving auto-renewal "setting up".
                $params['payment_behavior'] = 'allow_incomplete';
            }

            // Keyed by the row and the params: a retry gets the same subscription back, never a second one.
            $subscription = $client->subscriptions->create($params, ['idempotency_key' => $this->idempotencyKey('sub', $rowKey, $params)]); // @phpstan-ignore argument.type
            $setup = $subscription->pending_setup_intent;
            $approval = $setup instanceof \Stripe\SetupIntent && $setup->status !== 'succeeded'
                ? new SubscriptionApproval('stripe_setup_intent', $setup->id, ['client_secret' => $setup->client_secret, 'publishable_key' => $this->publishableKey])
                : null;

            $method = $subscription->default_payment_method;

            return new SubscriptionResult($this->name(), $subscription->id, (string) $subscription->status, $subscription->toArray(),
                approval: $approval, currentPeriodEnd: $subscription->trial_end ?? $request->firstChargeAt,
                customerReference: $customerId, priceReference: $priceId,
                paymentMethodLabel: $method instanceof \Stripe\PaymentMethod ? $this->paymentMethodLabel($method->toArray()) : null);
        } catch (ApiErrorException $apiErrorException) {
            throw new PaymentException($apiErrorException->getMessage(), (int) $apiErrorException->getCode(), $apiErrorException);
        }
    }

    /**
     * The Stripe customer to bill and the card already saved on it, if any: reuse the known customer,
     * else the one a purchase saved the card on (pi_), else the card's own (pm_), else a new customer.
     *
     * @return array{string, ?string}
     */
    private function subscriptionCustomer(SubscriptionRequest $request, string $rowKey): array
    {
        $client = $this->client();
        $ref = (string) $request->paymentMethodReference;

        // The card is billed on the customer it was saved to: Stripe refuses it on any other. A returning
        // customer's earlier Stripe customer (customerReference) is only the fallback for a card with none.
        if (str_starts_with($ref, 'pi_')) {
            $intent = $client->paymentIntents->retrieve($ref);
            $customer = (is_string($intent->customer) ? $intent->customer : $intent->customer?->id) ?? $request->customerReference;
            $method = is_string($intent->payment_method) ? $intent->payment_method : $intent->payment_method?->id;
            if ($customer !== null) {
                return [$customer, $method];
            }
        }

        if (str_starts_with($ref, 'pm_')) {
            $customer = $client->paymentMethods->retrieve($ref)->customer ?? $request->customerReference;

            if ($customer !== null) {
                return [is_string($customer) ? $customer : $customer->id, $ref];
            }
        }

        return [$request->customerReference ?? $this->createCustomer($request->customer, $rowKey), null];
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

    /** One Stripe price per renewal price, found again by its lookup key. */
    private function priceFor(SubscriptionRequest $request): string
    {
        $client = $this->client();
        $existing = $client->prices->all(['lookup_keys' => [(string) $request->priceKey], 'active' => true, 'limit' => 1])->data[0] ?? null;
        if ($existing !== null) {
            return $existing->id;
        }

        $months = $request->intervalMonths;
        $product = $client->products->create(['name' => $request->planName]);

        return $client->prices->create([
            'unit_amount' => $request->amountMinor,
            'currency' => strtolower($request->currency),
            'recurring' => $months % 12 === 0 ? ['interval' => 'year', 'interval_count' => intdiv($months, 12)] : ['interval' => 'month', 'interval_count' => $months],
            'product' => $product->id,
            'lookup_key' => (string) $request->priceKey,
        ])->id;
    }

    public function capabilities(): SubscriptionCapabilities
    {
        return new SubscriptionCapabilities([1, 3, 6, 12, 24, 36], 730, 60, true, false);
    }

    public function fetchSubscription(string $subscriptionId): SubscriptionSnapshot
    {
        try {
            $client = $this->client();
            $expand = ['expand' => ['latest_invoice', 'pending_setup_intent', 'default_payment_method']];
            $sub = $client->subscriptions->retrieve($subscriptionId, $expand)->toArray();

            // The customer approved the card but Stripe did not make it the subscription's default: do it now.
            $setup = $sub['pending_setup_intent'] ?? null;
            if (is_array($setup) && ($setup['status'] ?? '') === 'succeeded' && empty($sub['default_payment_method']) && is_string($setup['payment_method'] ?? null)) {
                $sub = $client->subscriptions->update($subscriptionId, ['default_payment_method' => $setup['payment_method']] + $expand)->toArray();
            }

            $method = is_array($sub['default_payment_method'] ?? null) ? $sub['default_payment_method'] : null;
            $invoice = is_array($sub['latest_invoice'] ?? null) ? $sub['latest_invoice'] : [];
            $gatewayStatus = (string) ($sub['status'] ?? '');
            // A card on the subscription whose setup (an Indian card's e-mandate) the customer hasn't finished:
            // still setting up, or the first renewal charge would fail for want of that approval.
            $setupOpen = is_array($sub['pending_setup_intent'] ?? null)
                && ! in_array($sub['pending_setup_intent']['status'] ?? '', ['succeeded', 'canceled'], true);
            $status = match (true) {
                in_array($gatewayStatus, ['canceled', 'unpaid', 'incomplete_expired'], true) => 'cancelled',
                $gatewayStatus === 'trialing' && $setupOpen => 'setting_up',
                $gatewayStatus === 'past_due' => $this->invoiceNeedsCustomer($invoice) ? 'action_required' : 'past_due',
                $gatewayStatus === 'active' => 'active',
                $gatewayStatus === 'trialing' && ($method !== null || is_string($sub['default_payment_method'] ?? null)) => 'active',
                default => 'setting_up',
            };
            $setup = $sub['pending_setup_intent'] ?? null;
            $approval = $status === 'setting_up' && is_array($setup) && isset($setup['client_secret'])
                ? new SubscriptionApproval('stripe_setup_intent', (string) $setup['id'], ['client_secret' => (string) $setup['client_secret'], 'publishable_key' => $this->publishableKey])
                : null;
            $charge = $invoice === [] ? null : $this->cycleCharge($invoice);
            $periodEnd = $sub['items']['data'][0]['current_period_end'] ?? $sub['current_period_end'] ?? $sub['trial_end'] ?? null;

            return new SubscriptionSnapshot(
                id: (string) $sub['id'],
                status: $status,
                currentPeriodEnd: $periodEnd === null ? null : (int) $periodEnd,
                paymentMethodLabel: $method === null ? null : $this->paymentMethodLabel($method),
                actionUrl: $status === 'action_required' ? ($invoice['hosted_invoice_url'] ?? null) : null,
                latestChargeId: $charge['id'] ?? null,
                latestChargeAmountMinor: $charge['amount'] ?? null,
                latestChargeCurrency: $charge['currency'] ?? null,
                latestChargePeriodEnd: $charge['period_end'] ?? null,
                paymentMethodId: $method['id'] ?? (is_string($sub['default_payment_method'] ?? null) ? $sub['default_payment_method'] : null),
                customerReference: is_string($sub['customer'] ?? null) ? $sub['customer'] : ($sub['customer']['id'] ?? null),
                approval: $approval,
                raw: $sub,
            );
        } catch (ApiErrorException $apiErrorException) {
            throw new PaymentException($apiErrorException->getMessage(), (int) $apiErrorException->getCode(), $apiErrorException);
        }
    }

    /**
     * Whether an open invoice's payment is waiting on the customer (3-D Secure), not on a retry.
     *
     * @param  array<mixed>  $invoice
     */
    private function invoiceNeedsCustomer(array $invoice): bool
    {
        if (($invoice['status'] ?? '') !== 'open' || ! isset($invoice['id'])) {
            return false;
        }

        $payments = $this->client()->invoicePayments->all(['invoice' => $invoice['id'], 'limit' => 1, 'expand' => ['data.payment.payment_intent']])->toArray();

        return ($payments['data'][0]['payment']['payment_intent']['status'] ?? '') === 'requires_action';
    }

    /** @param array<mixed> $method */
    private function paymentMethodLabel(array $method): string
    {
        $card = $method['card'] ?? null;

        return is_array($card) && isset($card['brand'], $card['last4'])
            ? ucfirst((string) $card['brand']).' •••• '.$card['last4']
            : strtoupper((string) ($method['type'] ?? 'card'));
    }

    /**
     * @param  array<string, scalar>  $metadata
     */
    public function startPaymentMethodChange(?string $customerReference, ?Customer $customer, array $metadata = []): SubscriptionApproval
    {
        try {
            $customerReference ??= $this->createCustomer($customer, 'ar'.($metadata['auto_renewal_id'] ?? uniqid()));
            $setup = $this->client()->setupIntents->create([
                'customer' => $customerReference,
                'usage' => 'off_session',
                ...($this->dynamicPaymentMethods ? ['automatic_payment_methods' => ['enabled' => true]] : ['payment_method_types' => ['card']]),
                'metadata' => $this->stringMetadata($metadata),
            ]);

            return new SubscriptionApproval('stripe_setup_intent', $setup->id,
                ['client_secret' => $setup->client_secret, 'publishable_key' => $this->publishableKey, 'customer_reference' => $customerReference]);
        } catch (ApiErrorException $apiErrorException) {
            throw new PaymentException($apiErrorException->getMessage(), (int) $apiErrorException->getCode(), $apiErrorException);
        }
    }

    /** The confirmed card becomes the subscription's; a renewal it failed to pay is retried with it now (spec 7.4). */
    public function completePaymentMethodChange(string $setupReference, ?string $subscriptionId): PaymentMethodInfo
    {
        try {
            $client = $this->client();
            $setup = $client->setupIntents->retrieve($setupReference, ['expand' => ['payment_method']]);
            $method = $setup->payment_method;
            if ($setup->status !== 'succeeded' || ! $method instanceof \Stripe\PaymentMethod) {
                throw new PaymentException('The card setup is not finished.');
            }
            $customer = is_string($setup->customer) ? $setup->customer : $setup->customer?->id;

            if ($subscriptionId !== null) {
                $subscription = $client->subscriptions->update($subscriptionId, ['default_payment_method' => $method->id, 'expand' => ['latest_invoice']]);
                $invoice = $subscription->latest_invoice;
                if ($invoice instanceof \Stripe\Invoice && ($subscription->status === 'past_due' || $invoice->status === 'open')) {
                    try {
                        $client->invoices->pay($invoice->id, ['payment_method' => $method->id]);
                    } catch (ApiErrorException) {
                        // The card is saved either way; the gateway reports the outcome by webhook.
                    }
                }
            }

            return new PaymentMethodInfo($method->id, $this->paymentMethodLabel($method->toArray()), $customer);
        } catch (ApiErrorException $apiErrorException) {
            throw new PaymentException($apiErrorException->getMessage(), (int) $apiErrorException->getCode(), $apiErrorException);
        }
    }

    public function cancelSubscription(string $subscriptionId): SubscriptionResult
    {
        try {
            $subscription = $this->client()->subscriptions->cancel($subscriptionId, []);

            return new SubscriptionResult(
                gateway: $this->name(),
                id: $subscription->id,
                status: (string) $subscription->status,
                raw: $subscription->toArray(),
            );
        } catch (ApiErrorException $apiErrorException) {
            // Cancelling twice is not an error: gone, or already cancelled, is what was asked for.
            if ($apiErrorException->getStripeCode() === 'resource_missing' || $this->isCancelled($subscriptionId)) {
                return new SubscriptionResult($this->name(), $subscriptionId, 'canceled');
            }

            throw new PaymentException($apiErrorException->getMessage(), (int) $apiErrorException->getCode(), $apiErrorException);
        }
    }

    /** The next charge uses the new price; a trialing or past-due subscription is never cancelled for it. */
    private function repriceV2(\Stripe\Subscription $current, SubscriptionRequest $request): SubscriptionResult
    {
        $item = $current->items->data[0] ?? null;
        if ($item !== null && (int) $item->price->unit_amount === $request->amountMinor) {
            return new SubscriptionResult($this->name(), $current->id, (string) $current->status, $current->toArray(), priceReference: (string) $item->price->id);
        }
        if (! in_array($current->status, ['trialing', 'active', 'past_due'], true) || $item === null) {
            return new SubscriptionResult($this->name(), $current->id, (string) $current->status, $current->toArray());
        }

        $priceId = $this->priceFor($request);
        $updated = $this->client()->subscriptions->update($current->id, ['items' => [['id' => $item->id, 'price' => $priceId]], 'proration_behavior' => 'none']);

        return new SubscriptionResult($this->name(), $updated->id, (string) $updated->status, $updated->toArray(), priceReference: $priceId);
    }

    private function isCancelled(string $subscriptionId): bool
    {
        try {
            return $this->client()->subscriptions->retrieve($subscriptionId, [])->status === 'canceled';
        } catch (ApiErrorException) {
            return false;
        }
    }

    public function updateSubscriptionPrice(string $subscriptionId, SubscriptionRequest $request): SubscriptionResult
    {
        try {
            $client = $this->client();
            $current = $client->subscriptions->retrieve($subscriptionId, []);

            return $this->repriceV2($current, $request);
        } catch (ApiErrorException $apiErrorException) {
            throw new PaymentException($apiErrorException->getMessage(), (int) $apiErrorException->getCode(), $apiErrorException);
        }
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
        return $prefix.'_'.$reference.'_'.md5(json_encode($params, JSON_THROW_ON_ERROR));
    }

    private function client(): StripeClient
    {
        if ($this->secretKey === '') {
            throw new PaymentException('Stripe secret key is not configured.');
        }

        return new StripeClient(['api_key' => $this->secretKey, 'stripe_version' => \Stripe\Util\ApiVersion::CURRENT]);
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
