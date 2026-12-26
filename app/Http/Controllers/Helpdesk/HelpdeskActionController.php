<?php

declare(strict_types=1);

namespace App\Http\Controllers\Helpdesk;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpdesk\Concerns\HelpdeskResponses;
use App\Http\Controllers\Helpdesk\Concerns\ValidationRules;
use App\Http\Controllers\Order\InvoiceController;
use App\Model\Common\Template;
use App\Model\Common\TemplateType;
use App\Model\Helpdesk\InvoicePaymentLink;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Product\Subscription;
use App\Services\Helpdesk\HelpdeskActionException;
use App\Services\Helpdesk\HelpdeskActor;
use App\Services\Helpdesk\PaymentLinkService;
use App\Services\Helpdesk\RecordPresenter;
use App\Services\Helpdesk\RenewalInvoiceService;
use App\Services\Helpdesk\SubscriptionActions;
use App\Services\Payment\InvoicePaymentService;
use App\Services\Webhooks\HelpdeskWebhooks;
use App\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;

/**
 * Agent actions for Faveo Helpdesk panels (POST helpdesk/invoices/* and helpdesk/orders/*).
 *
 * Staff only (auth + admin); tokens need helpdesk.invoices or helpdesk.subscriptions. Every POST
 * needs an Idempotency-Key header (see HelpdeskIdempotency), is recorded in the activity log with
 * the token owner as causer and the helpdesk agent from X-Faveo-Agent, and answers a refusal with
 * a machine-readable "code" (422 not actionable, 412 validation, 404 not found).
 */
class HelpdeskActionController extends Controller
{
    use HelpdeskResponses;

    public function __construct(
        private readonly PaymentLinkService $paymentLinks,
        private readonly InvoicePaymentService $payments,
    ) {
        $this->middleware('auth');
        $this->middleware('admin');
    }

