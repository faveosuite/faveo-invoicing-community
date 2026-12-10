<?php

declare(strict_types=1);

namespace App\Http\Controllers\Front;

use App\Model\Helpdesk\InvoicePaymentLink;
use App\Model\Order\Invoice;
use App\Services\Helpdesk\PaymentLinkService;
use App\Services\Payment\InvoicePaymentService;
use App\Services\Payment\OpenPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Paying an invoice through a signed guest payment link (pay/invoice/{invoice}/*), without
 * logging in. The same flow as the logged-in pay page ({@see PaymentController}), with two
 * differences: the invoice is authorised by the link (signature, expiry, stored nonce, not
 * revoked) instead of by ownership, and the client's credit balance is never applied, because
 * whoever holds the link is not necessarily the account holder.
 */
class GuestInvoicePaymentController extends PaymentController
{
    private ?InvoicePaymentLink $link = null;

    public function __construct(
        InvoicePaymentService $invoices,
        OpenPaymentService $webhooks,
        private readonly PaymentLinkService $links,
    ) {
        parent::__construct($invoices, $webhooks);
    }

    #[\Override]
    public function stripeConfirm(Request $request, int $invoice): JsonResponse
    {
        return $this->markUsedWhenPaid(parent::stripeConfirm($request, $invoice));
    }

    #[\Override]
    public function razorpayConfirm(Request $request, int $invoice): JsonResponse
    {
        return $this->markUsedWhenPaid(parent::razorpayConfirm($request, $invoice));
    }

    #[\Override]
    protected function authorizedInvoice(Request $request, int $invoiceId): Invoice
    {
        $link = $this->links->resolve($request, $invoiceId);
        abort_if(! $link instanceof InvoicePaymentLink, 403, __('message.payment_link_invalid'));

        $invoice = Invoice::find($invoiceId);
        abort_if(! $invoice instanceof Invoice, 404, __('message.invoice_not_found'));

        // Credit belongs to the account, not to whoever holds the link.
        $request->merge(['use_credit' => false]);
        $this->link = $link;

        return $invoice;
    }

    private function markUsedWhenPaid(JsonResponse $response): JsonResponse
    {
        if ($this->link instanceof InvoicePaymentLink && ($response->getData(true)['success'] ?? false) === true) {
            $this->links->markUsed($this->link);
        }

        return $response;
    }
}
