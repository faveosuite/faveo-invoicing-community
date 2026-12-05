<?php

declare(strict_types=1);

namespace App\Plugins\Payment\Contracts;

use App\Plugins\Payment\Dto\Customer;
use App\Plugins\Payment\Dto\PaymentMethodInfo;
use App\Plugins\Payment\Dto\SubscriptionApproval;
use App\Plugins\Payment\Dto\SubscriptionCapabilities;
use App\Plugins\Payment\Dto\SubscriptionRequest;
use App\Plugins\Payment\Dto\SubscriptionResult;
use App\Plugins\Payment\Dto\SubscriptionSnapshot;
use App\Plugins\Payment\Exceptions\PaymentException;

/**
 * Contract for gateways that support recurring subscriptions.
 *
 * Separate from {@see PaymentGateway} (one-time payments) because not every
 * gateway does recurring billing, and the lifecycle differs. A driver may
 * implement both. Like the rest of the package, implementations are
 * application-agnostic: they take a plain {@see SubscriptionRequest} and return a
 * plain {@see SubscriptionResult}, depending only on their vendor SDK.
 *
 * Gateway calls throw {@see PaymentException} on
 * failure.
 */
interface SubscriptionGateway
{
    /**
     * Open a recurring subscription and return the gateway's subscription record.
     *
     * @throws PaymentException
     */
    public function createSubscription(SubscriptionRequest $request): SubscriptionResult;

    /**
     * Cancel a subscription at the gateway. Returns the cancelled record. Idempotent: cancelling
     * an already-cancelled subscription succeeds.
     *
     * @throws PaymentException
     */
    public function cancelSubscription(string $subscriptionId): SubscriptionResult;

    /**
     * Ensure a subscription bills the requested amount/interval going forward.
     *
     * Idempotent: when the subscription already bills the requested price it is
     * left untouched, and an inactive subscription is not modified. When a price
     * change leaves the subscription inactive the driver cancels it and flags
     * SubscriptionResult::$raw['cancelled'] = true so the caller can mirror that.
     *
     * @throws PaymentException
     */
    public function updateSubscriptionPrice(string $subscriptionId, SubscriptionRequest $request): SubscriptionResult;

    /** What this gateway's recurring billing supports. */
    public function capabilities(): SubscriptionCapabilities;

    /**
     * Read the subscription as the gateway sees it now, normalised.
     *
     * @throws PaymentException
     */
    public function fetchSubscription(string $subscriptionId): SubscriptionSnapshot;

    /**
     * Start saving a new payment method for an existing customer (the customer approves it once).
     *
     * @param  array<string, scalar>  $metadata
     *
     * @throws PaymentException
     */
    public function startPaymentMethodChange(?string $customerReference, ?Customer $customer, array $metadata = []): SubscriptionApproval;

    /**
     * Finish a payment-method change and, when a subscription id is given, make it that subscription's method.
     *
     * @throws PaymentException
     */
    public function completePaymentMethodChange(string $setupReference, ?string $subscriptionId): PaymentMethodInfo;
}
