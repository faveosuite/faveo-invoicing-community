<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\Payment;
use App\Services\EmailLayout;
use App\Services\Notifier;
use App\User;
use Illuminate\Support\Facades\Date;

/**
 * The customer's receipt: one email per payment, however it came in (checkout, renewal,
 * auto-renewal, extras, an admin recording a bank transfer, credit applied...).
 */
final class PaymentReceipt
{
    public static function send(Payment $payment): void
    {
        $user = User::find($payment->user_id);
        if (! $user instanceof User) {
            return;
        }

        $currency = (string) $payment->currency;
        $invoices = $payment->invoices()->get();
        $rows = [
            __('message.date') => Date::parse($payment->created_at ?? now())->format('M d, Y'),
            __('message.email_paid_with') => ucfirst((string) $payment->payment_method),
            __('message.email_reference') => $payment->gateway_reference,
        ];
        foreach ($invoices as $invoice) {
            /** @var Invoice $invoice */
            $rows[__('message.invoice').' '.$invoice->number] = currencyFormat($invoice->pivot?->amount, $currency);
            foreach ($invoice->orders as $order) {
                /** @var Order $order */
                $end = $order->subscription?->update_ends_at;
                if ($end) {
                    $rows[__('message.email_order_updates_until', ['number' => $order->number])] = Date::parse($end)->format('M d, Y');
                }
            }
            if ($invoice->outstanding() > 0) {
                $rows[__('message.email_still_due', ['number' => $invoice->number])] = currencyFormat($invoice->outstanding(), (string) $invoice->currency);
            }
        }

        Notifier::send('payment_receipt', $user, [
            'total' => currencyFormat($payment->amount, $currency),
            'details' => EmailLayout::details($rows),
            'url' => url($invoices->count() === 1 ? 'my-invoice/'.$invoices->first()?->id : 'my-invoices'),
        ]);
    }
}
