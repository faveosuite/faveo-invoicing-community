<?php

namespace App\Plugins\Payment\Gateways;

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
use App\Plugins\Payment\Exceptions\SignatureVerificationException;
use App\Plugins\Payment\Support\Money;
use Razorpay\Api\Api;
use Razorpay\Api\Errors\BadRequestError;
use Razorpay\Api\Errors\Error;
use Razorpay\Api\Errors\SignatureVerificationError;
use Throwable;

/**
 * Razorpay driver — Orders flow.
 *
 * createPayment() opens a server-side Order (auto-captured: payment_capture = 1)
 * and returns the Checkout options the browser passes to `new Razorpay(options)`.
 * capturePayment() verifies the signed Checkout handler response (HMAC-SHA256
 * over "order_id|payment_id") before reporting success — an unverified response
 * is never trusted and raises a {@see SignatureVerificationException}.
 *
 * Depends only on razorpay/razorpay. Construct it with the key id and secret,
 * an optional Checkout display name, and optionally the webhook secret (only
 * needed for verifyWebhook()).
 *
 * Usage (standalone):
 *   $razorpay = new RazorpayGateway($keyId, $keySecret, 'My Store');
 *   $session  = $razorpay->createPayment(new PaymentRequest(500, 'INR', 'INV-1001'));
 *   // open Checkout with $session->clientConfig; on the handler callback:
 *   $result   = $razorpay->capturePayment($handlerResponse); // throws on a bad signature
 */
