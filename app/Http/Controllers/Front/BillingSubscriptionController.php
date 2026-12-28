<?php

declare(strict_types=1);

namespace App\Http\Controllers\Front;

use App\Billing\Invoicing\NoRenewalPrice;
use App\Billing\Invoicing\NotRenewable;
use App\Billing\Invoicing\RenewalInvoiceGenerator;
use App\Billing\Payments\PaymentMethod;
use App\Billing\Subscriptions\BillingStatus;
use App\Billing\Subscriptions\NotEligible;
use App\Billing\Subscriptions\SubscriptionActions;
use App\Enums\OrderAbility;
use App\Http\Controllers\Controller;
use App\Model\Common\StatusSetting;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Payment\PaymentAttempt;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** A customer's view of and actions on one order's billing. Admins may act for the customer. */
class BillingSubscriptionController extends Controller
{
    public function __construct(private readonly SubscriptionActions $actions)
    {
    }

    /** GET client/orders/{order}/billing */
    public function show(int $order): JsonResponse
    {
        return successResponse('', $this->summary($this->subscription($order)));
    }

    /** POST client/orders/{order}/auto-renew {payment_method_id} */
    public function enableAuto(Request $request, int $order): JsonResponse
    {
        $sub = $this->subscription($order);
        $method = PaymentMethod::where('user_id', $sub->user_id)->where('status', PaymentMethod::ACTIVE)->find((int) $request->input('payment_method_id'));
        if (! $method instanceof PaymentMethod) {
            return errorResponse(__('message.billing_method_not_usable'), 422);
        }

        return $this->attempt(fn () => $this->actions->enableAuto($sub, $method), $sub, 'message.billing_auto_renew_on');
    }

    /** DELETE client/orders/{order}/auto-renew */
    public function disableAuto(int $order): JsonResponse
    {
        $sub = $this->subscription($order);

        return $this->attempt(fn () => $this->actions->disableAuto($sub, auth()->user()?->role === 'admin' ? 'admin' : 'customer'), $sub, 'message.billing_auto_renew_off');
    }

    private function attempt(callable $action, Subscription $sub, string $message): JsonResponse
    {
        try {
            $action();
        } catch (NotEligible|NotRenewable|NoRenewalPrice $e) {
            return errorResponse($e->getMessage(), 422);
        }

        return successResponse(__($message), $this->summary($sub->fresh() ?? $sub));
    }

    private function subscription(int $orderId): Subscription
    {
        $order = Order::findOrFail($orderId);
        $access = Gate::inspect(OrderAbility::ManageBilling, $order);
        abort_if($access->denied(), $access->status() ?? 403, (string) $access->message());

        return Subscription::where('order_id', $order->id)->firstOrFail();
    }

    /** @return array<string, mixed> */
    public function summary(Subscription $sub): array
    {
        $method = $sub->paymentMethod();
        $open = Invoice::where('subscription_id', $sub->id)->where('billing_reason', 'renewal')->whereIn('status', ['pending', 'partially paid'])->oldest('due_date')->first();
        $attempt = $open !== null ? PaymentAttempt::where('payable_type', Invoice::class)->where('payable_id', $open->id)->whereNotNull('trigger')->latest('id')->first() : null;
        $live = in_array($sub->billing_status, [BillingStatus::Active, BillingStatus::PastDue, BillingStatus::Suspended], true);
        $lastAttempt = $attempt !== null ? ['outcome' => $attempt->outcome, 'next_retry_at' => $attempt->next_retry_at?->toDateTimeString(),
            'needs_approval' => $attempt->outcome === 'requires_action'] : null;

        return [
            'status' => $sub->billing_status->value,
            'collection' => $sub->collection,
            'auto_paused' => $sub->autoCollectionPaused(), // the customer's choice is on, but an admin switch is off: pay links meanwhile
            'current_period_end' => $sub->current_period_end?->toDateString(),
            'next_charge' => $live && $sub->cancel_at === null ? $this->nextCharge($sub, $open) : null,
            'payment_method' => $method !== null ? ['id' => $method->id, 'label' => $method->label(), 'brand' => $method->brand, 'last4' => $method->last4,
                'status' => $method->status] : null,
            'cancel_at' => $sub->cancel_at?->toDateString(),
            'open_invoice' => $open !== null ? [
                'id' => $open->id,
                'number' => $open->number,
                'total' => currencyFormat($open->outstanding(), (string) $open->currency),
                'due_date' => $open->due_date?->toDateString(),
                'pay_url' => url('my-invoice/'.$open->id),
                // While a charge on the saved method may still take the money, paying again would charge twice.
                // One that waits for approval is stopped first when the customer pays here (InvoicePaymentService).
                'can_pay' => $attempt?->outcome === 'requires_action' || ! ($attempt?->blocksNewCharge() ?? false),
                'last_attempt' => $lastAttempt,
            ] : null,
            'can' => [
                // One switch: off = we stop charging and it expires unless paid; on again = renews (and undoes an earlier cancel).
                'enable_auto' => $live && $sub->collection !== 'auto' && StatusSetting::autoRenewalGateways(getCurrencyForClient((string) $sub->user?->country)) !== [],
                'disable_auto' => $sub->collection === 'auto',
            ],
        ];
    }

    /** @return array{date: string, total: string}|null */
    private function nextCharge(Subscription $sub, ?Invoice $open): ?array
    {
        if ($open !== null) {
            return ['date' => (string) $open->due_date?->toDateString(), 'total' => currencyFormat($open->outstanding(), (string) $open->currency)];
        }
        try {
            $preview = resolve(RenewalInvoiceGenerator::class)->preview($sub);
        } catch (NotRenewable|NoRenewalPrice) {
            return null;
        }

        return ['date' => $preview->dueDate->toDateString(), 'total' => currencyFormat(Money::fromMinor($preview->price->totalMinor, $preview->price->currency), $preview->price->currency)];
    }
}
