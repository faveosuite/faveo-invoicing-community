<?php

declare(strict_types=1);

namespace App\Services\Payment\AutoRenewal;

use App\Http\Controllers\Order\BaseRenewController;
use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Order\Order;
use App\Model\Payment\AutoRenewal;
use App\Model\Payment\AutoRenewalEvent;
use App\Model\Payment\Plan;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Dto\RenewalEvent;
use App\Plugins\Payment\Support\Money;
use App\Services\Payment\ProcessingFee;
use App\User;
use Exception;
use Illuminate\Support\Facades\DB;

/** The invoice for a charge the gateway already took: built from the stored quote, totalled at what was charged. */
class RenewalInvoiceFactory
{
    public function create(AutoRenewal $row, RenewalEvent $event): Invoice
    {
        $order = Order::findOrFail($row->order_id);
        $sub = Subscription::where('order_id', $order->id)->firstOrFail();
        $product = Product::findOrFail($sub->product_id);
        $plan = Plan::findOrFail($sub->plan_id);
        $user = User::findOrFail($order->client);

        $quote = $row->quote !== null ? RenewalQuote::fromArray($row->quote) : null;
        if ($quote === null) {
            // A legacy row synced without a quote: price it now and say so.
            $quote = RenewalQuote::for($order, $plan, $user, (string) $row->gateway)
                ?? throw new Exception('No price for order '.$order->number.' in the customer currency.');
            $row->quote = $quote->toArray();
            AutoRenewalEvent::create(['auto_renewal_id' => $row->id, 'gateway' => (string) $row->gateway, 'type' => 'alert',
                'charge_key' => 'quote:'.($event->chargeKey ?? uniqid()), 'reason' => 'Renewal had no stored price; priced at charge time', 'source' => 'manager', 'created_at' => now()]);
        }

        $currency = $event->currency ?? $quote->currency;
        $item = (new BaseRenewController)->generateInvoice($product, $user, $order->id, $plan->id, $quote->net, '', $this->agents($order), $currency);
        if (! $item instanceof InvoiceItem) {
            throw new Exception('Failed to generate the renewal invoice for order '.$order->number.'.');
        }

        $invoice = Invoice::findOrFail($item->invoice_id);
        $invoice->update([
            'grand_total' => $event->amountMinor !== null ? Money::fromMinor($event->amountMinor, $currency) : $quote->total,
            'processing_fee' => $quote->feePercent > 0 ? ProcessingFee::label($quote->feePercent) : null,
        ]);

        return $invoice->fresh() ?? $invoice;
    }

    /** Agents on the order now: latest invoice line, else the serial key's last digits, else the first invoice. */
    private function agents(Order $order): mixed
    {
        $latest = DB::table('order_invoice_relations')->where('order_id', $order->id)->latest('id')->value('invoice_id');
        $agents = $latest ? DB::table('invoice_items')->where('invoice_id', $latest)->whereNotNull('agents')->value('agents') : null;

        if (! $agents && ! empty($order->serial_key)) {
            $digits = ltrim(substr((string) $order->serial_key, -4), '0');
            $agents = $digits !== '' ? (int) $digits : null;
        }

        if (! $agents) {
            $first = DB::table('order_invoice_relations')->where('order_id', $order->id)->oldest('id')->value('invoice_id');
            $agents = $first ? DB::table('invoice_items')->where('invoice_id', $first)->value('agents') : null;
        }

        return $agents;
    }
}