final readonly class RazorpayGateway implements GatewayDescriptor, PaymentGateway, RecurringPaymentGateway // NOSONAR - one method per gateway feature, kept whole
{
    /** @var array<int, string> */
    private const array SUPPORTED = [
        'AED', 'ALL', 'AMD', 'AUD', 'AZN', 'BBD', 'BDT', 'BHD', 'BIF', 'BMD', 'BND', 'BOB',
        'BAM', 'BWP', 'BZD', 'BSD', 'BRL', 'BGN', 'CAD', 'CHF', 'CLP', 'CNY', 'CVE', 'CRC',
        'CUP', 'CZK', 'DJF', 'DKK', 'DOP', 'EGP', 'ETB', 'EUR', 'FJD', 'GBP', 'GHS', 'GIP',
        'GNF', 'GTQ', 'GYD', 'HKD', 'HNL', 'HTG', 'HUF', 'IDR', 'ILS', 'INR', 'IQD', 'ISK',
        'JMD', 'JOD', 'JPY', 'KES', 'KHR', 'KGS', 'KRW', 'KWD', 'KYD', 'KZT', 'LAK', 'LSL',
        'LRD', 'LKR', 'MAD', 'MDL', 'MKD', 'MMK', 'MNT', 'MOP', 'MGA', 'MWK', 'MYR', 'MVR',
        'MUR', 'MXN', 'NAD', 'NGN', 'NIO', 'NOK', 'NZD', 'OMR', 'PEN', 'PHP', 'PKR', 'PLN',
        'PYG', 'QAR', 'RON', 'RSD', 'RUB', 'RWF', 'SAR', 'SCR', 'SEK', 'SGD', 'SLL', 'SOS',
        'SZL', 'THB', 'TND', 'TRY', 'TTD', 'TZS', 'UAH', 'UGX', 'USD', 'UYU', 'UZS', 'VND',
        'VUV', 'XAF', 'XCD', 'XOF', 'XPF', 'YER', 'ZAR', 'ZMW',
    ];

    public function __construct(
        private string $keyId,
        private string $keySecret,
        private string $checkoutName = 'Payment',
        private string $webhookSecret = '',
        private ?Api $client = null,
    ) {
    }

    public function name(): string
    {
        return 'Razorpay';
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $amount = Money::toMinor($request->amount, $request->currency);
        try {
            $mandate = $this->mandateFor($request, $amount);
            $order = $this->api()->order->create([
                'receipt' => $request->reference,
                'amount' => $amount,
                'currency' => $request->currency,
                'payment_capture' => 1,
                // The order does not return its customer: kept in the notes so Checkout can be reopened in recurring mode.
                'notes' => $this->stringMetadata($request->metadata) + (isset($mandate['customer_id']) ? ['mandate_customer' => $mandate['customer_id']] : []),
                ...$mandate,
            ]);
        } catch (Error $error) {
            throw new PaymentException($error->getMessage(), (int) $error->getCode(), $error);
        }

        return new PaymentSession(
            gateway: $this->name(),
            id: $order['id'],
            clientConfig: $this->checkoutConfig($order['id'], (int) $order['amount'], (string) $order['currency'], $request, $mandate['customer_id'] ?? null),
            raw: $order->toArray(),
        );
    }

    /**
     * Auto-renewal chosen at checkout (rupees only): the purchase itself registers the mandate (card or UPI),
     * so the one payment both pays and gives the token renewals are charged to. Room for renewals up to
     * 2× this payment when the app gives none, at least ₹15,000, within Razorpay's card limit.
     *
     * @return array{customer_id?: string, token?: array{max_amount: int, expire_at: int, frequency: string}}
     */
    private function mandateFor(PaymentRequest $request, int $amountMinor): array
    {
        if (! $request->saveForFutureUse || strtoupper($request->currency) !== 'INR') {
            return [];
        }
        $customer = (string) $this->api()->customer->create(array_filter([
            'name' => $request->customer?->name, 'email' => $request->customer?->email, 'contact' => $request->customer?->phone, 'fail_existing' => '0',
        ], static fn (?string $v): bool => $v !== null && $v !== ''))['id'];

        return ['customer_id' => $customer, 'token' => [
            'max_amount' => min($request->mandateMaxMinor ?? max(2 * $amountMinor, 1500000), self::MANDATE_LIMITS['card']),
            'expire_at' => now()->addYears(10)->getTimestamp(),
            'frequency' => 'as_presented',
        ]];
    }

    /** Open Checkout again for an order already created for this payment, so a second click can't pay twice. */
    public function resumePayment(string $orderId, PaymentRequest $request): PaymentSession
    {
        $customer = null;
        if ($request->saveForFutureUse) {
            try {
                $customer = $this->api()->order->fetch($orderId)->toArray()['notes']['mandate_customer'] ?? null;
            } catch (Error $error) {
                throw new PaymentException($error->getMessage(), (int) $error->getCode(), $error);
            }
        }

        return new PaymentSession(
            gateway: $this->name(),
            id: $orderId,
            clientConfig: $this->checkoutConfig($orderId, Money::toMinor($request->amount, $request->currency), $request->currency, $request, is_string($customer) ? $customer : null),
        );
    }

    /** @return array<string, mixed> */
    private function checkoutConfig(string $orderId, int $amountMinor, string $currency, PaymentRequest $request, ?string $mandateCustomer = null): array
    {
        return [
            // A purchase that also registers the renewal mandate opens Checkout in recurring mode for this customer.
            ...($mandateCustomer !== null ? ['customer_id' => $mandateCustomer, 'recurring' => '1'] : []),
            'key' => $this->keyId,
            'order_id' => $orderId,
            'amount' => $amountMinor,
            'currency' => $currency,
            'name' => $this->checkoutName,
            'description' => $request->description ?: $request->reference,
            'prefill' => array_filter([
                'name' => $request->customer?->name,
                'email' => $request->customer?->email,
                'contact' => $request->customer?->phone,
            ]),
            'notes' => $this->stringMetadata($request->metadata),
            'theme' => ['color' => '#F37254'],
        ];
    }

    /**
     * Verifies either a one-time Order payment (razorpay_order_id) or a
     * Subscription authorization (razorpay_subscription_id) — the Razorpay
     * SDK's verifyPaymentSignature() already branches on which one is present
     * and hashes the correct payload for each, so one method covers both.
     *
     * @param  array{razorpay_order_id?: string, razorpay_subscription_id?: string, razorpay_payment_id?: string, razorpay_signature?: string, is_webhook?: bool}  $payload
     */
    public function capturePayment(array $payload): PaymentResult // NOSONAR - payment capture (money), kept as is
    {
        if (! empty($payload['is_webhook'])) {
            if (empty($payload['razorpay_payment_id'])) {
                throw new PaymentException('Missing Razorpay field: razorpay_payment_id.');
            }

            try {
                $payment = $this->api()->payment->fetch($payload['razorpay_payment_id'])->toArray();
            } catch (Error $error) {
                throw new PaymentException($error->getMessage(), (int) $error->getCode(), $error);
            }

            $orderData = [];
            if (! empty($payment['order_id'])) {
                try {
                    $orderData = $this->api()->order->fetch($payment['order_id'])->toArray();
                } catch (Error $error) {
                    // Not optional: the order's notes carry the invoice_id the caller checks the
                    // payment against. Throw (like every other gateway call) so the webhook errors
                    // and Razorpay retries, rather than the payment being silently refused.
                    throw new PaymentException($error->getMessage(), (int) $error->getCode(), $error);
                }
            }

            $rawData = $orderData ?: $payment;
            if (! empty($payment['notes']) && empty($rawData['notes'])) {
                $rawData['notes'] = $payment['notes'];
            }

            if (! empty($payment['amount']) && empty($rawData['amount_paid'])) {
                $rawData['amount_paid'] = $payment['amount'];
            }

            if (! empty($payment['currency']) && empty($rawData['currency'])) {
                $rawData['currency'] = $payment['currency'];
            }

            return new PaymentResult(
                paid: ($payment['status'] ?? '') === 'captured',
                gateway: $this->name(),
                reference: $payload['razorpay_payment_id'],
                status: (string) ($payment['status'] ?? 'captured'),
                raw: $rawData,
            );
        }

        if (empty($payload['razorpay_payment_id']) || empty($payload['razorpay_signature'])) {
            throw new PaymentException('Missing Razorpay field: razorpay_payment_id or razorpay_signature.');
        }

        if (empty($payload['razorpay_order_id']) && empty($payload['razorpay_subscription_id'])) {
            throw new PaymentException('Missing Razorpay field: razorpay_order_id or razorpay_subscription_id.');
        }

        try {
            $this->api()->utility->verifyPaymentSignature(array_filter([
                'razorpay_order_id' => $payload['razorpay_order_id'] ?? null,
                'razorpay_subscription_id' => $payload['razorpay_subscription_id'] ?? null,
                'razorpay_payment_id' => $payload['razorpay_payment_id'],
                'razorpay_signature' => $payload['razorpay_signature'],
            ]));
        } catch (SignatureVerificationError $e) {
            throw new SignatureVerificationException($e->getMessage(), (int) $e->getCode(), $e);
        } catch (Error $e) {
            throw new PaymentException($e->getMessage(), (int) $e->getCode(), $e);
        }

        // A verified signature only proves this (payment_id, order_id) pair is
        // a real, completed Razorpay payment — not what it was *for*. Fetch the
        // order itself (not just echo back the client-supplied payload) so the
        // caller can check the notes/amount it was actually created with —
        // e.g. InvoicePaymentService::confirm() cross-checks notes.invoice_id
        // before fulfilling, so a real payment for a cheap invoice can't be
        // replayed here to fulfil a different, more expensive one.
        $orderData = [];
        if (! empty($payload['razorpay_order_id'])) {
            try {
                $orderData = $this->api()->order->fetch($payload['razorpay_order_id'])->toArray();
            } catch (Error $error) {
                throw new PaymentException($error->getMessage(), (int) $error->getCode(), $error);
            }
        }

        return new PaymentResult(
            paid: true,
            gateway: $this->name(),
            reference: $payload['razorpay_payment_id'],
            status: 'captured',
            raw: $orderData ?: $payload,
        );
    }

    public function refundPayment(string $reference, ?float $amount = null): PaymentResult
    {
        try {
            $payment = $this->api()->payment->fetch($reference);
            $params = $amount !== null
                ? ['amount' => Money::toMinor($amount, (string) $payment['currency'])]
                : [];
            $refund = $payment->refund($params);
        } catch (Error $error) {
            throw new PaymentException($error->getMessage(), (int) $error->getCode(), $error);
        }

        return new PaymentResult(
            paid: false,
            gateway: $this->name(),
            reference: $refund['id'] ?? null,
            status: (string) ($refund['status'] ?? 'refunded'),
            raw: $refund->toArray(),
        );
    }

    /**
     * @param  array<mixed>  $event
     * @return list<PaymentEvent|LegacySubscriptionCharge|ChargeResult|MethodEvent>
     */
    public function parseWebhook(array $event): array
    {
        $type = $event['event'] ?? '';
        $payment = $event['payload']['payment']['entity'] ?? [];
        if (str_starts_with($type, 'token.')) {
            $token = (string) ($event['payload']['token']['entity']['id'] ?? '');
            $kind = match ($type) {
                'token.confirmed' => MethodEvent::CONFIRMED,
                'token.cancelled', 'token.paused', 'token.rejected' => MethodEvent::INVALIDATED,
                default => null,
            };

            return $token === '' || $kind === null ? [] : [new MethodEvent($kind, $token, $type)];
        }
        // A charge we started on a saved mandate (billing engine): answered by our attempt key, not as an order payment.
        if (isset($payment['notes']['attempt_key']) && in_array($type, ['payment.captured', 'payment.failed'], true)) {
            $result = $this->paymentResult($payment, (string) ($payment['order_id'] ?? ''));

            return [new ChargeResult($result->outcome, $result->gatewayRef, $result->declineCode, $result->hardDecline,
                amountMinor: $result->amountMinor, currency: $result->currency, reason: $result->reason,
                raw: ['attempt_key' => (string) $payment['notes']['attempt_key'], 'payment_id' => $payment['id'] ?? null])];
        }
        if (str_starts_with($type, 'subscription.')) {
            return $this->renewalEvents($type, $event);
        }
        // Subscription charges carry no order: the subscription flow handles them.
        if ($payment !== [] && empty($payment['order_id']) && ! str_starts_with($type, 'refund.') && ! str_starts_with($type, 'payment.dispute.')) {
            return [];
        }

        $make = function (string $kind, array $source, ?string $reason = null, ?string $refundId = null) use ($payment): PaymentEvent {
            $paymentId = (string) ($source['payment_id'] ?? $payment['id'] ?? '');
            $owner = $payment !== [] ? $payment : $this->fetchPaymentEntity($paymentId);

            return new PaymentEvent($kind, (string) ($owner['order_id'] ?? ''), $paymentId ?: null, (int) ($source['amount'] ?? 0),
                strtoupper((string) ($source['currency'] ?? '')), (array) ($owner['notes'] ?? []), $reason, $refundId);
        };

        return match ($type) {
            'payment.captured', 'order.paid' => [$make(PaymentEvent::SUCCEEDED, $payment)],
            'payment.failed' => [$make(PaymentEvent::FAILED, $payment, $payment['error_description'] ?? null)],
            'refund.processed' => [$make(PaymentEvent::REFUNDED, $r = $event['payload']['refund']['entity'] ?? [], null, $r['id'] ?? null)],
            'payment.dispute.created', 'payment.dispute.won', 'payment.dispute.lost' => [$make(PaymentEvent::DISPUTED, $d = $event['payload']['dispute']['entity'] ?? [], $d['status'] ?? null)],
            default => [],
        };
    }

    /**
     * A renewal charged by a subscription from before the billing engine. Its other events are not ours to act on.
     *
     * @param  array<mixed>  $event
     * @return list<LegacySubscriptionCharge>
     */
    private function renewalEvents(string $type, array $event): array
    {
        $id = (string) ($event['payload']['subscription']['entity']['id'] ?? '');
        $payment = $event['payload']['payment']['entity'] ?? [];
        if ($type !== 'subscription.charged' || $id === '' || ! isset($payment['id'])) {
            return [];
        }

        return [new LegacySubscriptionCharge($id, (string) $payment['id'], (int) ($payment['amount'] ?? 0), strtoupper((string) ($payment['currency'] ?? 'INR')))];
    }

    /** Order (order_…) → its captured payment if any, else unpaid with the order status. */
    public function fetchPayment(string $reference): PaymentResult
    {
        try {
            $order = $this->api()->order->fetch($reference);
            $payments = $order->payments()->toArray()['items'] ?? [];
        } catch (Error $error) {
            throw new PaymentException($error->getMessage(), (int) $error->getCode(), $error);
        }

        $captured = array_values(array_filter($payments, static fn (array $p): bool => ($p['status'] ?? '') === 'captured'))[0] ?? null;

        return new PaymentResult(
            paid: $captured !== null,
            gateway: $this->name(),
            reference: $captured['id'] ?? null,
            status: (string) ($captured['status'] ?? $order['status'] ?? ''),
            raw: $order->toArray(),
        );
    }

    /** @return array<mixed> */
    private function fetchPaymentEntity(string $paymentId): array
    {
        try {
            return $paymentId === '' ? [] : $this->api()->payment->fetch($paymentId)->toArray();
        } catch (Error $error) {
            throw new PaymentException($error->getMessage(), (int) $error->getCode(), $error);
        }
    }

    public function getPaymentStatus(string $reference): string
    {
        try {
            return (string) $this->api()->payment->fetch($reference)['status'];
        } catch (Error $error) {
            throw new PaymentException($error->getMessage(), (int) $error->getCode(), $error);
        }
    }

    public function verifyWebhook(string $rawPayload, string $signature): bool
    {
        if ($this->webhookSecret === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $rawPayload, $this->webhookSecret);

        return hash_equals($expected, $signature);
    }

    public function supportedCurrencies(): array
    {
        return self::SUPPORTED;
    }

    /** Razorpay error reasons that mean the mandate itself is gone: stop retrying, ask for a new one. */
    private const array MANDATE_GONE = ['mandate_cancelled', 'mandate_paused', 'mandate_expired', 'token_cancelled', 'token_paused',
        'token_expired', 'mandate_not_active', 'card_expired'];

    public function checkoutFlow(): string
    {
        return 'hosted_checkout';
    }

    public function webhookSignatureHeader(): string
    {
        return 'X-Razorpay-Signature';
    }

    public function webhookEventIdHeader(): string
    {
        return 'X-Razorpay-Event-Id';
    }

    public function webhookEventId(array $payload, ?string $headerValue): string
    {
        return (string) $headerValue;
    }

    public function recurringCapabilities(): RecurringCapabilities
    {
        // Charges run after the bank's pre-debit notice (cards/UPI ~36 h; e-mandate T+2 working days),
        // and above ₹15,000 each card/UPI charge needs the customer's approval (RBI).
        return new RecurringCapabilities(['INR'], ['card', 'upi', 'emandate'], true, 48, 1500000, 'INR', 72);
    }

    /**
     * The largest mandate Razorpay accepts per method, in paise (asking for more fails the order):
     * cards ₹10 lakh, UPI Autopay ₹25,000 for "as presented" in most business categories (NPCI), e-mandate ₹1 crore.
     */
    private const array MANDATE_LIMITS = ['card' => 100000000, 'upi' => 2500000, 'emandate' => 1000000000];

    public function startMethodSetup(Customer $customer, ?string $customerRef, SetupOptions $options): SetupSession
    {
        $method = (string) ($options->metadata['method'] ?? 'card');
        try {
            $customerRef ??= (string) $this->api()->customer->create(array_filter([
                'name' => $customer->name, 'email' => $customer->email, 'contact' => $customer->phone, 'fail_existing' => '0',
            ], static fn (?string $v): bool => $v !== null && $v !== ''))['id'];
            $order = $this->api()->order->create([
                // Cards and UPI authorise the mandate with a ₹1 payment (refunded by Razorpay); e-mandate with none.
                'amount' => $method === 'emandate' ? 0 : 100,
                'currency' => 'INR',
                'customer_id' => $customerRef,
                'method' => $method,
                'payment_capture' => 1,
                'token' => array_filter([
                    'max_amount' => $options->maxAmountMinor !== null ? min($options->maxAmountMinor, self::MANDATE_LIMITS[$method] ?? self::MANDATE_LIMITS['card']) : null,
                    'expire_at' => $method === 'card' ? null : now()->addYears(10)->getTimestamp(),
                    'frequency' => 'as_presented',
                ], static fn (mixed $v): bool => $v !== null),
                'notes' => ['purpose' => 'mandate', ...$this->stringMetadata($options->metadata)],
            ]);
        } catch (Error $error) {
            throw new PaymentException($error->getMessage(), (int) $error->getCode(), $error);
        }

        return new SetupSession((string) $order['id'], [
            'order_id' => (string) $order['id'], 'key' => $this->keyId, 'customer_id' => $customerRef, 'customer_ref' => $customerRef,
            'recurring' => '1', 'method' => $method, 'name' => $this->checkoutName,
        ]);
    }

    /**
     * Razorpay issues a new token per mandate and no card fingerprint, so the same card (network, last 4,
     * expiry) or UPI id stands in; it is only compared within one customer. Bank mandates: none known.
     *
     * @param  array<mixed>  $token
     * @param  array<mixed>  $card
     */
    private function identity(array $token, array $card): ?string
    {
        $vpa = is_array($token['vpa'] ?? null) ? $token['vpa'] : [];

        return match (true) {
            isset($card['last4'], $card['expiry_month'], $card['expiry_year']) => sprintf('card:%s:%s:%d/%d', strtolower((string) ($card['network'] ?? '')), $card['last4'], $card['expiry_month'], $card['expiry_year']),
            isset($vpa['username'], $vpa['handle']) => strtolower('upi:'.$vpa['username'].'@'.$vpa['handle']),
            default => null,
        };
    }

    public function completeMethodSetup(string $reference): SavedMethod
    {
        try {
            $payment = str_starts_with($reference, 'pay_')
                ? $this->api()->payment->fetch($reference)->toArray()
                : $this->firstPaidPayment($this->orderPayments($reference));
            if ($payment === null || empty($payment['token_id']) || empty($payment['customer_id'])) {
                throw new PaymentException('The mandate setup is not finished.');
            }
            $token = $this->api()->customer->fetch((string) $payment['customer_id'])->tokens()->fetch((string) $payment['token_id'])->toArray();
        } catch (Error $error) {
            throw new PaymentException($error->getMessage(), (int) $error->getCode(), $error);
        }
        $status = (string) ($token['recurring_details']['status'] ?? 'initiated');
        if ($status === 'rejected') {
            throw new PaymentException('The bank rejected the mandate.');
        }
        $card = is_array($token['card'] ?? null) ? $token['card'] : [];
        $expires = isset($token['expired_at']) ? \Carbon\CarbonImmutable::createFromTimestamp((int) $token['expired_at']) : null;

        return new SavedMethod(
            customerRef: (string) $payment['customer_id'],
            methodRef: (string) $token['id'],
            type: (string) ($token['method'] ?? $payment['method'] ?? 'card'),
            brand: match (true) {
                isset($card['network']) => strtolower((string) $card['network']),
                isset($token['bank']) => (string) $token['bank'],
                default => null,
            },
            last4: isset($card['last4']) ? (string) $card['last4'] : null,
            expMonth: isset($card['expiry_month']) ? (int) $card['expiry_month'] : null,
            expYear: isset($card['expiry_year']) ? (int) $card['expiry_year'] : null,
            mandateRef: (string) $token['id'],
            mandateMaxMinor: isset($token['max_amount']) ? (int) $token['max_amount'] : null,
            mandateCurrency: 'INR',
            mandateStatus: $status === 'confirmed' ? 'active' : 'pending',
            mandateExpiresAt: $expires,
            fingerprint: $this->identity($token, $card),
        );
    }

    public function removeMethod(string $customerRef, string $methodRef): void
    {
        try {
            $this->api()->customer->fetch($customerRef)->tokens()->delete($methodRef);
        } catch (Error $error) {
            throw new PaymentException($error->getMessage(), (int) $error->getCode(), $error);
        }
    }

    /** Cancels a pre-engine subscription and says whether it is now really ended. */
    public function cancelLegacySubscription(string $id): bool
    {
        $ended = ['cancelled', 'completed', 'expired'];
        try {
            $current = $this->api()->subscription->fetch($id);
            if (! in_array($current['status'], $ended, true)) {
                $current->cancel();
            }

            return in_array((string) $this->api()->subscription->fetch($id)['status'], $ended, true);
        } catch (Throwable) {
            return false;
        }
    }

    public function charge(ChargeRequest $request): ChargeResult
    {
        $max = isset($request->metadata['mandate_max_minor']) ? (int) $request->metadata['mandate_max_minor'] : null;
        if (strtoupper($request->currency) !== 'INR') {
            return new ChargeResult(ChargeOutcome::RequiresAction, null, reason: 'currency');
        }
        if ($max !== null && $request->amountMinor > $max) {
            return new ChargeResult(ChargeOutcome::RequiresAction, null, reason: 'above_mandate_max');
        }

        try {
            $order = $this->api()->order->create([
                'amount' => $request->amountMinor,
                'currency' => 'INR',
                'payment_capture' => 1,
                'receipt' => substr($request->idempotencyKey, 0, 40),
                'notes' => ['attempt_key' => $request->idempotencyKey],
            ]);
        } catch (Throwable $e) {
            // No order, no payment: nothing can have been charged.
            $setup = $e instanceof PaymentException || stripos($e->getMessage(), 'authentication failed') !== false;

            return new ChargeResult(ChargeOutcome::TechnicalError, null, $setup ? ChargeResult::GATEWAY_SETUP : null, reason: $e->getMessage());
        }
        $orderId = (string) $order['id'];

        try {
            $this->api()->payment->createRecurring([
                'email' => (string) ($request->metadata['email'] ?? ''),
                'contact' => (string) ($request->metadata['contact'] ?? ''),
                'amount' => $request->amountMinor,
                'currency' => 'INR',
                'order_id' => $orderId,
                'customer_id' => $request->customerRef,
                'token' => $request->methodRef,
                'recurring' => '1',
                'description' => $request->description,
                'notes' => ['attempt_key' => $request->idempotencyKey],
            ]);
        } catch (BadRequestError $e) {
            $hard = $this->isMandateGone((string) $e->getMessage());

            return new ChargeResult(ChargeOutcome::Declined, $orderId, (string) $e->getCode(), $hard, reason: $e->getMessage());
        } catch (Throwable $e) {
            return new ChargeResult(ChargeOutcome::Unknown, $orderId, reason: $e->getMessage());
        }

        // The bank debits after its pre-debit notice: the result arrives by webhook (or fetchCharge).
        return new ChargeResult(ChargeOutcome::Pending, $orderId, amountMinor: $request->amountMinor, currency: 'INR');
    }

    public function fetchCharge(string $idempotencyKey, ?string $gatewayRef): ChargeResult
    {
        if ($gatewayRef !== null && ! str_starts_with($gatewayRef, 'order_')) {
            return new ChargeResult(ChargeOutcome::Unknown, $gatewayRef);
        }
        try {
            // No reference: we stopped before saving it. The order carries our key as its receipt.
            $gatewayRef ??= $this->orderByReceipt(substr($idempotencyKey, 0, 40));
            if ($gatewayRef === null) {
                return new ChargeResult(ChargeOutcome::Unknown, null, ChargeResult::NOT_FOUND);
            }
            $payments = $this->orderPayments($gatewayRef);
        } catch (Throwable $e) {
            return new ChargeResult(ChargeOutcome::Unknown, $gatewayRef, reason: $e->getMessage());
        }
        if ($payments === []) {
            return new ChargeResult(ChargeOutcome::Unknown, $gatewayRef, ChargeResult::NOT_FOUND);
        }
        $paid = $this->firstPaidPayment($payments);

        return $this->paymentResult($paid ?? $payments[array_key_last($payments)], $gatewayRef);
    }

    private function orderByReceipt(string $receipt): ?string
    {
        $orders = $this->api()->order->all(['receipt' => $receipt]);

        return isset($orders['items'][0]['id']) ? (string) $orders['items'][0]['id'] : null;
    }

    /** A charge that needs approval is refused before Razorpay is asked, so without a reference nothing is waiting there. */
    public function cancelCharge(?string $gatewayRef): bool
    {
        return $gatewayRef === null;
    }

    /** @param array<string, mixed> $payment */
    private function paymentResult(array $payment, string $orderId): ChargeResult
    {
        $status = (string) ($payment['status'] ?? '');
        $outcome = match ($status) {
            'captured' => ChargeOutcome::Succeeded,
            'failed' => ChargeOutcome::Declined,
            'created', 'authorized' => ChargeOutcome::Pending,
            default => ChargeOutcome::Unknown,
        };
        $reason = (string) ($payment['error_reason'] ?? $payment['error_description'] ?? '');

        return new ChargeResult(
            outcome: $outcome,
            gatewayRef: $orderId !== '' ? $orderId : null,
            declineCode: $outcome === ChargeOutcome::Declined ? (string) ($payment['error_reason'] ?? $payment['error_code'] ?? '') : null,
            hardDecline: $outcome === ChargeOutcome::Declined && $this->isMandateGone($reason),
            amountMinor: isset($payment['amount']) ? (int) $payment['amount'] : null,
            currency: isset($payment['currency']) ? strtoupper((string) $payment['currency']) : null,
            reason: $reason !== '' ? $reason : null,
        );
    }

    private function isMandateGone(string $reason): bool
    {
        $reason = strtolower($reason);
        foreach (self::MANDATE_GONE as $code) {
            if (str_contains($reason, $code) || str_contains($reason, str_replace('_', ' ', $code))) {
                return true;
            }
        }

        return str_contains($reason, 'not active');
    }

    /** @return list<array<string, mixed>> */
    private function orderPayments(string $orderId): array
    {
        $items = $this->api()->order->fetch($orderId)->payments()->toArray()['items'] ?? [];

        return array_values(array_filter($items, 'is_array'));
    }

    /**
     * @param  list<array<string, mixed>>  $payments
     * @return array<string, mixed>|null
     */
    private function firstPaidPayment(array $payments): ?array
    {
        foreach ($payments as $payment) {
            if (in_array($payment['status'] ?? '', ['captured', 'authorized'], true)) {
                return $payment;
            }
        }

        return null;
    }

    private function api(): Api
    {
        if ($this->client === null && ($this->keyId === '' || $this->keySecret === '')) {
            throw new PaymentException('Razorpay credentials are not configured.');
        }

        return $this->client ?? new Api($this->keyId, $this->keySecret);
    }

    /**
     * @param  array<string, scalar>  $metadata
     * @return array<string, string>
     */
    private function stringMetadata(array $metadata): array
    {
        return array_map(static fn (bool|float|int|string $v): string => (string) $v, $metadata);
    }
}
