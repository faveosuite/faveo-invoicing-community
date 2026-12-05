<?php

namespace App\Http\Controllers\Front;

use App\Enums\OrderAbility;
use App\Http\Controllers\Controller;
use App\Model\Order\Order;
use App\Model\Payment\AutoRenewal;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Dto\SubscriptionApproval;
use App\Services\Payment\AutoRenewal\AutoRenewalManager;
use App\Services\Payment\PaymentService;
use App\User;
use Auth;
use Exception;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

class AutoRenewalController extends Controller
{
    public function __construct(
        private readonly PaymentService $payments,
    ) {
    }

    /**
     * Disable auto-renewal for an order, cancelling the active subscription
     * on the gateway if one exists.
     * POST auto-renewal/{order}/disable.
     */
    public function disable(Request $request, int $order): JsonResponse
    {
        $order = $this->authorizedOrder($order, allowAdmin: true);
        try {
            Subscription::where('order_id', $order->id)->firstOrFail();
            $this->manager()->disable($order, Auth::user()?->role === 'admin' ? 'admin' : 'customer');

            return successResponse(__('message.auto_subscription_disabled'));
        } catch (ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    /** POST auto-renewal/{order}/enable {gateway} */
    public function enable(Request $request, int $order): JsonResponse
    {
        $gateway = ucfirst(strtolower((string) $request->input('gateway')));
        $order = $this->enableableOrder($order, $gateway);

        try {
            $approval = $this->manager()->enable($order, $this->user(), $gateway);
        } catch (InvalidArgumentException $e) {
            return errorResponse($e->getMessage(), 422);
        } catch (Exception $e) {
            \Logger::exception($e);

            return errorResponse(__('message.something_went_wrong'));
        }

        return successResponse('', ['approval' => $this->approval($approval), 'auto_renewal' => $this->manager()->summary($order)]);
    }

    /** POST auto-renewal/{order}/confirm {setup_intent?, razorpay_subscription_id?, razorpay_payment_id?, razorpay_signature?} */
    public function confirm(Request $request, int $order): JsonResponse
    {
        $order = $this->authorizedOrder($order);

        return $this->confirming($request, $order, fn (): mixed => $this->manager()->confirm($order, $request->only('setup_intent')));
    }

    /** POST auto-renewal/{order}/payment-method {gateway?} */
    public function paymentMethod(Request $request, int $order): JsonResponse
    {
        $order = $this->authorizedOrder($order);
        $gateway = $request->filled('gateway') ? strtolower((string) $request->input('gateway')) : null;

        try {
            return successResponse('', ['approval' => $this->approval($this->manager()->startPaymentMethodChange($order, $this->user(), $gateway))]);
        } catch (InvalidArgumentException $e) {
            return errorResponse($e->getMessage(), 422);
        } catch (Exception $e) {
            \Logger::exception($e);

            return errorResponse(__('message.something_went_wrong'));
        }
    }

    /** POST auto-renewal/{order}/payment-method/confirm (same body as confirm) */
    public function paymentMethodConfirm(Request $request, int $order): JsonResponse
    {
        $order = $this->authorizedOrder($order);
        $reference = (string) ($request->input('setup_intent') ?? $request->input('razorpay_subscription_id') ?? '');

        return $this->confirming($request, $order, fn (): mixed => $this->manager()->completePaymentMethodChange($order, $reference));
    }

    /** Razorpay answers are signature-checked and must be for this order's subscription awaiting approval. */
    private function confirming(Request $request, Order $order, callable $apply): JsonResponse
    {
        try {
            if ($request->filled('razorpay_subscription_id')) {
                $expected = AutoRenewal::where('order_id', $order->id)
                    ->where('status', 'setting_up')->latest('id')->value('gateway_subscription_id');
                if ($expected === null || $expected !== $request->input('razorpay_subscription_id')) {
                    return errorResponse(__('message.something_went_wrong'), 422);
                }
                $this->payments->capture('Razorpay', $request->only(['razorpay_subscription_id', 'razorpay_payment_id', 'razorpay_signature']));
            }
            $apply();
        } catch (InvalidArgumentException|\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return errorResponse(__('message.something_went_wrong'), 422);
        } catch (Exception $e) {
            \Logger::exception($e);

            return errorResponse(__('message.something_went_wrong'));
        }

        return successResponse('', ['auto_renewal' => $this->manager()->summary($order)]);
    }

    /** @return array<string, mixed>|null */
    private function approval(?SubscriptionApproval $approval): ?array
    {
        return $approval === null ? null
            : ['type' => $approval->type, 'reference' => $approval->reference, 'url' => $approval->url, 'client_config' => $approval->clientConfig];
    }

    private function manager(): AutoRenewalManager
    {
        return resolve(AutoRenewalManager::class);
    }

    private function user(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }

    // ── Private helpers ────────────────────────────────────────────────────────

    /** Starting to turn auto-renewal on: refused unless OrderPolicy::enableAutoRenew allows this gateway. */
    private function enableableOrder(int $orderId, string $gateway): Order
    {
        $order = Order::findOrFail($orderId);
        $access = Gate::inspect(OrderAbility::EnableAutoRenew, [$order, $gateway]);
        abort_if($access->denied(), $access->status() ?? 403, (string) $access->message());

        return $order;
    }

    private function authorizedOrder(int $orderId, bool $allowAdmin = false): Order
    {
        $order = Order::findOrFail($orderId);
        abort_if(! authorizeOwnership($order->client, $allowAdmin), 403, __('message.unauthorized_action'));

        return $order;
    }
}
