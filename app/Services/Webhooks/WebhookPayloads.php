<?php

declare(strict_types=1);

namespace App\Services\Webhooks;

use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\Payment;
use App\Model\Organization\Organization;
use App\Model\Product\Subscription;
use App\Services\Helpdesk\RecordPresenter;
use App\Services\Organization\OrganizationPresenter;
use App\User;
use Illuminate\Support\Carbon;

/**
 * The pieces webhook payloads are built from. Payloads identify records and describe what
 * changed; they never carry licence codes, card data, addresses, passwords or secrets.
 */
final class WebhookPayloads
{
    /**
     * @return array<string, mixed>|null
     */
    public static function client(?User $user): ?array
    {
        if (! $user instanceof User) {
            return null;
        }

        return [
            'id' => $user->id,
            'email' => $user->email,
            'name' => trim($user->first_name.' '.$user->last_name),
            'company' => $user->company ?: null,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function organizations(?User $user): array
    {
        if (! $user instanceof User) {
            return [];
        }

        return array_values($user->organizations()->with(OrganizationPresenter::BRIEF_WITH)->get()
            ->map(fn (Organization $org): array => [
                'id' => $org->id,
                'name' => $org->name,
                'external_refs' => OrganizationPresenter::externalRefMap($org),
                'sales_manager' => OrganizationPresenter::staff($org->salesManager),
            ])->all());
    }

    /**
     * @return array<string, mixed>
     */
    public static function invoice(Invoice $invoice): array
    {
        $invoice->loadMissing('orders');
        $amounts = $invoice->reportedAmounts();

        return [
            'id' => $invoice->id,
            'number' => (string) $invoice->number,
            'status' => strtolower((string) $invoice->status),
            'type' => $invoice->type,
            'grand_total' => self::money($invoice->grand_total),
            'paid' => self::money($amounts['paid']),
            'balance' => self::money($amounts['balance']),
            'currency' => $invoice->currency,
            'order_numbers' => $invoice->orders->pluck('number')->map(fn ($n): string => (string) $n)->values()->all(),
            'admin_url' => RecordPresenter::adminUrl('invoices/'.$invoice->id),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function order(Order $order): array
    {
        $order->loadMissing('productRelation');
        $plan = $order->subscription?->plan()->value('name');

        return [
            'id' => $order->id,
            'number' => (string) $order->number,
            'status' => $order->order_status,
            'product' => $order->productRelation?->name,
            'plan' => $plan,
            'admin_url' => RecordPresenter::adminUrl('orders/'.$order->id),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function subscription(?Subscription $subscription): ?array
    {
        return $subscription instanceof Subscription ? RecordPresenter::subscription($subscription) : null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function payment(Payment $payment): array
    {
        return [
            'id' => $payment->id,
            'amount' => self::money($payment->amount),
            'currency' => $payment->currency,
            'method' => $payment->payment_method,
            'status' => $payment->payment_status,
            'date' => $payment->created_at instanceof Carbon ? $payment->created_at->toJSON() : null,
        ];
    }

    /**
     * client + organizations for the invoice/order owner.
     *
     * @return array<string, mixed>
     */
    public static function owner(int|string|null $userId): array
    {
        $user = $userId ? User::find((int) $userId) : null;

        return ['client' => self::client($user), 'organizations' => self::organizations($user)];
    }

    private static function money(mixed $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }
}
