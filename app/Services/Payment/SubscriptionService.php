<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Plugins\Payment\Contracts\SubscriptionGateway;
use App\Plugins\Payment\Dto\Customer;
use App\Plugins\Payment\Dto\PaymentMethodInfo;
use App\Plugins\Payment\Dto\SubscriptionApproval;
use App\Plugins\Payment\Dto\SubscriptionCapabilities;
use App\Plugins\Payment\Dto\SubscriptionRequest;
use App\Plugins\Payment\Dto\SubscriptionSnapshot;
use App\Plugins\Payment\Dto\SubscriptionResult;
use App\Plugins\Payment\Exceptions\PaymentException;

/**
 * Generalized recurring-subscription processing.
 *
 * The subscription counterpart to {@see PaymentService}: domain-agnostic, it
 * reuses the same configured gateway manager and drives the package's
 * {@see SubscriptionGateway} drivers with plain value objects. It knows nothing
 * about plans, orders, invoices or the Subscription model — callers (the autopay
 * adapters) build the {@see SubscriptionRequest} and interpret the result.
 */
class SubscriptionService
{
    public function __construct(private readonly PaymentService $payments)
    {
    }

    /**
     * Open a recurring subscription on a gateway.
     *
     * @throws PaymentException
     */
    public function createSubscription(string $gateway, SubscriptionRequest $request): SubscriptionResult
    {
        return $this->gateway($gateway)->createSubscription($request);
    }

    /**
     * Cancel a subscription at the gateway.
     *
     * @throws PaymentException
     */
    public function cancelSubscription(string $gateway, string $subscriptionId): SubscriptionResult
    {
        return $this->gateway($gateway)->cancelSubscription($subscriptionId);
    }

    /**
     * Ensure a subscription bills the requested amount/interval going forward.
     *
     * @throws PaymentException
     */
    public function updateSubscriptionPrice(string $gateway, string $subscriptionId, SubscriptionRequest $request): SubscriptionResult
    {
        return $this->gateway($gateway)->updateSubscriptionPrice($subscriptionId, $request);
    }

    /** Whether the gateway is configured and does recurring billing. */
    public function supports(string $gateway): bool
    {
        $manager = $this->payments->manager();

        return $manager->has($gateway) && $manager->gateway($gateway) instanceof SubscriptionGateway;
    }

    /** @throws PaymentException */
    public function capabilities(string $gateway): SubscriptionCapabilities
    {
        return $this->gateway($gateway)->capabilities();
    }

    /** @throws PaymentException */
    public function fetchSubscription(string $gateway, string $subscriptionId): SubscriptionSnapshot
    {
        return $this->gateway($gateway)->fetchSubscription($subscriptionId);
    }

    /**
     * @param  array<string, scalar>  $metadata
     *
     * @throws PaymentException
     */
    public function startPaymentMethodChange(string $gateway, ?string $customerReference, ?Customer $customer, array $metadata = []): SubscriptionApproval
    {
        return $this->gateway($gateway)->startPaymentMethodChange($customerReference, $customer, $metadata);
    }

    /** @throws PaymentException */
    public function completePaymentMethodChange(string $gateway, string $setupReference, ?string $subscriptionId): PaymentMethodInfo
    {
        return $this->gateway($gateway)->completePaymentMethodChange($setupReference, $subscriptionId);
    }

    /**
     * Resolve a gateway and assert it supports subscriptions.
     *
     * @throws PaymentException
     */
    private function gateway(string $gateway): SubscriptionGateway
    {
        $driver = $this->payments->manager()->gateway($gateway);

        if (! $driver instanceof SubscriptionGateway) {
            throw new PaymentException(sprintf('Payment gateway [%s] does not support subscriptions.', $gateway));
        }

        return $driver;
    }
}
