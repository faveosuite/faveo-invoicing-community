<?php

declare(strict_types=1);

namespace App\Plugins\Payment\Contracts;

use App\Plugins\Payment\Dto\ChargeRequest;
use App\Plugins\Payment\Dto\ChargeResult;
use App\Plugins\Payment\Dto\Customer;
use App\Plugins\Payment\Dto\RecurringCapabilities;
use App\Plugins\Payment\Dto\SavedMethod;
use App\Plugins\Payment\Dto\SetupOptions;
use App\Plugins\Payment\Dto\SetupSession;
use App\Plugins\Payment\Exceptions\PaymentException;

/**
 * Gateways that can keep a payment method (card, mandate) and charge it later without the
 * customer present. The application decides when and how much; the gateway only collects.
 *
 * charge() and fetchCharge() never throw for a gateway's answer: every answer, including
 * "no answer", is a ChargeResult. Webhooks still go through PaymentGateway::parseWebhook(),
 * which may return ChargeResult (metadata attempt_key) and MethodEvent items.
 */
interface RecurringPaymentGateway
{
    public function recurringCapabilities(): RecurringCapabilities;

    /** @throws PaymentException */
    public function startMethodSetup(Customer $customer, ?string $customerRef, SetupOptions $options): SetupSession;

    /** @throws PaymentException when the setup did not succeed */
    public function completeMethodSetup(string $reference): SavedMethod;

    /** @throws PaymentException */
    public function removeMethod(string $customerRef, string $methodRef): void;

    public function charge(ChargeRequest $request): ChargeResult;

    /** What really happened to a charge, looked up by our key or the gateway's reference. */
    public function fetchCharge(string $idempotencyKey, ?string $gatewayRef): ChargeResult;

    /** Stops a charge that waits for the customer's approval. True only when it can no longer take money. */
    public function cancelCharge(?string $gatewayRef): bool;
}
