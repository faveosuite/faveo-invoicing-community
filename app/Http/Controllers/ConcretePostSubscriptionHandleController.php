<?php

namespace App\Http\Controllers;

use App\Model\Common\StatusSetting;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\Payment;
use App\Model\Payment\Plan;
use App\Model\Product\Subscription;
use App\Services\Payment\ProcessingFee;
use App\Services\SubscriptionRenewalService;
use Exception;
use Illuminate\Support\Facades\Date;

abstract class PostSubscriptionHandleController
{
    protected Invoice $invoiceModel;

    protected Order $orderModel;

    protected StatusSetting $statusSettingModel;

    protected Plan $plan;

    protected Subscription $sub;

    protected Payment $payment;

    public function __construct(Invoice $invoiceModel, Order $orderModel, StatusSetting $statusSettingModel, Plan $plan, Subscription $sub, Payment $payment)
    {
        $this->invoiceModel = $invoiceModel;
        $this->orderModel = $orderModel;
        $this->statusSettingModel = $statusSettingModel;
        $this->plan = $plan;
        $this->sub = $sub;
        $this->payment = $payment;
    }

    abstract public function successRenew(Invoice $invoice, Subscription $subscription, string $payment_method, string $currency): int;

    abstract public function recordPayment(Invoice $invoice, string $payment_method): Payment;

    abstract public function getProcessingFee(string $paymentMethod, string $currency): ?string;

    abstract public function calculateUnitCost(string $currency, float|int $cost): float;

}

class ConcretePostSubscriptionHandleController extends PostSubscriptionHandleController
{
    public function successRenew(Invoice $invoice, Subscription $subscription, string $payment_method, string $currency): int
    {
        $sub = $this->sub->find($subscription->id);
        $plan = $this->plan->find($subscription->plan_id);
        if (! $sub instanceof Subscription || ! $plan instanceof Plan) {
            throw new Exception('Subscription or Plan not found');
        }

        // Extend dates first — if this fails, invoice remains pending (safe to retry)
        resolve(SubscriptionRenewalService::class)->extendDates($sub, (int) $plan->days, fromNowIfExpired: true);

        $processingFee = $this->getProcessingFee($payment_method, $currency);
        $invoice->update(['processing_fee' => $processingFee, 'status' => 'success']);

        return $sub->id;
    }

    public function recordPayment(Invoice $invoice, string $payment_method): Payment
    {
        $invoice->update(['status' => 'success']);

        $payment = $this->payment->create([
            'invoice_id' => 0,
            'parent_id' => 0,
            'user_id' => $invoice->user_id,
            'amount' => $invoice->grand_total,
            'payment_method' => $payment_method,
            'payment_status' => 'success',
            'created_at' => Date::now()->toDateTimeString(),
            'currency' => $invoice->currency,
        ]);

        $payment->invoices()->attach($invoice->id, ['amount' => $invoice->grand_total]);

        return $payment;
    }

    public function getProcessingFee(string $paymentMethod, string $currency): ?string
    {
        $percent = ProcessingFee::percent($paymentMethod);

        // Stored as the same "2.5%" label the checkout/pay flow uses, so the
        // invoice's grand_total (already fee-inclusive) reconciles on display.
        return $percent > 0 ? ProcessingFee::label($percent) : null;
    }

    public function calculateUnitCost(string $currency, float|int $cost): float
    {
        $decimalPlaces = [
            'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'JPY' => 0,
            'KMF' => 0, 'KRW' => 0, 'MGA' => 0, 'PYG' => 0, 'RWF' => 0,
            'UGX' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0, 'XOF' => 0,
            'XPF' => 0, 'BHD' => 3, 'JOD' => 3, 'KWD' => 3, 'OMR' => 3,
            'TND' => 3,
        ];

        $decimalPlacesForCurrency = $decimalPlaces[$currency] ?? 2;

        // Multiply first, then round — casting to (int) before multiplying
        // (the previous implementation) truncates the fractional part, e.g.
        // $19.99 became 1900 (i.e. $19.00), silently dropping $0.99 off every
        // cron-driven renewal charge. Matches the global calculateUnitCost()
        // helper's math (app/Http/helpers.php).
        return round($cost * (10 ** $decimalPlacesForCurrency));
    }
}
