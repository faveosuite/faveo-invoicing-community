<?php

namespace App\Http\Controllers\Front;

use App\Http\Controllers\Controller;
use App\Model\Order\Invoice;
use App\Model\Order\InvoiceTaxLine;
use App\Model\Order\Order;
use App\Model\Order\OrderInvoiceRelation;
use App\Model\Payment\Currency;
use App\Model\Payment\Plan;
use App\Model\Payment\TaxOption;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\EntitlementSalesService;
use App\Services\EntitlementService;
use App\Plugins\Payment\Contracts\GatewayDescriptor;
use App\Services\Payment\InvoicePaymentService;
use App\Services\Payment\PaymentService;
use App\Services\Payment\PaymentUnderReview;
use App\Services\Payment\ProcessingFee;
use App\Services\Payment\WebhookInbox;
use Carbon\CarbonImmutable;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Invoice-driven SPA payment (HTTP layer).
 *
 * Thin controller: authorises the invoice, delegates to {@see InvoicePaymentService}
 * for all payment logic, and shapes the JSON response. The flow is fully
 * invoice-id driven and stateless — the amount payable is recomputed from the
 * invoice server-side, never trusted from the client or session.
 *
 *  - payInit         : everything the pay page needs to render.
 *  - stripeSession   : create an embedded Stripe Checkout Session for the invoice.
 *  - stripeConfirm   : authoritatively confirm a completed Stripe session + fulfil.
 *  - razorpayOrder   : create a Razorpay Order for the invoice (Checkout config).
 *  - razorpayConfirm : authoritatively verify a completed Razorpay payment + fulfil.
 *  - webhook         : gateway webhook — one entry point for every gateway.
 */
class PaymentController extends Controller
{
    public function __construct(
        private readonly InvoicePaymentService $invoices,
        private readonly WebhookInbox $webhooks,
    ) {
    }

    public function payInit(Request $request, int $invoice): JsonResponse
    {
        $model = $this->authorizedInvoice($request, $invoice);

        $items = $model->invoiceItem()->get();
        // Using credit is a single yes/no choice ("use_credit") — when on, the
        // full available balance applies (no partial amount to pick), so what's
        // actually left to charge via a gateway is net of it.
        $creditApplied = $request->boolean('use_credit') ? $this->invoices->creditApplied($model) : 0.0;
        $outstanding = $this->invoices->outstanding($model) - $creditApplied;

        // Each gateway carries its processing fee; surface the fee amount and the
        // resulting payable total so the pay page shows exactly what's charged.
        $gateways = array_map(fn (array $gateway): array => $gateway + [
            'fee_amount' => currencyFormat(ProcessingFee::amount($outstanding, $gateway['name']), $model->currency, includeSymbol: false),
            'payable' => currencyFormat(ProcessingFee::addTo($outstanding, $gateway['name']), $model->currency, includeSymbol: false),
        ], $this->invoices->gatewaysFor($model->currency));

        return successResponse('', [
            'invoice' => [
                'id' => $model->id,
                'number' => $model->number,
                'date' => $model->date,
                'grand_total' => currencyFormat($model->grand_total, $model->currency, includeSymbol: false),
                'currency' => $model->currency,
                'status' => $model->status,
            ],
            'items' => $items->map(function ($item) use ($model) {
                $data = $item->toArray();
                $product = Product::find($item->product_id);
                // Only per-agent plans show an agent count (not extras lines or flat-price plans).
                $data['agents'] = $model->type === EntitlementSalesService::INVOICE_TYPE || ! EntitlementService::perAgent(Plan::find($item->plan_id))
                    ? null
                    : agentCount($item->agents);
                $data['image'] = $product?->image;
                $data['subtotal'] = currencyFormat($item->subtotal, $model->currency, includeSymbol: false);

                return $data;
            }),
            'summary' => $this->invoiceSummary($model, $items),
            'paid' => currencyFormat($model->paidTotal(), $model->currency, includeSymbol: false),
            'amount' => currencyFormat($outstanding, $model->currency, includeSymbol: false),
            'credit_applied' => currencyFormat($creditApplied, $model->currency, includeSymbol: false),
            'available_credit' => currencyFormat($this->invoices->availableCredit((int) $model->user_id, $model->currency), $model->currency, includeSymbol: false),
            'currency' => $model->currency,
            'currency_symbol' => Currency::where('code', $model->currency)->value('symbol'),
            'gateways' => $gateways,
            'stripe_key' => $this->invoices->publishableKey(),
            'auto_renew' => $this->autoRenewNote($model),
        ]);
    }

