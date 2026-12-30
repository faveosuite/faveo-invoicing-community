<?php

declare(strict_types=1);

namespace Tests\Fakes;

use App\Plugins\Payment\Contracts\PaymentGateway;
use App\Plugins\Payment\Contracts\RecurringPaymentGateway;
use App\Plugins\Payment\Dto\ChargeOutcome;
use App\Plugins\Payment\Dto\ChargeRequest;
use App\Plugins\Payment\Dto\ChargeResult;
use App\Plugins\Payment\Dto\Customer;
use App\Plugins\Payment\Dto\PaymentRequest;
use App\Plugins\Payment\Dto\PaymentResult;
use App\Plugins\Payment\Dto\PaymentSession;
use App\Plugins\Payment\Dto\RecurringCapabilities;
use App\Plugins\Payment\Dto\SavedMethod;
use App\Plugins\Payment\Dto\SetupOptions;
use App\Plugins\Payment\Dto\SetupSession;
use App\Plugins\Payment\Exceptions\PaymentException;
use App\Services\Payment\PaymentService;
use Closure;
use Mockery;
use Throwable;

/**
 * An in-memory recurring gateway for app tests. charge() returns the scripted results in order
 * (Succeeded when the script is empty) and records every request.
 */
final class FakeRecurringGateway implements PaymentGateway, RecurringPaymentGateway
{
    /** @var list<ChargeResult> */
    private array $script = [];

    /** @var list<ChargeRequest> */
    private array $charges = [];

    /** @var array<string, ChargeResult> fetchCharge answers by idempotency key */
    public array $fetchResults = [];

    /** @var list<string> */
    public array $removed = [];

    /** @var list<mixed> */
    public array $webhookEvents = [];

    public ?SavedMethod $nextSavedMethod = null;

    /** The gateway customer the last setup was started for: the method saved next belongs to it, as at a real gateway. */
    private ?string $setupCustomer = null;

    private ?Throwable $throwNext = null;

    /** Runs inside charge() before answering, e.g. to assert what the database holds at that moment. */
    public ?Closure $beforeCharge = null;

    public function __construct(public string $gatewayName, public RecurringCapabilities $capabilities)
    {
    }

    /** Registers the fake under $name in every PaymentService the container builds; other gateways stay real. */
    public static function install(string $name = 'Stripe', ?RecurringCapabilities $caps = null): self
    {
        $fake = new self($name, $caps ?? new RecurringCapabilities(['USD', 'INR', 'EUR'], ['card'], false, 0, null, null, 3));
        $fakes = app()->bound('fake.gateways') ? app('fake.gateways') : [];
        $fakes[$name] = $fake;
        app()->instance('fake.gateways', $fakes);
        $payments = Mockery::mock(PaymentService::class)->makePartial();
        $payments->shouldReceive('manager')->andReturnUsing(function () use ($fakes) {
            $manager = (new PaymentService)->manager();
            foreach ($fakes as $n => $f) {
                $manager->register($n, fn () => $f);
            }

            return $manager;
        });
        app()->instance(PaymentService::class, $payments);

        return $fake;
    }

    public function willReturn(ChargeOutcome|ChargeResult ...$results): self
    {
        foreach ($results as $r) {
            $this->script[] = $r instanceof ChargeResult ? $r : new ChargeResult($r, 'ch_'.(count($this->script) + 1));
        }

        return $this;
    }

    public function throwOnNextCharge(Throwable $e): self
    {
        $this->throwNext = $e;

        return $this;
    }

    /** @return list<ChargeRequest> */
    public function charges(): array
    {
        return $this->charges;
    }

    public function name(): string
    {
        return $this->gatewayName;
    }

    public function recurringCapabilities(): RecurringCapabilities
    {
        return $this->capabilities;
    }

    public function startMethodSetup(Customer $customer, ?string $customerRef, SetupOptions $options): SetupSession
    {
        $this->setupCustomer = $customerRef ?? 'cus_fake';

        return new SetupSession('setup_1', ['client_secret' => 'secret_1', 'customer_ref' => $this->setupCustomer]);
    }

    public function completeMethodSetup(string $reference): SavedMethod
    {
        $m = $this->nextSavedMethod ?? new SavedMethod('cus_fake', 'pm_'.$reference, 'card', 'visa', '4242', 12, (int) date('Y') + 3);

        return $this->setupCustomer === null ? $m : new SavedMethod($this->setupCustomer, $m->methodRef, $m->type, $m->brand, $m->last4, $m->expMonth, $m->expYear,
            $m->mandateRef, $m->mandateMaxMinor, $m->mandateCurrency, $m->mandateStatus, $m->mandateExpiresAt, $m->offSessionCapable, $m->fingerprint);
    }

    public function removeMethod(string $customerRef, string $methodRef): void
    {
        $this->removed[] = $methodRef;
    }

    public function charge(ChargeRequest $request): ChargeResult
    {
        $this->charges[] = $request;
        if ($this->beforeCharge !== null) {
            ($this->beforeCharge)($request);
        }
        if ($this->throwNext !== null) {
            $e = $this->throwNext;
            $this->throwNext = null;

            throw $e;
        }

        return array_shift($this->script) ?? new ChargeResult(ChargeOutcome::Succeeded, 'ch_'.count($this->charges));
    }

    public function fetchCharge(string $idempotencyKey, ?string $gatewayRef): ChargeResult
    {
        return $this->fetchResults[$idempotencyKey] ?? new ChargeResult(ChargeOutcome::Unknown, $gatewayRef);
    }

    /** @var list<string|null> */
    public array $cancelled = [];

    public bool $canCancel = true;

    public function cancelCharge(?string $gatewayRef): bool
    {
        $this->cancelled[] = $gatewayRef;

        return $this->canCancel;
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
        return $this->capabilities->currencies;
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
