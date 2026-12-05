<?php

declare(strict_types=1);

namespace Tests\Fakes;

use App\Plugins\Payment\Contracts\PaymentGateway;
use App\Plugins\Payment\Contracts\SubscriptionGateway;
use App\Plugins\Payment\Dto\Customer;
use App\Plugins\Payment\Dto\PaymentMethodInfo;
use App\Plugins\Payment\Dto\PaymentRequest;
use App\Plugins\Payment\Dto\PaymentResult;
use App\Plugins\Payment\Dto\PaymentSession;
use App\Plugins\Payment\Dto\SubscriptionApproval;
use App\Plugins\Payment\Dto\SubscriptionCapabilities;
use App\Plugins\Payment\Dto\SubscriptionRequest;
use App\Plugins\Payment\Dto\SubscriptionResult;
use App\Plugins\Payment\Dto\SubscriptionSnapshot;
use App\Plugins\Payment\Exceptions\PaymentException;
use App\Services\Payment\PaymentService;
use Mockery;
use Throwable;

/** An in-memory subscription gateway for app tests. Records every call in $calls. */
final class FakeSubscriptionGateway implements PaymentGateway, SubscriptionGateway
{
    /** @var list<SubscriptionResult> */
    public array $createResults = [];

    /** @var array<string, SubscriptionSnapshot> */
    public array $snapshots = [];

    /** @var list<array{0: string, 1: array<int|string, mixed>}> */
    public array $calls = [];

    public ?Throwable $failNext = null;

    /** @var list<\App\Plugins\Payment\Dto\PaymentEvent|\App\Plugins\Payment\Dto\RenewalEvent> */
    public array $webhookEvents = [];

    /** Like Razorpay before the first charge: the gateway cannot change the price yet. */
    public bool $priceChangeWaits = false;

    public function __construct(public string $gatewayName, public SubscriptionCapabilities $capabilities)
    {
    }

    /** Registers the fake under $name in every PaymentService the container builds; other gateways stay real. */
    public static function install(string $name = 'Stripe', ?SubscriptionCapabilities $caps = null): self
    {
        $fake = new self($name, $caps ?? new SubscriptionCapabilities([1, 3, 6, 12, 24, 36], 730, 60, true, false));
        // Gateways installed earlier in the same test stay installed.
        $fakes = app()->bound('fake.gateways') ? app('fake.gateways') : [];
        $fakes[$name] = $fake;
        app()->instance('fake.gateways', $fakes);
        $payments = Mockery::mock(PaymentService::class)->makePartial();
        $payments->shouldReceive('manager')->andReturnUsing(function () use ($fakes) {
            $manager = (new PaymentService)->manager();
            foreach ($fakes as $n => $f) {
                $manager->register($n, fn (): self => $f);
            }

            return $manager;
        });
        $payments->shouldReceive('parseWebhook')->andReturnUsing(fn () => $fake->webhookEvents);
        app()->instance(PaymentService::class, $payments);

        return $fake;
    }

    /** @param array<int|string, mixed> $args */
    private function record(string $method, array $args): void
    {
        $this->calls[] = [$method, $args];
        if ($this->failNext !== null) {
            $e = $this->failNext;
            $this->failNext = null;
            throw $e;
        }
    }

    /** @return list<array<int|string, mixed>> */
    public function callsTo(string $method): array
    {
        return array_values(array_map(fn (array $c): array => $c[1], array_filter($this->calls, fn (array $c): bool => $c[0] === $method)));
    }

    public function name(): string
    {
        return $this->gatewayName;
    }

    public function capabilities(): SubscriptionCapabilities
    {
        return $this->capabilities;
    }

    public function createSubscription(SubscriptionRequest $request): SubscriptionResult
    {
        $this->record('createSubscription', [$request]);
        $result = array_shift($this->createResults)
            ?? new SubscriptionResult($this->gatewayName, 'sub_fake_'.count($this->calls), 'setting_up', [],
                new SubscriptionApproval('stripe_setup_intent', 'seti_fake', ['client_secret' => 'seti_fake_secret']), $request->firstChargeAt, $request->customerReference ?? 'cus_fake', 'price_fake');
        if ($result->id !== null && ! isset($this->snapshots[$result->id])) {
            $this->snapshots[$result->id] = new SubscriptionSnapshot($result->id, $result->status, $result->currentPeriodEnd, approval: $result->approval, customerReference: $result->customerReference);
        }

        return $result;
    }

    public function fetchSubscription(string $subscriptionId): SubscriptionSnapshot
    {
        $this->record('fetchSubscription', [$subscriptionId]);

        return $this->snapshots[$subscriptionId] ?? throw new PaymentException('No such subscription: '.$subscriptionId);
    }

    public function cancelSubscription(string $subscriptionId): SubscriptionResult
    {
        $this->record('cancelSubscription', [$subscriptionId]);
        $old = $this->snapshots[$subscriptionId] ?? null;
        $this->snapshots[$subscriptionId] = new SubscriptionSnapshot($subscriptionId, 'cancelled', $old?->currentPeriodEnd);

        return new SubscriptionResult($this->gatewayName, $subscriptionId, 'cancelled');
    }

    public function updateSubscriptionPrice(string $subscriptionId, SubscriptionRequest $request): SubscriptionResult
    {
        $this->record('updateSubscriptionPrice', [$subscriptionId, $request]);

        return new SubscriptionResult($this->gatewayName, $subscriptionId, $this->snapshots[$subscriptionId]->status ?? 'active',
            priceReference: $this->priceChangeWaits ? null : 'price_fake_'.$request->amountMinor);
    }

    /** @param array<string, scalar> $metadata */
    public function startPaymentMethodChange(?string $customerReference, ?Customer $customer, array $metadata = []): SubscriptionApproval
    {
        $this->record('startPaymentMethodChange', [$customerReference, $customer, $metadata]);

        return new SubscriptionApproval('stripe_setup_intent', 'seti_change', ['client_secret' => 'seti_change_secret']);
    }

    public function completePaymentMethodChange(string $setupReference, ?string $subscriptionId): PaymentMethodInfo
    {
        $this->record('completePaymentMethodChange', [$setupReference, $subscriptionId]);

        return new PaymentMethodInfo('pm_new', 'Visa ending 4242', 'cus_fake');
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        throw new PaymentException('Not used by the fake');
    }

    public function capturePayment(array $payload): PaymentResult
    {
        throw new PaymentException('Not used by the fake');
    }

    public function refundPayment(string $reference, ?float $amount = null): PaymentResult
    {
        throw new PaymentException('Not used by the fake');
    }

    public function getPaymentStatus(string $reference): string
    {
        return 'unknown';
    }

    public function verifyWebhook(string $rawPayload, string $signature): bool
    {
        return true;
    }

    public function supportedCurrencies(): array
    {
        return ['USD', 'INR', 'EUR'];
    }

    public function parseWebhook(array $event): array
    {
        return $this->webhookEvents;
    }

    public function fetchPayment(string $reference): PaymentResult
    {
        throw new PaymentException('Not used by the fake');
    }
}
