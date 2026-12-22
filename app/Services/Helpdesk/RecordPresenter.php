<?php

declare(strict_types=1);

namespace App\Services\Helpdesk;

use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\Payment;
use App\Model\Order\PaymentInvoice;
use App\Model\Product\Subscription;
use App\User;
use Illuminate\Support\Carbon;

/**
 * Compact order / invoice / payment / client rows shared by the organisation roll-ups, the
 * Helpdesk context endpoints and webhook payloads. Licence codes are only ever masked here.
 */
final class RecordPresenter
{
    /** Eager loads needed by order(). */
    public const ORDER_WITH = ['productRelation:id,name', 'subscription.plan:id,name', 'user:id,first_name,last_name,email'];

    /** Eager loads needed by payment(). */
    public const PAYMENT_WITH = ['allocations.invoice:id,number,currency'];

    /**
     * @return array<string, mixed>
     */
    public static function order(Order $order, bool $withClient = false): array
    {
        $subscription = $order->subscription;
        $serial = (string) $order->serial_key;
        $agents = strlen($serial) >= 4 ? (int) substr($serial, -4) : null;

        $row = [
            'id' => $order->id,
            'number' => (string) $order->number,
            'status' => $order->order_status,
            'product' => $order->productRelation?->name,
            'plan' => $subscription?->plan?->name,
            'agents' => $agents === 0 ? 'unlimited' : $agents,
            'licence_code_masked' => LicenceMask::mask($serial),
            'domain' => $order->domain ?: null,
            'created_at' => $order->created_at,
            'subscription' => $subscription instanceof Subscription ? self::subscription($subscription) : null,
            'links' => ['admin_url' => self::adminUrl('orders/'.$order->id)],
        ];

        if ($withClient) {
            $row['client'] = self::clientBrief($order->user);
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    public static function subscription(Subscription $subscription): array
    {
        $endsAt = $subscription->ends_at ? Carbon::parse($subscription->ends_at) : null;
        $daysLeft = $endsAt ? (int) floor(now()->diffInDays($endsAt, false)) : null;

        return [
            'ends_at' => $endsAt?->toJSON(),
            'update_ends_at' => $subscription->update_ends_at ? Carbon::parse($subscription->update_ends_at)->toJSON() : null,
            'support_ends_at' => $subscription->support_ends_at ? Carbon::parse($subscription->support_ends_at)->toJSON() : null,
            'days_left' => $daysLeft,
            'auto_renew_state' => $subscription->autoRenewState(),
            'expiring' => $daysLeft !== null && $daysLeft >= 0 && $daysLeft <= 30,
            'expired' => $daysLeft !== null && $daysLeft < 0,
            // the dates the helpdesk's Extend may move for this product (its licence type decides)
            'extendable' => SubscriptionActions::extendable($subscription),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function invoice(Invoice $invoice, bool $withClient = false): array
    {
        $amounts = $invoice->reportedAmounts();

        $row = [
            'id' => $invoice->id,
            'number' => (string) $invoice->number,
            'date' => $invoice->date,
            'type' => $invoice->type,
            'status' => strtolower((string) $invoice->status),
            'grand_total' => self::money($invoice->grand_total),
            'paid' => self::money($amounts['paid']),
            'balance' => self::money($amounts['balance']),
            'currency' => $invoice->currency,
            // Invoices have no due date in this release; the key is kept (always null) so the row
            // matches the published contract and a later due date stays an additive change.
            'due_at' => null,
            'updated_at' => $invoice->updated_at,
            'links' => ['admin_url' => self::adminUrl('invoices/'.$invoice->id)],
        ];

        if ($invoice->relationLoaded('orders')) {
            $row['order_numbers'] = $invoice->orders->pluck('number')->map(fn ($n): string => (string) $n)->values()->all();
        }

        if ($withClient) {
            $row['client'] = self::clientBrief($invoice->user);
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    public static function payment(Payment $payment, bool $withClient = false): array
    {
        $row = [
            'id' => $payment->id,
            'date' => $payment->created_at,
            'amount' => self::money($payment->amount),
            'currency' => $payment->currency ?: $payment->allocations->first()?->invoice?->currency,
            'method' => $payment->payment_method,
            'status' => $payment->payment_status,
            'invoices' => $payment->allocations->map(fn (PaymentInvoice $a): array => [
                'id' => (int) $a->invoice_id,
                'number' => (string) ($a->invoice->number ?? ''),
                'amount' => self::money($a->amount),
            ])->values()->all(),
        ];

        if ($withClient) {
            $row['client'] = self::clientBrief($payment->user);
        }

        return $row;
    }

    /**
     * @return array{id: int, name: string, email: string}|null
     */
    public static function clientBrief(?User $user): ?array
    {
        return $user instanceof User
            ? ['id' => $user->id, 'name' => trim($user->first_name.' '.$user->last_name), 'email' => $user->email]
            : null;
    }

    public static function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    public static function adminUrl(string $path): string
    {
        return url('admin/'.ltrim($path, '/'));
    }

    /**
     * Admin SPA path of a client: the profile, or, for a suspended (soft-deleted) client who has
     * no profile page, the suspended list filtered to their e-mail address.
     */
    public static function clientAdminPath(User $user): string
    {
        return $user->trashed() ? self::suspendedClientPath((string) $user->email) : 'users/'.$user->id;
    }

    public static function suspendedClientPath(string $email): string
    {
        return 'users/suspended?'.http_build_query(['search' => $email]);
    }
}
