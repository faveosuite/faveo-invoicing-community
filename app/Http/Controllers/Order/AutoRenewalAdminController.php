<?php

declare(strict_types=1);

namespace App\Http\Controllers\Order;

use App\Http\Controllers\Controller;
use App\Model\Order\Order;
use App\Model\Payment\AutoRenewal;
use App\Model\Payment\AutoRenewalEvent;
use Illuminate\Http\JsonResponse;

/** Admin view of an order's auto-renewal history (its state is on the order page; the Orders list filters by it). */
class AutoRenewalAdminController extends Controller
{
    private const EVENT_LABELS = [
        'created' => 'Set up started',
        'activated' => 'Turned on',
        'renewed' => 'Renewed',
        'action_required' => 'Payment needs approval',
        'payment_failed' => 'Payment failed',
        'cancelled' => 'Turned off',
        'repriced' => 'Price updated',
        'payment_method_changed' => 'Payment method changed',
        'alert' => 'Problem',
    ];

    public function events(int $id): JsonResponse
    {
        $order = Order::findOrFail($id);

        $events = AutoRenewalEvent::whereIn('auto_renewal_id', AutoRenewal::where('order_id', $order->id)->select('id'))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get()
            ->map(fn (AutoRenewalEvent $e): array => [
                'date' => $e->created_at?->toISOString(), // shown in the settings' format by the page
                'event' => self::EVENT_LABELS[$e->type] ?? $e->type,
                'amount' => $e->amount_minor !== null ? currencyFormat($e->amount_minor / 100, (string) $e->currency) : null,
                'source' => $e->source,
                'reason' => $e->reason,
            ]);

        return successResponse('', $events);
    }
}