    /**
     * POST helpdesk/invoices/{id}/send {to?, note?}
     */
    public function sendInvoice(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'to' => ['nullable', 'email', 'max:191'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $invoice = Invoice::with('user')->find($id);
        if (! $invoice instanceof Invoice || ! $invoice->user instanceof User) {
            return $this->fail(__('message.invoice_not_found'), 'not_found', 404);
        }

        try {
            $to = $this->allowedRecipient($invoice->user, $data['to'] ?? null);
            $this->ensureMailConfigured();
            $this->throttleSend($invoice);
            $this->mailInvoice($invoice, $to);
        } catch (HelpdeskActionException $exception) {
            return $this->refused($exception);
        }

        HelpdeskActor::audit($request, 'invoice_sent', $invoice, ['invoice_number' => $invoice->number, 'sent_to' => $to, 'note' => $data['note'] ?? null]);

        return $this->ok([
            'invoice_id' => $invoice->id,
            'sent_to' => $to,
            'sent_at' => now()->toJSON(),
        ], __('helpdesk.invoice_sent'));
    }

    /**
     * POST helpdesk/invoices/{id}/payment-link {expires_in_hours?, send_email?, to?}
     */
    public function createPaymentLink(Request $request, int $id): JsonResponse
    {
        $max = (int) config('helpdesk.payment_links.max_hours', 720);
        $data = $request->validate([
            'expires_in_hours' => ['nullable', 'integer', ValidationRules::MIN_ONE, 'max:'.$max],
            'send_email' => ['nullable', 'boolean'],
            'to' => ['nullable', 'email', 'max:191'],
        ]);

        $invoice = Invoice::with('user')->find($id);
        if (! $invoice instanceof Invoice || ! $invoice->user instanceof User) {
            return $this->fail(__('message.invoice_not_found'), 'not_found', 404);
        }

        try {
            $sendTo = $request->boolean('send_email') ? $this->allowedRecipient($invoice->user, $data['to'] ?? null) : null;
            if ($sendTo !== null) {
                $this->ensureMailConfigured();
            }
            $hours = (int) ($data['expires_in_hours'] ?? config('helpdesk.payment_links.default_hours', 72));
            ['link' => $link, 'url' => $url] = $this->paymentLinks->create($invoice, $hours, $this->actor($request));
            if ($sendTo !== null) {
                $this->mailInvoice($invoice, $sendTo, $url);
            }
        } catch (HelpdeskActionException $exception) {
            return $this->refused($exception);
        }

        HelpdeskActor::audit($request, 'payment_link_created', $invoice, [
            'invoice_number' => $invoice->number, 'payment_link_id' => $link->id, 'expires_at' => $link->expires_at->toJSON(), 'sent_to' => $sendTo,
        ]);

        return $this->ok([
            'id' => $link->id,
            'url' => $url,
            'expires_at' => $link->expires_at->toJSON(),
            'amount_due' => $this->money($this->payments->outstanding($invoice)),
            'currency' => $invoice->currency,
            'sent_to' => $sendTo,
        ], __('helpdesk.payment_link_created'));
    }

    /**
     * GET helpdesk/invoices/{id}/payment-links
     */
    public function paymentLinks(int $id): JsonResponse
    {
        if (! Invoice::whereKey($id)->exists()) {
            return $this->fail(__('message.invoice_not_found'), 'not_found', 404);
        }

        $links = InvoicePaymentLink::where('invoice_id', $id)->latest('id')->limit(50)->get();

        return $this->ok(['payment_links' => $links->map(PaymentLinkService::present(...))->values()->all()]);
    }

    /**
     * DELETE helpdesk/payment-links/{id}
     */
    public function revokePaymentLink(Request $request, int $id): JsonResponse
    {
        $link = InvoicePaymentLink::find($id);
        if (! $link instanceof InvoicePaymentLink) {
            return $this->fail(__('helpdesk.payment_link_not_found'), 'not_found', 404);
        }

        $this->paymentLinks->revoke($link, $this->actor($request));
        HelpdeskActor::audit($request, 'payment_link_revoked', $link->invoice, ['payment_link_id' => $link->id]);

        return $this->ok(PaymentLinkService::present($link->refresh()), __('helpdesk.payment_link_revoked'));
    }

    /**
     * POST helpdesk/orders/{id}/renewal-invoice {plan_id?, send_email?, payment_link?, expires_in_hours?}
     */
    public function renewalInvoice(Request $request, int $id, RenewalInvoiceService $renewals): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => ['nullable', 'integer'],
            'send_email' => ['nullable', 'boolean'],
            'payment_link' => ['nullable', 'boolean'],
            'expires_in_hours' => ['nullable', 'integer', ValidationRules::MIN_ONE, 'max:'.(int) config('helpdesk.payment_links.max_hours', 720)],
            ...HelpdeskActor::REFERENCE_URL_RULES,
        ]);

        $order = Order::find($id);
        if (! $order instanceof Order) {
            return $this->fail(__('message.record_not_found'), 'not_found', 404);
        }

        try {
            if ($request->boolean('send_email')) {
                $this->ensureMailConfigured();
            }
            ['invoice' => $invoice, 'existing' => $existing] = DB::transaction(fn (): array => $renewals->create($order, isset($data['plan_id']) ? (int) $data['plan_id'] : null));

            $link = null;
            if ($request->boolean('payment_link')) {
                $hours = (int) ($data['expires_in_hours'] ?? config('helpdesk.payment_links.default_hours', 72));
                $created = $this->paymentLinks->create($invoice, $hours, $this->actor($request));
                $link = ['id' => $created['link']->id, 'url' => $created['url'], 'expires_at' => $created['link']->expires_at->toJSON()];
            }

            $invoice->loadMissing('user');
            $sentTo = null;
            if ($request->boolean('send_email') && $invoice->user instanceof User) {
                $sentTo = (string) $invoice->user->email;
                $this->mailInvoice($invoice, $sentTo, $link['url'] ?? null);
            }
        } catch (HelpdeskActionException $exception) {
            return $this->refused($exception);
        }

        if (! $existing) {
            HelpdeskActor::note($request, (int) $order->client, __('helpdesk.note_renewal_invoice', ['invoice' => $invoice->number, 'order' => $order->number]));
        }
        HelpdeskActor::audit($request, 'renewal_invoice_created', $order, [
            'order_number' => $order->number, 'invoice_id' => $invoice->id, 'existing' => $existing, 'sent_to' => $sentTo,
        ]);

        return $this->ok([
            'invoice' => [
                'id' => $invoice->id,
                'number' => (string) $invoice->number,
                'grand_total' => $this->money((float) $invoice->grand_total),
                'currency' => $invoice->currency,
                'status' => strtolower((string) $invoice->status),
                'links' => ['admin_url' => RecordPresenter::adminUrl('invoices/'.$invoice->id)],
            ],
            'existing' => $existing,
            'payment_link' => $link,
            'sent_to' => $sentTo,
        ], $existing ? __('message.existings_invoice') : __('helpdesk.renewal_invoice_created'));
    }

    /**
     * POST helpdesk/orders/{id}/cancel-subscription {when, reason?, note?}
     */
    public function cancelSubscription(Request $request, int $id, SubscriptionActions $actions): JsonResponse
    {
        $data = $request->validate([
            'when' => ['required', Rule::in(['end_of_term', 'now'])],
            'reason' => ['nullable', 'string', 'max:64'],
            'note' => ['nullable', 'string', 'max:1000'],
            ...HelpdeskActor::REFERENCE_URL_RULES,
        ]);

        $order = Order::find($id);
        if (! $order instanceof Order) {
            return $this->fail(__('message.record_not_found'), 'not_found', 404);
        }

        try {
            $result = $actions->cancel($order, $data['when']);
        } catch (HelpdeskActionException $exception) {
            return $this->refused($exception);
        }

        $reason = $data['reason'] ?? 'customer_request';
        $cancelled = $order->subscription()->first();
        if ($cancelled instanceof Subscription) {
            resolve(HelpdeskWebhooks::class)->subscriptionCancelled($cancelled, 'helpdesk', $reason);
        }
        HelpdeskActor::note($request, (int) $order->client, __('helpdesk.note_cancelled_'.$data['when'], ['order' => $order->number, 'reason' => $reason])
            .(empty($data['note']) ? '' : ' '.$data['note']));
        HelpdeskActor::audit($request, 'subscription_cancelled', $order, [
            'order_number' => $order->number, 'when' => $data['when'], 'reason' => $reason, 'note' => $data['note'] ?? null,
        ]);

        $subscription = $actions->subscriptionSnapshot($order);

        return $this->ok([
            'order_id' => $order->id,
            'when' => $data['when'],
            'auto_renew_state' => $subscription['auto_renew_state'] ?? 'inactive',
            'access_until' => $result['access_until'],
        ], __('helpdesk.subscription_cancelled'));
    }

    /**
     * POST helpdesk/orders/{id}/extend {days, fields?, reason?}
     */
    public function extend(Request $request, int $id, SubscriptionActions $actions): JsonResponse
    {
        $data = $request->validate([
            'days' => ['required', 'integer', ValidationRules::MIN_ONE, 'max:'.(int) config('helpdesk.max_extend_days', 90)],
            'fields' => ['nullable', 'array', ValidationRules::MIN_ONE],
            'fields.*' => ['string', 'distinct', Rule::in(SubscriptionActions::DATE_FIELDS)],
            'reason' => ['nullable', 'string', 'max:255'],
            ...HelpdeskActor::REFERENCE_URL_RULES,
        ]);

        $order = Order::find($id);
        if (! $order instanceof Order) {
            return $this->fail(__('message.record_not_found'), 'not_found', 404);
        }

        $fields = array_values($data['fields'] ?? SubscriptionActions::DATE_FIELDS);

        try {
            $dates = $actions->extend($order, (int) $data['days'], $fields);
        } catch (HelpdeskActionException $exception) {
            return $this->refused($exception);
        }

        HelpdeskActor::note($request, (int) $order->client, __('helpdesk.note_extended', ['order' => $order->number, 'days' => $data['days']])
            .(empty($data['reason']) ? '' : ' '.$data['reason']));
        HelpdeskActor::audit($request, 'subscription_extended', $order, [
            'order_number' => $order->number, 'days' => (int) $data['days'], 'fields' => $fields, 'reason' => $data['reason'] ?? null, 'dates' => $dates,
        ]);

        return $this->ok(['order_id' => $order->id, 'days' => (int) $data['days'], 'dates' => $dates, 'subscription' => $actions->subscriptionSnapshot($order)], __('helpdesk.subscription_extended'));
    }

    /**
     * POST helpdesk/orders/{id}/reissue-licence {reason?}
     */
    public function reissueLicence(Request $request, int $id, SubscriptionActions $actions): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255'], ...HelpdeskActor::REFERENCE_URL_RULES]);

        $order = Order::find($id);
        if (! $order instanceof Order) {
            return $this->fail(__('message.record_not_found'), 'not_found', 404);
        }

        try {
            $actions->reissue($order);
        } catch (HelpdeskActionException $exception) {
            return $this->refused($exception);
        }

        HelpdeskActor::note($request, (int) $order->client, __('helpdesk.note_reissued', ['order' => $order->number])
            .(empty($data['reason']) ? '' : ' '.$data['reason']));
        HelpdeskActor::audit($request, 'licence_reissued', $order, ['order_number' => $order->number, 'reason' => $data['reason'] ?? null]);

        return $this->ok(['order_id' => $order->id, 'reissued_at' => now()->toJSON()], __('message.license_reissued'));
    }

    /**
     * The client's own address, or another address that belongs to a member of one of the
     * client's organisations. Anything else is refused, so a token cannot mail invoices to
     * arbitrary people.
     */
    private function allowedRecipient(User $client, ?string $to): string
    {
        $to = $to !== null ? strtolower(trim($to)) : null;
        if ($to === null || $to === '' || $to === strtolower((string) $client->email)) {
            return (string) $client->email;
        }

        $member = User::query()
            ->where(DB::raw('LOWER(email)'), $to)
            ->where('role', '!=', 'admin')
            ->whereHas('organizations', fn ($q) => $q->whereIn('organizations.id', $client->organizations()->select('organizations.id')))
            ->first();

        if (! $member instanceof User) {
            throw new HelpdeskActionException('recipient_not_allowed', __('helpdesk.recipient_not_allowed'));
        }

        return (string) $member->email;
    }

    private function throttleSend(Invoice $invoice): void
    {
        $key = 'helpdesk-invoice-send:'.$invoice->id;
        $max = (int) config('helpdesk.invoice_send_per_hour', 3);
        if (RateLimiter::tooManyAttempts($key, $max)) {
            $retry = RateLimiter::availableIn($key);

            throw new HelpdeskActionException('too_many_sends', __('helpdesk.invoice_send_throttled', ['minutes' => (int) ceil($retry / 60)]), 429, [], $retry);
        }
        RateLimiter::hit($key, 3600);
    }

    private function ensureMailConfigured(): void
    {
        if (! emailSendingStatus() || ! TemplateType::getSelectedTemplate('invoice_mail') instanceof Template) {
            throw new HelpdeskActionException('mail_not_configured', __('helpdesk.mail_not_configured'));
        }
    }

    private function mailInvoice(Invoice $invoice, string $to, ?string $url = null): void
    {
        $this->ensureMailConfigured();

        $sent = resolve(InvoiceController::class)->sendInvoiceMail((int) $invoice->user_id, (string) $invoice->number, (float) $invoice->grand_total, (int) $invoice->id, $to, $url);
        if (! $sent) {
            throw new HelpdeskActionException('mail_not_configured', __('helpdesk.mail_not_configured'));
        }
    }

    private function refused(HelpdeskActionException $exception): JsonResponse
    {
        $response = $this->fail($exception->getMessage(), $exception->errorCode, $exception->status, $exception->data === [] ? null : $exception->data);
        if ($exception->retryAfter !== null) {
            $response->headers->set('Retry-After', (string) $exception->retryAfter);
        }

        return $response;
    }

    private function money(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }
}
