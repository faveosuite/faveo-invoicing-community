<?php

declare(strict_types=1);

namespace App\Http\Controllers\Order;

use App\Enums\AutoRenewalStatus;
use App\Http\Controllers\Controller;
use App\Model\Order\Order;
use App\Model\Payment\AutoRenewal;
use App\Model\Payment\AutoRenewalEvent;
use App\Services\Payment\AutoRenewal\RenewalQuote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Admin view of auto-renewals: the list of rows with a state, and an order's event history. */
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

    private const FAILURE_TYPES = ['payment_failed', 'action_required', 'cancelled', 'alert'];

    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware('admin');
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate(['state' => ['nullable', Rule::enum(AutoRenewalStatus::class)]]);

        $page = AutoRenewal::whereNotNull('status')
            ->when($request->filled('state'), fn ($q) => $q->where('status', $request->string('state')->toString()))
            ->with(['order:id,number', 'user:id,first_name,last_name,email',
                'events' => fn ($q) => $q->whereIn('type', self::FAILURE_TYPES)->latest('id')])
            ->latest('id')
            ->paginate(25);

        $page->through(function (AutoRenewal $row): array {
            $quote = $row->quote !== null ? RenewalQuote::fromArray($row->quote) : null;

            return [
                'order_id' => $row->order_id,
                'order_number' => $row->order?->number,
                'customer' => ['name' => trim($row->user?->first_name.' '.$row->user?->last_name), 'email' => $row->user?->email],
                'gateway' => $row->gateway,
                'state' => $row->status?->value,
                'state_label' => $row->status?->label(),
                'next_charge_at' => $row->current_period_end?->format('Y-m-d'),
                'amount' => $quote !== null ? currencyFormat($quote->total, $quote->currency) : null,
                'payment_method_label' => $row->payment_method_label,
                'last_event_at' => $row->last_event_at?->format('Y-m-d H:i'),
                'last_failure' => $row->events->first()->reason ?? $row->status_reason,
            ];
        });

        return successResponse('', $page);
    }

    public function events(int $id): JsonResponse
    {
        $order = Order::findOrFail($id);

        $events = AutoRenewalEvent::whereIn('auto_renewal_id', AutoRenewal::where('order_id', $order->id)->select('id'))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get()
            ->map(fn (AutoRenewalEvent $e): array => [
                'date' => $e->created_at?->format('Y-m-d H:i'),
                'event' => self::EVENT_LABELS[$e->type] ?? $e->type,
                'amount' => $e->amount_minor !== null ? currencyFormat($e->amount_minor / 100, (string) $e->currency) : null,
                'source' => $e->source,
                'reason' => $e->reason,
            ]);

        return successResponse('', $events);
    }
}