    /**
     * Auto-renewal was chosen for this purchase: the page says so, with the first renewal charge's date when it is known.
     *
     * @return array{date: string|null}|null
     */
    private function autoRenewNote(Invoice $invoice): ?array
    {
        if (! ($invoice->metadata['auto_renew_opt_in'] ?? false)) {
            return null;
        }
        $end = Subscription::whereIn('order_id', $invoice->orders()->pluck('orders.id'))->min('current_period_end');
        $months = $invoice->invoiceItem()->get()->map(fn ($item): ?int => Plan::find($item->plan_id)?->intervalMonths())->filter()->min();
        $from = $end !== null ? CarbonImmutable::parse((string) $end)->addDay() : CarbonImmutable::today();

        return ['date' => $months !== null ? $from->max(CarbonImmutable::today())->addMonthsNoOverflow($months)->toDateString() : null];
    }

    /**
     * Pay an invoice entirely out of the client's own credit balance — used only
     * when the available balance fully covers what's owed, so fulfilment can run
     * immediately with no gateway step. A partial balance is never committed here;
     * it's carried through the Stripe/Razorpay session instead (see {@see stripeSession}
     * / {@see razorpayOrder}) and only actually spent once that payment is confirmed.
     */
    public function applyCredit(Request $request, int $invoice): JsonResponse
    {
        $model = $this->authorizedInvoice($request, $invoice);

        try {
            $result = $this->invoices->applyCredit($model);

            return successResponse(__('message.payment_updated_succcessfully'), $result);
        } catch (Throwable $throwable) {
            return $this->failed($throwable, $model);
        }
    }

    /**
     * Subtotal + per-tax breakdown for an invoice, from the persisted
     * invoice_tax_lines (every invoice — cart, admin, renewal, and historical
     * via backfill — has these). Grouped per tax label.
     *
     * @return array{subtotal: mixed, subtotal_ex_tax: mixed, prices_include_tax: bool, tax_label: string, taxes: array<int, array{label: string|null, rate: float, amount: mixed}>, tax_total: mixed, discount: mixed, coupon_code: string|null, processing_fee: mixed, processing_fee_rate: string|null, grand_total: mixed}
     */
    private function invoiceSummary(Invoice $model, mixed $items): array
    {
        $currency = $model->currency;

        $subtotal = (float) $items->sum(fn ($i): float => (float) $i->subtotal);

        // Keep amounts as raw floats so $taxTotal can be summed numerically.
        $taxLines = InvoiceTaxLine::where('invoice_id', $model->id)->get()
            ->groupBy('label')
            ->map(fn ($group): array => [
                'label' => $group->first()?->label,
                'rate' => (float) $group->first()?->rate,
                'amount' => (float) $group->sum('amount'),
            ])->values()->all();

        $taxTotal = (float) collect($taxLines)->sum('amount');
        $pricesIncludeTax = (int) TaxOption::find(1)?->inclusive === 1;

        // Format only at the response boundary.
        $taxes = array_map(
            fn (array $t): array => array_merge($t, ['amount' => currencyFormat($t['amount'], $currency, includeSymbol: false)]),
            $taxLines
        );

        $subtotalExTax = $pricesIncludeTax ? $subtotal - $taxTotal : $subtotal;
        // The gateway's fee is added to grand_total once paid (applyProcessingFee); it's
        // whatever the total holds beyond the other rows, so the summary adds up.
        $processingFee = $model->processing_fee
            ? max(0.0, (float) $model->grand_total - ($subtotalExTax + $taxTotal - (float) $model->discount))
            : 0.0;

        return [
            'subtotal' => currencyFormat($subtotal, $currency, includeSymbol: false),
            'subtotal_ex_tax' => currencyFormat($subtotalExTax, $currency, includeSymbol: false),
            'prices_include_tax' => $pricesIncludeTax,
            'tax_label' => collect($taxLines)->pluck('label')->unique()->implode(' + '),
            'taxes' => $taxes,
            'tax_total' => currencyFormat($taxTotal, $currency, includeSymbol: false),
            'discount' => currencyFormat($model->discount, $currency, includeSymbol: false),
            'coupon_code' => $model->coupon_code,
            'processing_fee' => currencyFormat($processingFee, $currency, includeSymbol: false),
            'processing_fee_rate' => $processingFee > 0.005 ? $model->processing_fee : null,
            'grand_total' => currencyFormat($model->grand_total, $currency, includeSymbol: false),
        ];
    }

