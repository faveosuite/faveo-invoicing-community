<?php

namespace App\Traits\Payment;

use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\Payment;
use App\Payment_log;
use App\Services\EmailLayout;
use App\Services\Notifier;
use App\User;

trait PostPaymentHandle
{
    /** Tell the admin about a payment that failed or needs a look ($heading says which), and log it. */
    public static function sendFailedPaymenttoAdmin(Invoice $invoice, float $total, string $exceptionMessage, User $user, string $heading = 'Payment failed'): void
    {
        self::paymentAlert($heading, $invoice, $total, $user, $exceptionMessage);
    }

    public static function sendPaymentSuccessMailtoAdmin(Invoice $invoice, float $total, User $user, string $productName): void
    {
        self::paymentAlert('Payment received', $invoice, $total, $user, null, $productName);
    }

    private static function paymentAlert(string $heading, Invoice $invoice, float $total, User $user, ?string $reason, ?string $productName = null): void
    {
        self::adminPaymentAlert($heading, $invoice, $total, $user, $reason, $productName);

        $payment = $invoice->payments()->latest('payments.id')->first() ?? Payment::where('invoice_id', $invoice->id)->first();
        if ($payment) {
            $order = $invoice->orders()->first();
            $orderNumber = $order instanceof Order ? (string) $order->number : (string) $invoice->number;
            Payment_log::record($user->email, $payment->payment_method, $payment->payment_status, $orderNumber, $reason, currencyFormat($total, (string) $invoice->currency), $invoice->is_renewed == 1 ? 'Product renew' : 'Product purchase');
        }
    }

    /** The admin email about one payment: who, how much, which invoice, and why when it went wrong. */
    public static function adminPaymentAlert(string $heading, Invoice $invoice, float $total, User $user, ?string $reason = null, ?string $productName = null): void
    {
        $amount = currencyFormat($total, (string) $invoice->currency);
        $rows = [
            'Customer' => trim($user->first_name.' '.$user->last_name).' ('.$user->email.')',
            'Amount' => $amount,
            'Invoice' => (string) $invoice->number,
            'Products' => $productName ?? $invoice->invoiceItem()->pluck('product_name')->implode(', '),
        ];
        $rows['Reason'] = $reason;

        Notifier::send('admin_payment_alert', null, ['heading' => $heading, 'message' => EmailLayout::details($rows)], ['category' => $reason === null ? 'payment-success' : 'payment-failed']);
    }
}
