<?php

namespace App\Plugins\Payment\Gateways;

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
use App\Plugins\Payment\Exceptions\SignatureVerificationException;
use App\Plugins\Payment\Support\Money;
use Razorpay\Api\Api;
use Razorpay\Api\Errors\Error;
use Razorpay\Api\Errors\SignatureVerificationError;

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
final readonly class RazorpayGateway implements PaymentGateway, SubscriptionGateway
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
        try {
            $order = $this->api()->order->create([
                'receipt' => $request->reference,
                'amount' => Money::toMinor($request->amount, $request->currency),
                'currency' => $request->currency,
                'payment_capture' => 1,
                'notes' => $this->stringMetadata($request->metadata),
            ]);
        } catch (Error $error) {
            throw new PaymentException($error->getMessage(), (int) $error->getCode(), $error);
        }

        return new PaymentSession(
            gateway: $this->name(),
            id: $order['id'],
            clientConfig: $this->checkoutConfig($order['id'], (int) $order['amount'], (string) $order['currency'], $request),
            raw: $order->toArray(),
        );
    }

    /** Open Checkout again for an order already created for this payment, so a second click can't pay twice. */
    public function resumePayment(string $orderId, PaymentRequest $request): PaymentSession
    {
        return new PaymentSession(
            gateway: $this->name(),
            id: $orderId,
            clientConfig: $this->checkoutConfig($orderId, Money::toMinor($request->amount, $request->currency), $request->currency, $request),
        );
    }

    /** @return array<string, mixed> */
    private function checkoutConfig(string $orderId, int $amountMinor, string $currency, PaymentRequest $request): array
    {
        return [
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
     * @return list<PaymentEvent|RenewalEvent>
     */
    public function parseWebhook(array $event): array
    {
        $type = $event['event'] ?? '';
        $payment = $event['payload']['payment']['entity'] ?? [];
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
     * @param  array<mixed>  $event
     * @return list<RenewalEvent>
     */
    private function renewalEvents(string $type, array $event): array
    {
        $subscription = $event['payload']['subscription']['entity'] ?? [];
        $id = (string) ($subscription['id'] ?? '');
        if ($id === '') {
            return [];
        }
        $periodEnd = isset($subscription['current_end']) ? (int) $subscription['current_end'] : null;
        $at = isset($event['created_at']) ? (int) $event['created_at'] : null;
        $payment = $event['payload']['payment']['entity'] ?? [];

        $renewal = match ($type) {
            'subscription.authenticated', 'subscription.activated' => new RenewalEvent(RenewalEvent::ACTIVATED, $id, periodEnd: $periodEnd, occurredAt: $at),
            'subscription.charged' => isset($payment['id']) ? new RenewalEvent(RenewalEvent::RENEWED, $id, (string) $payment['id'], (int) ($payment['amount'] ?? 0),
                strtoupper((string) ($payment['currency'] ?? '')), $periodEnd, paymentMethodLabel: $this->paymentMethodLabel($payment), occurredAt: $at) : null,
            'subscription.pending' => new RenewalEvent(RenewalEvent::PAYMENT_FAILED, $id, reason: 'Payment pending, Razorpay is retrying', occurredAt: $at),
            // Halted is not cancelled: a payment can still revive it (design 7.3); the reconciler gives up after the grace period.
            'subscription.halted' => new RenewalEvent(RenewalEvent::PAYMENT_FAILED, $id, reason: 'Razorpay stopped retrying', occurredAt: $at),
            'subscription.cancelled', 'subscription.completed' => new RenewalEvent(RenewalEvent::CANCELLED, $id, occurredAt: $at),
            default => null,
        };

        return $renewal === null ? [] : [$renewal];
    }

    /** @param array<mixed> $payment */
    private function paymentMethodLabel(array $payment): ?string
    {
        $method = (string) ($payment['method'] ?? '');

        return match (true) {
            $method === '' => null,
            $method === 'card' && isset($payment['card']['last4']) => 'Card •••• '.$payment['card']['last4'],
            default => strtoupper($method),
        };
    }

    public function fetchSubscription(string $subscriptionId): SubscriptionSnapshot
    {
        try {
            $sub = $this->api()->subscription->fetch($subscriptionId)->toArray();
            $status = match ((string) ($sub['status'] ?? '')) {
                'created' => 'setting_up',
                'authenticated', 'active' => 'active',
                'pending', 'halted' => 'past_due',
                'cancelled', 'completed', 'expired' => 'cancelled',
                default => 'setting_up',
            };
            $shortUrl = isset($sub['short_url']) ? (string) $sub['short_url'] : null;
            $paid = $status === 'setting_up' ? [] : array_values(array_filter(
                $this->api()->invoice->all(['subscription_id' => $subscriptionId])->toArray()['items'] ?? [],
                static fn (array $i): bool => ($i['status'] ?? '') === 'paid' && ! empty($i['payment_id']),
            ));
            usort($paid, static fn (array $a, array $b): int => (int) ($b['paid_at'] ?? 0) <=> (int) ($a['paid_at'] ?? 0));
            $latest = $paid[0] ?? null;
            $periodEnd = $sub['current_end'] ?? $sub['charge_at'] ?? $sub['start_at'] ?? null;
        } catch (Error $error) {
            throw new PaymentException($error->getMessage(), (int) $error->getCode(), $error);
        }

        return new SubscriptionSnapshot(
            id: (string) ($sub['id'] ?? $subscriptionId),
            status: $status,
            currentPeriodEnd: $periodEnd === null ? null : (int) $periodEnd,
            actionUrl: $status === 'setting_up' ? $shortUrl : null,
            latestChargeId: $latest['payment_id'] ?? null,
            latestChargeAmountMinor: isset($latest['amount_paid']) ? (int) $latest['amount_paid'] : null,
            latestChargeCurrency: isset($latest['currency']) ? strtoupper((string) $latest['currency']) : null,
            latestChargePeriodEnd: isset($latest['billing_end']) ? (int) $latest['billing_end'] : null,
            customerReference: isset($sub['customer_id']) ? (string) $sub['customer_id'] : null,
            approval: $status === 'setting_up' ? new SubscriptionApproval('razorpay_subscription', $subscriptionId, ['subscription_id' => $subscriptionId, 'key' => $this->keyId], $shortUrl) : null,
            raw: $sub,
        );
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

    /**
     * The customer authorises now in the popup; the first charge is at start_at (the order's expiry).
     * No upfront addon: the current period is already paid. Razorpay has no plan lookup, so one plan per subscription.
     */
    public function createSubscription(SubscriptionRequest $request): SubscriptionResult
    {
        try {
            $api = $this->api();
            // Banks reject mandates spanning more than 20 years.
            ['period' => $period, 'interval' => $interval, 'totalCount' => $totalCount] = $this->planPeriod($request->intervalMonths);

            $plan = $api->plan->create(['period' => $period, 'interval' => $interval,
                'item' => ['name' => $request->planName, 'amount' => $request->amountMinor, 'currency' => $request->currency]]);

            $startAt = (int) $request->firstChargeAt;
            // Already due (an overdue order changing its payment method): no start_at, so Razorpay charges on approval.
            $dueNow = $startAt - time() < 1800;
            // Unapproved by then, Razorpay expires it; never after the first charge is due.
            $expireBy = $dueNow ? ($request->approvalDeadline ?? time() + 7 * 86400) : min($request->approvalDeadline ?? $startAt - 900, $startAt - 900);
            $subscription = $api->subscription->create(array_filter([
                'plan_id' => $plan['id'],
                'total_count' => $totalCount,
                'quantity' => 1,
                'start_at' => $dueNow ? null : $startAt,
                'expire_by' => $expireBy,
                'customer_notify' => 1,
                'notes' => $this->stringMetadata($request->metadata),
            ], fn ($v): bool => $v !== null));

            return new SubscriptionResult($this->name(), $subscription['id'], (string) $subscription['status'], $subscription->toArray(),
                approval: new SubscriptionApproval('razorpay_subscription', (string) $subscription['id'],
                    ['subscription_id' => (string) $subscription['id'], 'key' => $this->keyId, 'name' => $this->checkoutName],
                    $subscription['short_url'] ?? null),
                currentPeriodEnd: $startAt, priceReference: (string) $plan['id']);
        } catch (Error $error) {
            throw new PaymentException($error->getMessage(), (int) $error->getCode(), $error);
        }
    }

    /** @return array{period: string, interval: int, totalCount: int} */
    private function planPeriod(int $months): array
    {
        $months = max(1, $months);

        return $months % 12 === 0
            ? ['period' => 'yearly', 'interval' => intdiv($months, 12), 'totalCount' => max(1, intdiv(20, intdiv($months, 12)))]
            : ['period' => 'monthly', 'interval' => $months, 'totalCount' => min(100, intdiv(240, $months))];
    }

    public function capabilities(): SubscriptionCapabilities
    {
        return new SubscriptionCapabilities([1, 3, 6, 12], 400, 15, false, true);
    }

    /**
     * @param  array<string, scalar>  $metadata
     */
    public function startPaymentMethodChange(?string $customerReference, ?Customer $customer, array $metadata = []): SubscriptionApproval
    {
        throw new PaymentException('Razorpay changes the payment method by replacing the subscription');
    }

    public function completePaymentMethodChange(string $setupReference, ?string $subscriptionId): PaymentMethodInfo
    {
        throw new PaymentException('Razorpay changes the payment method by replacing the subscription');
    }

    public function cancelSubscription(string $subscriptionId): SubscriptionResult
    {
        try {
            $current = $this->api()->subscription->fetch($subscriptionId);
            // Cancelling twice is not an error: already ended is what was asked for.
            if (in_array($current['status'], ['cancelled', 'completed', 'expired'], true)) {
                return new SubscriptionResult($this->name(), $subscriptionId, 'cancelled', $current->toArray());
            }
            $subscription = $current->cancel();

            return new SubscriptionResult(
                gateway: $this->name(),
                id: $subscription['id'] ?? $subscriptionId,
                status: (string) ($subscription['status'] ?? 'cancelled'),
                raw: $subscription->toArray(),
            );
        } catch (Error $error) {
            throw new PaymentException($error->getMessage(), (int) $error->getCode(), $error);
        }
    }

    public function updateSubscriptionPrice(string $subscriptionId, SubscriptionRequest $request): SubscriptionResult
    {
        try {
            $api = $this->api();
            $current = $api->subscription->fetch($subscriptionId);
            $currentPlan = $api->plan->fetch($current['plan_id']);
            ['period' => $period, 'interval' => $interval] = $this->planPeriod($request->intervalMonths);

            // Already billing the requested price/interval — nothing to do.
            if ((int) $currentPlan->item->amount === $request->amountMinor
                && $currentPlan->item->currency === $request->currency
                && (string) $currentPlan->period === $period
                && (int) $currentPlan->interval === $interval) {
                return new SubscriptionResult($this->name(), $current['id'], (string) $current['status'], $current->toArray(), priceReference: (string) $current['plan_id']);
            }

            // Razorpay can only re-plan an active subscription.
            if ($current['status'] !== 'active') {
                return new SubscriptionResult($this->name(), $current['id'], (string) $current['status'], $current->toArray());
            }

            $plan = $api->plan->create([
                'period' => $period,
                'interval' => $interval,
                'item' => [
                    'name' => $request->planName,
                    'amount' => $request->amountMinor,
                    'currency' => $request->currency,
                ],
            ]);

            $updated = $api->subscription->fetch($subscriptionId)->update([
                'plan_id' => $plan['id'],
                'quantity' => 1,
                'remaining_count' => $current['remaining_count'],
                'customer_notify' => 0, // we email the customer ourselves (AutoRenewalNotifier::amountChanged)
                'schedule_change_at' => 'cycle_end',
            ]);

            return new SubscriptionResult($this->name(), $updated['id'], (string) $updated['status'], $updated->toArray(), priceReference: (string) $plan['id']);
        } catch (Error $error) {
            throw new PaymentException($error->getMessage(), (int) $error->getCode(), $error);
        }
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
