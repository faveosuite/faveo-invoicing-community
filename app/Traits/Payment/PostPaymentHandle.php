<?php

namespace App\Traits\Payment;

use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\OrderInvoiceRelation;
use App\Model\Order\Payment;
use App\Payment_log;
use App\Services\Notifier;
use App\User;

trait PostPaymentHandle
{
    public static function sendFailedPaymenttoAdmin(Invoice $invoice, float $total, string $exceptionMessage, User $user): void
    {
        $amount = currencyFormat($total, $user->currency);
        $payment = $invoice->payments()->latest('payments.id')->first() ?? Payment::where('invoice_id', $invoice->id)->first();
        $orderid = OrderInvoiceRelation::where('invoice_id', $invoice->id)->value('order_id');
        $order = $orderid ? Order::find($orderid) : null;
        $orderNumber = $order instanceof Order ? (string) $order->number : (string) $invoice->number;
        $paymentFailData = 'Payment for of '.$invoice->currency.' '.round($total).' '.'failed by'.' '.$user->first_name.' '.$user->last_name.' '.'. User Email:'.' '.$user->email.'<br>'.'Reason:'.$exceptionMessage;
        Notifier::send('admin_payment_alert', null, ['heading' => 'Payment failed', 'message' => $paymentFailData], ['category' => 'payment-failed']);
        if ($payment) {
            $message = $invoice->is_renewed == 1 ? 'Product renew' : 'Product purchase';
            Payment_log::record($user->email, $payment->payment_method, $payment->payment_status, $orderNumber, $exceptionMessage, $amount, $message);
        }
    }

    public static function sendPaymentSuccessMailtoAdmin(Invoice $invoice, float $total, User $user, string $productName): void
    {
        $amount = currencyFormat($total, $user->currency);
        $payment = $invoice->payments()->latest('payments.id')->first() ?? Payment::where('invoice_id', $invoice->id)->first();
        $orderid = OrderInvoiceRelation::where('invoice_id', $invoice->id)->value('order_id');
        $order = $orderid ? Order::find($orderid) : null;
        $orderNumber = $order instanceof Order ? (string) $order->number : (string) $invoice->number;
        $paymentSuccessdata = 'Payment for '.$productName.' of '.$invoice->currency.' '.round($total).' successful by '.$user->first_name.' '.$user->last_name.' Email: '.$user->email;
        Notifier::send('admin_payment_alert', null, ['heading' => 'Payment Successful', 'message' => $paymentSuccessdata], ['category' => 'payment-success']);
        if ($payment) {
            $message = $invoice->is_renewed == 1 ? 'Product renew' : 'Product purchase';
            Payment_log::record($user->email, $payment->payment_method, $payment->payment_status, $orderNumber, amount: $amount, payment_type: $message);
        }
    }
}
