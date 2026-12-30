<?php

declare(strict_types=1);

namespace App\Http\Controllers\Front;

use App\Model\Helpdesk\InvoicePaymentLink;
use App\Model\Order\Invoice;
use App\Services\Helpdesk\PaymentLinkService;
use App\Services\Payment\InvoicePaymentService;
use App\Services\Payment\WebhookInbox;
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
        WebhookInbox $webhooks,
        private readonly PaymentLinkService $links,
    ) {
        parent::__construct($invoices, $webhooks);
    }

    /**
     * The pay page data, minus the account's credit balance: credit is never offered to whoever
     * holds the link, so its amount is not shown to them either.
     */
    #[\Override]
    public function payInit(Request $request, int $invoice): JsonResponse
    {
        $response = parent::payInit($request, $invoice);
        $body = $response->getData(true);

        if (is_array($body['data'] ?? null)) {
            unset($body['data']['available_credit'], $body['data']['auto_renew']);
            $body['data']['credit_allowed'] = false;
            $response->setData($body);
        }

        return $response;
    }

    #[\Override]
    public function stripeSession(Request $request, int $invoice): JsonResponse
    {
        return $this->customerFacing(parent::stripeSession($request, $invoice));
    }

    #[\Override]
    public function razorpayOrder(Request $request, int $invoice): JsonResponse
    {
        return $this->customerFacing(parent::razorpayOrder($request, $invoice));
    }

    #[\Override]
    public function stripeConfirm(Request $request, int $invoice): JsonResponse
    {
        return $this->markUsedWhenPaid($this->customerFacing(parent::stripeConfirm($request, $invoice)));
    }

    #[\Override]
    public function razorpayConfirm(Request $request, int $invoice): JsonResponse
    {
        return $this->markUsedWhenPaid($this->customerFacing(parent::razorpayConfirm($request, $invoice)));
    }

    /**
     * A guest is a customer, not an admin: gateway and configuration errors ("Stripe secret key
     * is not configured.") are logged and replaced by a plain message. A declined payment keeps
     * its own message, which tells the customer what to do.
     */
    private function customerFacing(JsonResponse $response): JsonResponse
    {
        $body = $response->getData(true);
        if (($body['success'] ?? true) !== false) {
            return $response;
        }

        $message = $body['message'] ?? '';
        $keep = [__('message.payment_declined_try_other_gateway'), __('message.payment_link_invalid'), __('message.invoice_not_found'),
            __('message.payment_under_review_wait'), __('message.billing_charge_in_progress'), __('message.invoice_was_cancelled'), __('message.usage-of-code-completed')];
        if (is_string($message) && ! in_array($message, $keep, true)) {
            \Logger::exception(new \RuntimeException('Guest invoice payment failed: '.$message));
            $body['message'] = __('message.online_payment_unavailable');
            $response->setData($body);
        }

        return $response;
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

        // Nor is whoever pays through a link asked to renew: their card is never saved on the client's
        // account. The client can turn auto-renewal on from the order.
        if ($request->isMethod('POST') && ($invoice->metadata['auto_renew_opt_in'] ?? false)) {
            $invoice->update(['metadata' => array_diff_key($invoice->metadata, ['auto_renew_opt_in' => true])]);
        }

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
