<?php

declare(strict_types=1);

namespace App\Services\Helpdesk;

use App\Enums\OrderAbility;
use App\Http\Controllers\Order\RenewController;
use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Order\Order;
use App\Model\Payment\Plan;
use App\Model\Product\Subscription;
use App\User;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * A pending renewal invoice raised by staff for the client to pay. The same rules and price as
 * the client's own "Renew" button (RenewController::renewByClient): the order must be renewable
 * by its owner, an unpaid renewal on the same plan is handed back instead of a duplicate, and any
 * other unpaid invoice on the order blocks it. Dates are not extended here; paying the invoice
 * does that.
 */
final class RenewalInvoiceService
{
    /**
     * @return array{invoice: Invoice, existing: bool}
     */
    public function create(Order $order, ?int $planId = null): array
    {
        $subscription = $order->subscription;
        $owner = User::find($order->client);
        if (! $subscription instanceof Subscription || ! $owner instanceof User) {
            throw new HelpdeskActionException('renewal_blocked', __('message.no_permission_for_action'));
        }

        // Judge renewability as the owner would: terminated, nothing to renew, deleted instance.
        $access = Gate::forUser($owner)->inspect(OrderAbility::Renew->value, $order);
        if ($access->denied()) {
            throw new HelpdeskActionException('renewal_blocked', (string) $access->message());
        }

        $planId ??= (int) $subscription->plan_id;
        $plan = Plan::find($planId);
        if (! $plan instanceof Plan) {
            throw new HelpdeskActionException('plan_not_found', __('message.record_not_found'), 412);
        }

        $renew = new RenewController;

        $existing = $renew->checkExistingUnpaidInvoice($subscription, $planId);
        if ($existing instanceof InvoiceItem && $existing->invoice instanceof Invoice) {
            return ['invoice' => $existing->invoice, 'existing' => true];
        }

        $unpaid = $order->latestUnpaidInvoice();
        if ($unpaid instanceof Invoice) {
            throw new HelpdeskActionException('renewal_blocked', __('message.renew_blocked_unpaid_invoice', ['number' => $unpaid->number]), 422, ['invoice_id' => $unpaid->id]);
        }

        try {
            $planDetails = userCurrencyAndPrice($owner->id, $plan);
            $cost = $renew->renewalCost((int) $order->id, $planDetails['plan'] ?: null);
            $agents = $renew->orderAgents((int) $order->id);
            $item = $renew->invoiceBySubscriptionId((int) $subscription->id, $planId, $cost, (string) $planDetails['currency'], $agents ?: null);
        } catch (Throwable $throwable) {
            throw new HelpdeskActionException('renewal_failed', $throwable->getMessage());
        }

        $invoice = $item instanceof InvoiceItem ? Invoice::find($item->invoice_id) : null;
        if (! $invoice instanceof Invoice) {
            throw new HelpdeskActionException('renewal_failed', __('message.something_went_wrong'));
        }

        return ['invoice' => $invoice, 'existing' => false];
    }
}
