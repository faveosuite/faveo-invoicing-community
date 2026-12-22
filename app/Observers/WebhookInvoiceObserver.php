<?php

declare(strict_types=1);

namespace App\Observers;

use App\Model\Order\Invoice;
use App\Services\Webhooks\HelpdeskWebhooks;

/**
 * invoice.created / invoice.paid / invoice.partially_paid for invoices saved through the model.
 * Payments that settle an invoice with a query-builder update go through
 * PostPaymentService::recordPayment, which reports them itself.
 */
class WebhookInvoiceObserver
{
    public function __construct(private readonly HelpdeskWebhooks $webhooks)
    {
    }

    public function created(Invoice $invoice): void
    {
        $this->webhooks->invoiceCreated($invoice);
    }

    public function updated(Invoice $invoice): void
    {
        if ($invoice->wasChanged('status')) {
            $this->webhooks->invoiceStatusChanged($invoice);
        }
    }
}
