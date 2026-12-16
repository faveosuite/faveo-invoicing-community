<?php

declare(strict_types=1);

namespace App\Billing\Migration;

use App\Plugins\Payment\Dto\SavedMethod;
use App\Plugins\Payment\Exceptions\PaymentException;
use App\Plugins\Payment\Gateways\RazorpayGateway;
use App\Plugins\Payment\Gateways\StripeGateway;
use App\Services\Payment\PaymentService;

/**
 * Gateway calls for auto-renewals made before the billing engine (gateway subscriptions). Only the
 * move to the engine and the clean-up of an old subscription use them; they go once the old
 * subscriptions are gone.
 */
class LegacyGateways
{
    public function __construct(private readonly PaymentService $payments)
    {
    }

    /** @return array{status: string, customer: string|null, payment_method: string|null, period_end: int|null} */
    public function stripeSubscription(string $id): array
    {
        return $this->stripe()->legacySubscription($id);
    }

    public function stripeMethod(string $customerRef, string $methodRef): SavedMethod
    {
        return $this->stripe()->savedMethodFor($customerRef, $methodRef);
    }

    /** The card a past checkout saved for later (setup_future_usage). */
    public function stripeIntentMethod(string $paymentIntentId): SavedMethod
    {
        return $this->stripe()->completeMethodSetup($paymentIntentId);
    }

    /** True once the old subscription is cancelled at the gateway (and confirmed). */
    public function cancel(string $gateway, string $id): bool
    {
        $driver = $this->payments->manager()->gateway($gateway);

        return match (true) {
            $driver instanceof StripeGateway, $driver instanceof RazorpayGateway => $driver->cancelLegacySubscription($id),
            default => false,
        };
    }

    private function stripe(): StripeGateway
    {
        $driver = $this->payments->manager()->gateway('Stripe');

        return $driver instanceof StripeGateway ? $driver : throw new PaymentException('Stripe is not available.');
    }
}
