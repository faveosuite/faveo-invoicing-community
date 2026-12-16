<?php

declare(strict_types=1);

namespace App\Http\Controllers\Order;

use App\Billing\Events\BillingEvent;
use App\Http\Controllers\Controller;
use App\Model\Order\Invoice;
use App\Model\Product\Subscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Admin view of an order's billing: what happened (billing events) and the "never suspend" switch. */
class BillingAdminController extends Controller
{
    /** GET order/{id}/billing-events */
    public function events(int $id): JsonResponse
    {
        $sub = Subscription::where('order_id', $id)->firstOrFail();
        $invoiceIds = Invoice::where('subscription_id', $sub->id)->pluck('id');
        $rows = BillingEvent::where(fn ($q) => $q->where('subject_type', $sub->getMorphClass())->where('subject_id', $sub->id))
            ->orWhere(fn ($q) => $q->where('subject_type', (new Invoice)->getMorphClass())->whereIn('subject_id', $invoiceIds))
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit(200)->get()
            ->map(fn (BillingEvent $e): array => [
                'date' => $e->occurred_at->toDateTimeString(),
                'type' => $e->type->value,
                'event' => __('message.billing_event_'.str_replace('.', '_', $e->type->value)),
                'amount' => isset($e->payload['total_minor']) || isset($e->payload['amount_minor'])
                    ? currencyFormat(\App\Plugins\Payment\Support\Money::fromMinor((int) ($e->payload['total_minor'] ?? $e->payload['amount_minor']), (string) ($e->payload['currency'] ?? 'USD')), (string) ($e->payload['currency'] ?? ''))
                    : null,
                'reason' => isset($e->payload['reason']) ? (string) $e->payload['reason'] : null,
            ])->values();

        return successResponse('', $rows);
    }

    /** POST order/{id}/dunning-exempt {exempt} */
    public function dunningExempt(Request $request, int $id): JsonResponse
    {
        $sub = Subscription::where('order_id', $id)->firstOrFail();
        $sub->update(['dunning_exempt' => $request->boolean('exempt')]);
        resolve(\App\Billing\Events\Recorder::class)->record(\App\Billing\Events\BillingEventType::DunningExemptChanged, $sub,
            ['exempt' => $request->boolean('exempt'), 'by' => (int) auth()->id()]);

        return successResponse(__('message.updated_successfully'));
    }
}