    /**
     * Post-payment success summary for an invoice (invoice + orders + payment),
     * for the SPA success page. Stateless + refreshable; derived from the paid
     * invoice, not the session.
     */
    public function paySuccess(Request $request, int $invoice): JsonResponse
    {
        $model = $this->authorizedInvoice($request, $invoice);

        // Credit + gateway is two payments; show both, not only the latest.
        $paymentMethods = $model->payments()->oldest('payments.created_at')->pluck('payment_method')->unique()->implode(' + ');
        // This invoice's own line price — the order's price_override is the original purchase
        // price, so a renewal at a different price showed the wrong amount.
        $linePrices = $model->invoiceItem()->pluck('subtotal', 'product_id');
        // An extras purchase adds to an order already bought; listing it would read as buying the product again.
        $orderIds = $model->isExtrasPurchase() ? [] : OrderInvoiceRelation::where('invoice_id', $model->id)->pluck('order_id');
        $cloudProducts = cloudPopupProducts();

        $orders = Order::whereIn('id', $orderIds)->get()->map(function ($order) use ($cloudProducts, $model, $linePrices): array {
            $product = Product::select('id', 'name', 'image', 'downloadable')->find($order->product);

            $downloadable = $product && ! in_array($product->id, $cloudProducts) && $product->downloadable;

            return [
                'id' => $order->id,
                'number' => $order->number,
                'product_id' => $product?->id,
                'product_name' => $product?->name,
                'image' => $product?->image,
                'qty' => $order->qty,
                'price' => currencyFormat($linePrices[$order->product] ?? $order->price_override, $model->currency, includeSymbol: false),
                'downloadable' => $downloadable,
                'download_url' => $downloadable ? url('download/'.$order->id) : null,
            ];
        });

        return successResponse('', [
            'invoice' => [
                'id' => $model->id,
                'number' => $model->number,
                'grand_total' => currencyFormat($model->grand_total, $model->currency, includeSymbol: false),
                'currency' => $model->currency,
                'currency_symbol' => Currency::where('code', $model->currency)->value('symbol'),
                'status' => $model->status,
                'date' => $model->created_at,
            ],
            'payment_method' => $paymentMethods ?: null,
            'orders' => $orders,
            'summary' => $this->invoiceSummary($model, $model->invoiceItem()->get()),
        ]);
    }

    /**
     * Create an embedded Stripe Checkout Session for an invoice.
     *
     * Returns the session client secret + id and the publishable key. The SPA
     * mounts Stripe's embedded checkout with the client secret and, in the
     * checkout's onComplete callback, calls stripeConfirm with the session id.
     */
    public function stripeSession(Request $request, int $invoice): JsonResponse
    {
        $model = $this->authorizedInvoice($request, $invoice);

        try {
            return successResponse('', $this->invoices->start($model, 'Stripe', $request->boolean('use_credit'))->clientConfig);
        } catch (Throwable $throwable) {
            return $this->failed($throwable, $model);
        }
    }

