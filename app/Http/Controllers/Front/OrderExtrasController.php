<?php

declare(strict_types=1);

namespace App\Http\Controllers\Front;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Tenancy\CloudExtraActivities;
use App\Model\Order\Order;
use App\Model\Order\OrderEntitlement;
use App\Model\Product\Entitlement;
use App\Services\AgentCountService;
use App\Services\EmailLayout;
use App\Services\EntitlementSalesService;
use App\Services\EntitlementService;
use App\Services\OrderEmails;
use App\Services\Payment\PostPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Client: buy extras for one of their orders, or change how many renew.
 */
class OrderExtrasController extends Controller
{
    public function __construct(private readonly EntitlementSalesService $sales)
    {
    }

    public function index(int $orderId): JsonResponse
    {
        return successResponse('', ['extras' => $this->sales->forOrder($this->ownOrder($orderId))]);
    }

    /** What buying would cost now, before tax. */
    public function quote(Request $request, int $orderId): JsonResponse
    {
        [$order, $item, $quantity] = $this->purchaseInput($request, $orderId);

        return successResponse('', $this->sales->quote($order, $item, $quantity));
    }

    /** Creates the invoice; the client then pays it on the checkout page. */
    public function buy(Request $request, int $orderId): JsonResponse
    {
        [$order, $item, $quantity] = $this->purchaseInput($request, $orderId);
        $invoice = $this->sales->createPurchaseInvoice($order, $item, $quantity);

        return successResponse('', ['invoice_id' => $invoice->id]);
    }

    /** Sets how many units renew next period (0 cancels). No refund; takes effect at renewal. */
    public function renewal(Request $request, int $orderId, int $entitlementId): JsonResponse
    {
        $order = $this->ownOrder($orderId);
        $quantity = (int) $request->validate(['quantity' => ['required', 'integer', 'min:0', 'max:9999']])['quantity'];
        $item = Entitlement::findOrFail($entitlementId);

        // A renewal invoice is priced from what renews when it's raised. Changing that while it's
        // unpaid would let a cheap invoice (extras switched off) renew them all once switched back.
        $unpaid = $order->latestUnpaidInvoice();
        if ($unpaid) {
            return errorResponse(__('message.extra_renewal_blocked_unpaid', ['number' => $unpaid->number]), 409);
        }

        // Cutting a cloud order's seats below the agents actually in use would strand them. Not
        // while an admin sets the count: the license stays at that, so nothing is stranded.
        if (EntitlementService::isAgents($item) && ! resolve(AgentCountService::class)->hasOverride($order) && in_array((int) $order->product, array_map(intval(...), cloudPopupProducts()), strict: true)) {
            $installationPath = $order->installedDomains()->first();
            $extra = OrderEntitlement::where('order_id', $order->id)->where('entitlement_id', $item->id)->firstOrFail();
            $target = resolve(AgentCountService::class)->billed($order) - $extra->quantity + $quantity;
            if ($installationPath && resolve(CloudExtraActivities::class)->checktheAgent($target, $installationPath)) {
                return errorResponse(__('message.agent_reduce'));
            }
        }

        $extra = $this->sales->setRenewQuantity($order, $item, $quantity);
        if ($extra->renew_quantity !== null) {
            $ends = $order->subscription?->termEndsAt();
            OrderEmails::send('extras_changed', $order, [
                'date' => $ends ? getDateHtml($ends) : '',
                'details' => EmailLayout::details([
                    __('message.email_extra') => $item->label,
                    __('message.email_expected_renewal_date') => $ends ? getDateHtml($ends) : null,
                    __('message.email_extra_now') => $extra->quantity,
                    __('message.email_extra_next') => $extra->renew_quantity,
                ]),
            ]);
        }

        // An active auto-renewal charges a stored amount; bring it in line with the new total.
        resolve(PostPaymentService::class)->updateSubscriptionPriceIfNeeded((int) $order->id);

        return successResponse(__('message.extra_renewal_updated'));
    }

    /**
     * @return array{0: Order, 1: Entitlement, 2: int}
     */
    private function purchaseInput(Request $request, int $orderId): array
    {
        $order = $this->ownOrder($orderId);
        $data = $request->validate([
            'entitlement_id' => ['required', 'integer'],
            'quantity' => ['required', 'integer', 'min:1', 'max:9999'],
        ]);

        return [$order, Entitlement::findOrFail((int) $data['entitlement_id']), (int) $data['quantity']];
    }

    private function ownOrder(int $orderId): Order
    {
        $order = Order::findOrFail($orderId);
        abort_unless((int) $order->client === (int) Auth::id(), 403);

        return $order;
    }
}
