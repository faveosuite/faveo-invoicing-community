<?php

declare(strict_types=1);

namespace App\Http\Controllers\Front;

use App\Billing\Payments\PaymentMethod;
use App\Billing\Payments\PaymentMethodService;
use App\Http\Controllers\Controller;
use App\Model\Common\StatusSetting;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Contracts\GatewayDescriptor;
use App\Plugins\Payment\Dto\SetupOptions;
use App\Plugins\Payment\Exceptions\PaymentException;
use App\Services\Payment\PaymentService;
use App\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** The customer's saved cards and mandates. */
class PaymentMethodController extends Controller
{
    /** Mandates allow at least ₹15,000 (the approval-free limit), or 2× the customer's largest renewal. */

    public function __construct(private readonly PaymentMethodService $methods, private readonly PaymentService $payments)
    {
    }

    /** GET client/payment-methods */
    public function index(): JsonResponse
    {
        $user = $this->user();
        $methods = PaymentMethod::where('user_id', $user->id)->where('status', '!=', PaymentMethod::REMOVED)->orderByDesc('is_default')->latest('id')->get();
        $currency = getCurrencyForClient((string) $user->country);

        return successResponse('', [
            'methods' => $methods->map(fn (PaymentMethod $m): array => [
                'id' => $m->id, 'label' => $m->label(), 'gateway' => ucfirst($m->gateway), 'type' => $m->type, 'brand' => $m->brand,
                'last4' => $m->last4, 'expires' => $m->usableUntil()?->format('m/Y'), 'is_default' => $m->is_default, 'status' => $m->status,
                'mandate_max' => $m->mandate_max_minor !== null ? currencyFormat(\App\Plugins\Payment\Support\Money::fromMinor($m->mandate_max_minor, (string) $m->mandate_currency), (string) $m->mandate_currency) : null,
                'auto_charge' => $m->off_session_capable,
            ])->values(),
            'gateways' => $this->setupGateways($currency),
        ]);
    }

    /** POST client/payment-methods/setup {gateway, method?} */
    public function setup(Request $request): JsonResponse
    {
        $user = $this->user();
        $gateway = (string) $request->input('gateway');
        if (! in_array(strtolower($gateway), array_map('strtolower', array_column($this->setupGateways(getCurrencyForClient((string) $user->country)), 'name')), true)) {
            return errorResponse(__('message.no_permission_for_action'), 422);
        }
        $driver = $this->payments->manager()->gateway($gateway);
        try {
            $session = $this->methods->start($user, $gateway, new SetupOptions(
                currency: getCurrencyForClient((string) $user->country),
                maxAmountMinor: $this->mandateMax($user),
                intervalMonths: null,
                returnUrl: url('payment-methods'),
                metadata: array_filter(['method' => $request->input('method'), 'user_id' => $user->id]),
            ));
        } catch (PaymentException $e) {
            return $this->failed($e);
        }

        return successResponse('', ['gateway' => $driver->name(), 'reference' => $session->reference, 'client' => $session->clientData,
            'flow' => $driver instanceof GatewayDescriptor ? $driver->checkoutFlow() : 'hosted_checkout']);
    }

    /** POST client/payment-methods/complete {gateway, reference} */
    public function complete(Request $request): JsonResponse
    {
        try {
            $method = $this->methods->complete($this->user(), (string) $request->input('gateway'), (string) $request->input('reference'));
        } catch (PaymentException $e) {
            return $this->failed($e);
        }

        return successResponse(__('message.billing_payment_method_saved'), ['id' => $method->id]);
    }

    /** POST client/payment-methods/{id}/default */
    public function makeDefault(int $id): JsonResponse
    {
        $this->methods->setDefault($this->owned($id));

        return successResponse(__('message.billing_payment_method_default'));
    }

    /** DELETE client/payment-methods/{id} */
    public function destroy(int $id): JsonResponse
    {
        try {
            $this->methods->remove($this->owned($id));
        } catch (PaymentException $e) {
            return $this->failed($e);
        }

        return successResponse(__('message.billing_payment_method_removed'));
    }

    /** The gateway's own words are for us, not for the customer. */
    private function failed(PaymentException $e): JsonResponse
    {
        Log::error('Saved payment method request failed', ['user' => $this->user()->id, 'exception' => $e]);

        return errorResponse(__('message.billing_payment_method_failed'), 422);
    }

    private function owned(int $id): PaymentMethod
    {
        return PaymentMethod::where('user_id', $this->user()->id)->where('status', '!=', PaymentMethod::REMOVED)->findOrFail($id);
    }

    /**
     * Gateways that can keep a method for this customer's currency, with auto-renewal switched on for them.
     *
     * @return list<array{name: string, flow: string}>
     */
    private function setupGateways(string $currency): array
    {
        $manager = $this->payments->manager();

        return array_map(fn (string $name): array => ['name' => $name,
            'flow' => ($driver = $manager->gateway($name)) instanceof GatewayDescriptor ? $driver->checkoutFlow() : 'hosted_checkout'],
            StatusSetting::autoRenewalGateways($currency));
    }

    private function mandateMax(User $user): int
    {
        $largest = 0;
        foreach (Subscription::where('user_id', $user->id)->whereNotNull('current_period_end')->get() as $sub) {
            try {
                $largest = max($largest, resolve(\App\Billing\Invoicing\RenewalPricer::class)->price($sub, null)->totalMinor);
            } catch (\RuntimeException) {
                // can't be renewed or has no price: it needs no room in the mandate
            }
        }

        return PaymentMethodService::mandateMaxFor($largest, getCurrencyForClient((string) $user->country));
    }

    private function user(): User
    {
        /** @var User */
        return auth()->user();
    }
}