    /**
     * Confirm a completed Stripe Checkout Session and fulfil the invoice.
     * The session is re-fetched from Stripe server-side; the client-supplied
     * session id is only a pointer, never the source of truth.
     */
    public function stripeConfirm(Request $request, int $invoice): JsonResponse
    {
        $model = $this->authorizedInvoice($request, $invoice);

        try {
            $paid = $this->invoices->confirm($model, 'Stripe', ['payment_intent' => $request->input('payment_intent')]);

            return $paid
                ? successResponse('success', [])
                : errorResponse(__('message.payment_declined_try_other_gateway'));
        } catch (PaymentUnderReview $e) {
            return errorResponse($e->getMessage(), 409, ['under_review' => true]);
        } catch (Throwable $throwable) {
            return $this->failed($throwable, $model);
        }
    }

    /**
     * Create a Razorpay Order for an invoice and return the Checkout config the
     * SPA passes to `new Razorpay(options)`.
     */
    public function razorpayOrder(Request $request, int $invoice): JsonResponse
    {
        $model = $this->authorizedInvoice($request, $invoice);

        try {
            return successResponse('', ['razorpay' => $this->invoices->start($model, 'Razorpay', $request->boolean('use_credit'))->clientConfig]);
        } catch (Throwable $throwable) {
            return $this->failed($throwable, $model);
        }
    }

    /**
     * Verify a completed Razorpay Checkout payment and fulfil the invoice.
     * The signature is re-verified server-side; the client-supplied fields
     * are only pointers, never the source of truth.
     */
    public function razorpayConfirm(Request $request, int $invoice): JsonResponse
    {
        $model = $this->authorizedInvoice($request, $invoice);

        try {
            $paid = $this->invoices->confirm($model, 'Razorpay', $request->only([
                'razorpay_order_id',
                'razorpay_payment_id',
                'razorpay_signature',
            ]));

            return $paid
                ? successResponse('success', [])
                : errorResponse(__('message.payment_declined_try_other_gateway'));
        } catch (PaymentUnderReview $e) {
            return errorResponse($e->getMessage(), 409, ['under_review' => true]);
        } catch (Throwable $throwable) {
            return $this->failed($throwable, $model);
        }
    }

    /**
     * Gateway webhook — one entry point for every gateway and every event (purchases, renewals,
     * open payments, refunds, saved-method updates). The gateway says which headers it signs with.
     */
    public function webhook(Request $request, string $gateway): JsonResponse
    {
        $manager = resolve(PaymentService::class)->manager();
        abort_unless($manager->has($gateway), 404);
        $driver = $manager->gateway($gateway);
        abort_unless($driver instanceof GatewayDescriptor, 404);
        $idHeader = $driver->webhookEventIdHeader();

        $processed = $this->webhooks->receive(
            $driver->name(),
            $request->getContent(),
            (string) $request->header($driver->webhookSignatureHeader()),
            $idHeader !== null ? $request->header($idHeader) : null,
        );

        return $processed
            ? successResponse('Webhook processed')
            : errorResponse('Invalid signature', 400);
    }

    /**
     * Our own refusals (a used-up coupon, a cancelled invoice) are written for the customer; a gateway's or the
     * database's error is not: it goes to the log.
     */
    private function failed(Throwable $e, Invoice $invoice): JsonResponse
    {
        if ($e::class === Exception::class) {
            return errorResponse($e->getMessage());
        }
        Log::error('Invoice payment failed', ['invoice' => $invoice->id, 'exception' => $e]);

        return errorResponse(__('message.payment_could_not_start'));
    }

    protected function authorizedInvoice(Request $request, int $invoiceId): Invoice
    {
        $invoice = Invoice::find($invoiceId);
        abort_if(! $invoice, 404, __('message.invoice_not_found'));
        abort_if((int) $invoice->user_id !== (int) $request->user()?->getAuthIdentifier(), 403, 'Forbidden');

        return $invoice;
    }
}
