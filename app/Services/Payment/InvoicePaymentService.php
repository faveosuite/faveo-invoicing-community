<?php

namespace App\Services\Payment;

use App\Billing\Events\BillingEventType;
use App\Billing\Events\Recorder;
use App\Billing\Payments\PaymentMethodService;
use App\Billing\Subscriptions\SubscriptionActions;
use App\Http\Controllers\Common\SettingsController;
use App\Http\Controllers\Order\InvoiceController;
use App\Http\Controllers\User\AdvanceSearchController;
use App\Model\Order\Invoice;
use App\Model\Order\Payment;
use App\Model\Payment\PaymentAttempt;
use App\Model\Payment\Promotion;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Contracts\RecurringPaymentGateway;
use App\Plugins\Payment\Dto\ChargeOutcome;
use App\Plugins\Payment\Dto\Customer;
use App\Plugins\Payment\Dto\PaymentRequest;
use App\Plugins\Payment\Dto\PaymentResult;
use App\Plugins\Payment\Dto\PaymentSession;
use App\Plugins\Payment\Exceptions\PaymentException;
use App\Plugins\Payment\Support\Money;
use App\Traits\Payment\PostPaymentHandle;
use App\User;
use Exception;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Invoice-payment domain logic.
 *
 * Sits between the controllers and the generalized {@see PaymentService}. It
 * owns everything that makes a payment an *invoice* payment: turning an
 * {@see Invoice} (+ the authenticated user) into a package {@see PaymentRequest},
 * computing the fee-inclusive amount due server-side, listing the gateways active
 * for a currency, and — on a verified payment — running order fulfilment via
 * {@see PostPaymentHandle}.
 *
 * The gateway mechanics themselves are delegated to {@see PaymentService}, which
 * stays domain-agnostic and reusable by other payment surfaces. Controllers
 * (Front\PaymentController) depend on THIS service so the
 * invoice flow has one home and no controller calls another.
 *
 * The flow is invoice-id driven and stateless — the amount payable is always
 * recomputed from the invoice, never trusted from the client or session.
 */
class InvoicePaymentService // NOSONAR - large class, kept whole: splitting it is a change of its own
{
    public function __construct(
        private readonly PaymentService $payments,
        private readonly PostPaymentService $postPayment,
        private readonly PaymentReviewNotifier $reviews = new PaymentReviewNotifier,
    ) {
    }

    /** Stripe publishable key, for the SPA to initialise Stripe.js. */
    public function publishableKey(): string
    {
        return $this->payments->publishableKey();
    }

    /** Outstanding balance on an invoice (grand total less payments recorded). */
    public function outstanding(Invoice $invoice): float
    {
        return $invoice->outstanding();
    }

    /**
     * Credit we granted the client — the only balance checkout offers them.
     * Unapplied payment ({@see UnappliedPaymentService}) is a separate pool
     * that only admins allocate (Apply Payment to Invoices); it's the
     * client's own unallocated money, not credit, so checkout never spends or
     * shows it. Doesn't cross currencies.
     */
    public function availableCredit(int $userId, string $currency): float
    {
        return resolve(AdvanceSearchController::class)->getExtraAmt($userId, $currency);
    }

    /** Spend that credit balance against an invoice. */
    private function spendBalance(Invoice $invoice, float $amount): void
    {
        resolve(InvoiceController::class)->updatePaymentByInvoice(
            (int) $invoice->user_id,
            [$invoice->id],
            'Credit Balance',
            Date::now(),
            [$amount],
            'success'
        );

        $invoice->refresh();
    }

    /** How much credit will be auto-applied to this invoice: the full balance in its currency, capped at what's owed. */
    public function creditApplied(Invoice $invoice): float
    {
        return min($this->outstanding($invoice), $this->availableCredit((int) $invoice->user_id, $invoice->currency));
    }

    /**
     * Pay an invoice out of the client's existing balance — the full available
     * amount is used automatically, up to what's owed; there's no
     * partial/manual amount to choose (mirrors a coupon: no per-payment
     * negotiation). See {@see spendBalance} for which pool it comes from.
     *
     * If the credit fully covers the invoice, fulfilment runs immediately (same
     * pipeline a real gateway payment triggers) since no gateway step follows.
     *
     * @return array{paid_in_full: bool}
     */
    public function applyCredit(Invoice $invoice): array
    {
        $this->ensureCanPay($invoice);
        // Claim under a row lock: two concurrent "pay with credit" calls on one invoice would
        // otherwise both pass the paid check, both spend and both fulfil (a downgrade's credit
        // granted twice, two orders). The loser waits, then sees it claimed. Fulfilment runs
        // inside the same transaction, as in confirm(): if it fails, the claim and the spent
        // credit roll back with it, so a retry can fulfil — instead of a "paid" invoice with
        // nothing delivered that every retry skips as already paid.
        $paidInFull = DB::transaction(function () use ($invoice): bool {
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($invoice->isVoid()) {
                throw new Exception(__('message.invoice_was_cancelled'));
            }

            // Already paid — re-running fulfilment would extend renewals/plans again for free.
            if (strtolower((string) $invoice->status) === 'success') {
                return true;
            }

            $this->ensureCouponNotUsedUp($invoice);

            $toApply = $this->creditApplied($invoice);

            // Nothing owed at all (e.g. a free product) needs no credit — only a
            // genuine shortfall (something owed, credit not enough) is an error.
            if ($toApply <= 0 && $this->outstanding($invoice) > 0) {
                throw new Exception(__('message.insufficient_credit_balance'));
            }

            if ($toApply > 0) {
                $this->spendBalance($invoice, $toApply);
            }

            $paidInFull = $this->outstanding($invoice) <= 0;
            if ($paidInFull) {
                $invoice->update(['status' => 'success']); // the claim
                $this->postPayment->handle($invoice, 'Credit Balance');
            }

            return $paidInFull;
        });

        return ['paid_in_full' => $paidInFull];
    }

    /**
     * Gateways active for a currency, each with its processing fee.
     *
     * @return array<int, array{name: string, processing_fee: float|null}>
     */
    public function gatewaysFor(string $currency): array
    {
        try {
            $names = SettingsController::checkPaymentGateway($currency);

            return array_map(fn ($name): array => [
                'name' => $name,
                'processing_fee' => ProcessingFee::percent($name) ?: null,
            ], $names);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Open a payment for an invoice and return the gateway's client config.
     *
     * $useCredit is a single yes/no choice ("use my credit balance or not") —
     * there's no partial amount to pick. When on, the full available credit is
     * applied, up to what's owed (mirrors a coupon: it just discounts, no
     * negotiation). It's embedded in the gateway session as metadata and only
     * ever really spent once {@see confirm} sees the gateway payment succeed;
     * nothing is written to the credit ledger here, so the same balance stays
     * free to use on another invoice right up until this one is actually paid.
     *
     * @throws PaymentException
     */
    public function start(Invoice $invoice, string $gateway, bool $useCredit = false): PaymentSession
    {
        $this->ensureCanPay($invoice);
        $this->ensureCouponNotUsedUp($invoice);

        $creditApplied = $useCredit ? $this->creditApplied($invoice) : 0;
        $request = $this->invoiceRequest($invoice, $gateway, $creditApplied);

        // Paying again for the same amount reopens the open order instead of creating a second
        // one (two Razorpay orders for one invoice can both be paid). Stripe gets this from its
        // idempotency key.
        $amountMinor = Money::toMinor($request->amount, $request->currency);
        $cardElement = $this->payments->checkoutFlow($gateway) === 'card_element';
        $open = $cardElement ? null : PaymentAttempt::where('payable_type', Invoice::class)
            ->where('payable_id', $invoice->id)->where('gateway', strtolower($gateway))->where('status', PaymentAttempt::STARTED)
            ->where('amount_minor', $amountMinor)->where('currency', $request->currency)->where('credit_applied', $creditApplied)
            ->latest('id')->first();
        $resumed = $open ? $this->payments->resumePayment($gateway, (string) $open->gateway_reference, $request) : null;
        if ($resumed) {
            return $resumed;
        }

        // Stripe uses a PaymentIntent so the SPA can collect card details in its
        // own UI; Razorpay opens its Checkout via the standard createPayment.
        $session = $cardElement
            ? $this->payments->startCardPayment($gateway, $request)
            : $this->payments->start($gateway, $request);

        // Stripe's idempotency key hands back the same PaymentIntent when the same payment is
        // asked for again (a second click, a reload): that intent's attempt is already on record.
        PaymentAttempt::createOrFirst([
            'gateway' => strtolower($gateway),
            'gateway_reference' => $session->id,
        ], [
            'payable_type' => Invoice::class,
            'payable_id' => $invoice->id,
            'user_id' => $invoice->user_id,
            'amount_minor' => $amountMinor,
            'currency' => $request->currency,
            'credit_applied' => $creditApplied,
        ]);

        return $session;
    }

    /** Refuses a cancelled invoice, and one that a charge on the customer's saved method may still pay. */
    private function ensureCanPay(Invoice $invoice): void
    {
        if ($invoice->newQuery()->whereKey($invoice->id)->where('status', 'void')->exists()) {
            throw new Exception(__('message.invoice_was_cancelled'));
        }
        $waiting = PaymentAttempt::where('payable_type', Invoice::class)->where('payable_id', $invoice->id)->whereNotNull('trigger')
            ->where('status', PaymentAttempt::COLLECTING)->get()->filter(fn (PaymentAttempt $a): bool => $a->blocksNewCharge());
        foreach ($waiting as $attempt) {
            // Waiting for the customer's approval, and here they are, paying another way: that charge is stopped first.
            $gateway = $attempt->outcome === ChargeOutcome::RequiresAction->value ? $this->payments->manager()->gateway($attempt->gateway) : null;
            if (! $gateway instanceof RecurringPaymentGateway || ! $gateway->cancelCharge($attempt->gateway_reference)) {
                throw new Exception(__('message.billing_charge_in_progress'));
            }
            $attempt->update(['outcome' => PaymentAttempt::EXPIRED, 'status' => PaymentAttempt::FAILED, 'resolved_at' => now(), 'next_retry_at' => null]);
        }
    }

    /**
     * Verify a gateway callback for an invoice and, when paid, fulfil the order.
     *
     * Idempotent two ways: a fully-paid invoice short-circuits to true so a
     * repeated callback / refresh cannot double-fulfil, and — for the case
     * where two DIFFERENT triggers (the client-side confirm call and the
     * gateway's own webhook) race each other for the same still-unpaid
     * invoice — an atomic claim on the invoice's status ensures only one of
     * them actually runs fulfilment; the other returns true without repeating
     * it. Package exceptions (PaymentException / SignatureVerificationException)
     * propagate to the caller.
     *
     * If the session was opened with a credit preview (see {@see start}), that
     * amount is spent for real now — atomically with the gateway payment being
     * recorded — never before. Re-clamped against the CURRENT balance (not just
     * trusted from the session) in case it was spent elsewhere on another
     * invoice in the meantime; the gateway already collected the rest either way.
     *
     * @param  array<string, mixed>  $payload  Raw gateway callback fields.
     *
     * @throws PaymentUnderReview when the money was taken but could not be applied: never "declined, try again"
     */
    public function confirm(Invoice $invoice, string $gateway, array $payload, bool $verifiedWebhook = false): bool
    {
        // Gateways skip their own signature check for a webhook-sourced capture (the webhook's
        // signature was already verified; the payment is fetched from the gateway instead). Only
        // the dispatcher may say so — never a value that arrived in request data.
        $payload['is_webhook'] = $verifiedWebhook;

        // Capture first, even for a paid invoice: a second charge must reach review, not be ignored.
        $result = $this->payments->capture($gateway, $payload);
        if (! $result->paid) {
            return $this->outstanding($invoice) <= 0;
        }

        if ($this->applyPayment($invoice, $gateway, $result, $verifiedWebhook ? 'webhook' : 'browser') === 'needs_review') {
            throw new PaymentUnderReview;
        }

        return true;
    }

    /**
     * The one place a successful gateway charge is applied to an invoice.
     *
     * Returns 'fulfilled', 'already_applied' (this charge is already recorded, or another
     * caller is fulfilling it right now) or 'needs_review' (money taken that we can't apply
     * automatically: a second charge, a cancelled invoice, the wrong invoice, currency or amount). Review cases
     * are flagged on the payment attempt and emailed to the admin and the customer.
     *
     * @param  string  $source  'browser', 'webhook' or 'reconciler'
     */
    public function applyPayment(Invoice $invoice, string $gateway, PaymentResult $result, string $source): string
    {
        [$outcome, $reason] = DB::transaction(fn (): array => $this->fulfilOrRefuse($invoice, $gateway, $result));

        if ($outcome === 'needs_review') {
            $this->reviews->flag(PaymentAttempt::matching($gateway, $result), $invoice, $result, (string) $reason, $source);
        }

        return $outcome;
    }

    /**
     * Fulfils the invoice from this charge, or says why not. Runs inside applyPayment()'s transaction.
     *
     * @return array{string, string|null} the outcome, and the reason when it needs review
     */
    private function fulfilOrRefuse(Invoice $invoice, string $gateway, PaymentResult $result): array
    {
        // Serialises the browser return and the webhook for the same invoice.
        $invoice->newQuery()->whereKey($invoice->id)->lockForUpdate()->first();
        $invoice->refresh();

        if ($result->reference && Payment::where('gateway_reference', $result->reference)->exists()) {
            return ['already_applied', null];
        }
        if ($invoice->isVoid()) {
            return ['needs_review', 'invoice_cancelled'];
        }
        if ($this->outstanding($invoice) <= 0) {
            // Paid before charge ids were stored: a reload or redelivery of that same charge, not a second one.
            // ponytail: can't tell an old charge from a new one on these legacy rows; they age out.
            $legacy = $invoice->payments()->whereNull('payments.gateway_reference')->where('payments.payment_method', $gateway)->exists();

            return $legacy ? ['already_applied', null] : ['needs_review', 'duplicate_payment'];
        }
        if (! $this->referenceBelongsToInvoice($result, $invoice)) {
            return ['needs_review', 'reference_mismatch'];
        }
        if (strtoupper((string) ($result->raw['currency'] ?? '')) !== strtoupper((string) $invoice->currency)) {
            return ['needs_review', 'currency_mismatch'];
        }

        // The credit this payment was opened with comes from what WE stamped on the gateway
        // payment at start() (Stripe `metadata`, Razorpay `notes`), never the browser's payload.
        // Re-clamped to the current balance in case it was spent elsewhere meanwhile.
        $stamped = $result->raw['metadata'] ?? $result->raw['notes'] ?? [];
        $creditApplied = min((float) ($stamped['credit_applied'] ?? 0), $this->availableCredit((int) $invoice->user_id, $invoice->currency));

        // The invoice may have been rebuilt bigger after the payment was opened, or the
        // previewed credit spent elsewhere: fulfil only if the capture covers what is due now.
        if (! $this->capturedCovers($result, $invoice, $gateway, $creditApplied)) {
            return ['needs_review', 'amount_short'];
        }

        // Another caller without a reference (or a legacy path) may already have claimed it.
        if (! $this->fulfil($invoice, $gateway, $result, $creditApplied)) {
            return ['already_applied', null];
        }

        return ['fulfilled', null];
    }

    /** Claim, spend credit, record fee and payment, provision. False when another caller already claimed it. Runs inside a transaction. */
    private function fulfil(Invoice $invoice, string $gateway, PaymentResult $result, float $creditApplied): bool
    {
        $claimed = $invoice->newQuery()->whereKey($invoice->id)->where('status', '!=', 'success')->update(['status' => 'success']);
        if (! $claimed) {
            return false;
        }
        $invoice->refresh();

        if ($creditApplied > 0) {
            $this->spendBalance($invoice, $creditApplied);
            // Applying credit re-derives the status as "partially paid" until the gateway
            // payment is recorded below; restore the claim.
            $invoice->newQuery()->whereKey($invoice->id)->update(['status' => 'success']);
            $invoice->refresh();
        }

        // Persist the processing fee actually charged, so invoice and payment match the card charge.
        $this->applyProcessingFee($invoice, $gateway);

        $this->postPayment->handle($invoice, $gateway, $result->reference);

        if ($invoice->metadata['auto_renew_opt_in'] ?? false) {
            $this->activateAutoRenewalOptIn($invoice, $gateway, $result);
        }

        PaymentAttempt::matching($gateway, $result)?->update(['status' => PaymentAttempt::SUCCEEDED, 'gateway_charge_id' => $result->reference]);

        return true;
    }

    /**
     * Unpaid invoices don't count as coupon uses, so several could carry a 1-use code —
     * stop the one that would go past the limit before anything is charged. An invoice
     * already part-paid is itself one of the counted uses, so it may finish.
     * ponytail: two payments starting at the same instant can both pass; lock the
     * promotion row if that ever matters.
     */
    private function ensureCouponNotUsedUp(Invoice $invoice): void
    {
        if (! $invoice->coupon_code || $invoice->paidTotal() > 0) {
            return;
        }

        $promo = Promotion::where('code', $invoice->coupon_code)->first();
        if ($promo?->isUsedUp($invoice->id)) {
            throw new Exception(__('message.usage-of-code-completed'));
        }
    }

    /**
     * Turn a checkout-time auto-renewal opt-in into an active one, using the
     * card just saved on this purchase's PaymentIntent (setup_future_usage was
     * requested in {@see invoiceRequest} when the invoice carries the flag).
     * Razorpay: the purchase order was created as a mandate registration
     * (card or UPI), so the payment carries the token renewals charge.
     *
     * Never lets a failure here fail the purchase itself — auto-renewal is a
     * bonus, not a requirement of a successful purchase.
     * An admin is told: the customer believes their orders renew by themselves.
     */
    private function activateAutoRenewalOptIn(Invoice $invoice, string $gateway, PaymentResult $result): void
    {
        $user = User::find($invoice->user_id);
        if (! $user instanceof User) {
            return;
        }
        // The card paid with was saved for later (setup_future_usage): keep it, and renew these orders with it.
        try {
            $method = resolve(PaymentMethodService::class)->complete($user, $gateway, (string) $result->reference, fromOwnCheckout: true);
        } catch (Throwable $e) {
            $this->optInFailed($invoice, $invoice, 'payment method not saved: '.$e->getMessage());

            return;
        }
        foreach ($invoice->orders()->whereHas('subscription')->get() as $order) {
            $sub = Subscription::where('order_id', $order->id)->firstOrFail();
            try {
                resolve(SubscriptionActions::class)->enableAuto($sub, $method);
            } catch (Throwable $e) {
                $this->optInFailed($invoice, $sub, $e->getMessage());
            }
        }
    }

    private function optInFailed(Invoice $invoice, Invoice|Subscription $subject, string $error): void
    {
        Log::error('Auto-renewal chosen at checkout was not turned on', ['invoice' => $invoice->id, 'error' => $error]);
        resolve(Recorder::class)->record(BillingEventType::NeedsAttention, $subject, ['reason' => 'auto_renewal_not_turned_on',
            'invoice' => $invoice->number, 'error' => mb_substr($error, 0, 200)]);
    }

    /**
     * Whether the gateway captured at least what's due on this invoice right now, in the
     * invoice's currency. Gateways report minor units: Stripe PaymentIntent `amount_received`,
     * Checkout Session `amount_total`, Razorpay order `amount_paid`. Fails closed when the
     * gateway doesn't say — an unverifiable amount is not one to fulfil from.
     */
    private function capturedCovers(PaymentResult $result, Invoice $invoice, string $gateway, float $creditApplied): bool
    {
        $raw = $result->raw;
        $captured = $raw['amount_received'] ?? $raw['amount_paid'] ?? $raw['amount_total'] ?? null;
        $currency = $raw['currency'] ?? null;

        if ($captured === null || $currency === null || strtoupper((string) $currency) !== strtoupper((string) $invoice->currency)) {
            return false;
        }

        return (int) $captured >= Money::toMinor($this->amountDue($invoice, $gateway, $creditApplied), (string) $invoice->currency);
    }

    /**
     * Stripe carries it under `metadata`, Razorpay under `notes` — both were
     * stamped with `invoice_id` at creation time by {@see invoiceRequest}.
     * Fails closed (false) if it's missing entirely, not just on a mismatch —
     * an unverifiable reference is not a safe one to fulfil an invoice from.
     */
    private function referenceBelongsToInvoice(PaymentResult $result, Invoice $invoice): bool
    {
        $metadata = $result->raw['metadata'] ?? $result->raw['notes'] ?? null;
        if (! is_array($metadata) || ! isset($metadata['invoice_id'])) {
            return false;
        }

        return (int) $metadata['invoice_id'] === (int) $invoice->id;
    }

    /** Build the package payment request for an invoice on a given gateway. */
    private function invoiceRequest(Invoice $invoice, string $gateway, float $creditApplied = 0): PaymentRequest
    {
        return new PaymentRequest(
            amount: $this->amountDue($invoice, $gateway, $creditApplied),
            currency: $invoice->currency,
            reference: (string) $invoice->number,
            customer: $this->customer($invoice),
            description: 'Payment for Invoice No - '.$invoice->number,
            metadata: [
                'invoice_id' => (int) $invoice->id,
                'user_id' => (int) $invoice->user_id,
                'credit_applied' => $creditApplied,
            ],
            saveForFutureUse: ($mandateMax = $this->mandateMax($invoice)) !== null,
            mandateMaxMinor: $mandateMax,
        );
    }

    /**
     * For an auto-renewal purchase, the renewal mandate's maximum: from the largest product on the
     * invoice that renews (with its share of tax), as each renews and is charged on its own. Null
     * when auto-renewal was not chosen or nothing on the invoice renews (nothing to save then).
     */
    private function mandateMax(Invoice $invoice): ?int
    {
        if (! ($invoice->metadata['auto_renew_opt_in'] ?? false)) {
            return null;
        }
        $items = $invoice->invoiceItem()->get();
        $plans = \App\Model\Payment\Plan::with('periods')->whereIn('id', $items->pluck('plan_id')->filter())->get()->keyBy('id');
        $largest = (float) $items->filter(fn ($item): bool => $plans->get((int) $item->plan_id)?->renews() === true)->max('subtotal');
        if ($largest <= 0) {
            return null;
        }
        $net = (float) $items->sum('subtotal');
        $withTax = $net > 0 ? $largest * (float) $invoice->grand_total / $net : $largest;

        return \App\Billing\Payments\PaymentMethodService::mandateMaxFor(Money::toMinor($withTax, (string) $invoice->currency), (string) $invoice->currency);
    }

    /** Amount actually payable now: outstanding balance (less any previewed credit) plus the gateway's processing fee. */
    private function amountDue(Invoice $invoice, string $gateway, float $creditApplied = 0): float
    {
        $base = max(0, $this->outstanding($invoice) - $creditApplied);

        // A renewal invoice issued for automatic collection already includes its gateway fee.
        return filled($invoice->processing_fee) && $invoice->billing_reason === 'renewal' ? $base : ProcessingFee::addTo($base, $gateway);
    }

    /**
     * Record the gateway's processing fee on the invoice so its grand_total
     * (and the recorded payment) match what the card was charged. grand_total
     * is stored fee-inclusive, matching the legacy convention. Idempotent and a
     * no-op for fee-less gateways (e.g. a gateway configured with a 0% fee).
     *
     * Fee applies only to the portion actually run through the gateway — any
     * credit payment already recorded against the invoice (see {@see confirm})
     * is excluded, since credit isn't card-processed and carries no fee.
     */
    private function applyProcessingFee(Invoice $invoice, string $gateway): void
    {
        if ($invoice->processing_fee) {
            return; // already applied
        }

        $fee = ProcessingFee::percent($gateway);
        if ($fee <= 0) {
            return;
        }

        $alreadyPaid = $invoice->paidTotal();
        $invoice->processing_fee = ProcessingFee::label($fee);
        $invoice->grand_total = (string) ($alreadyPaid + ProcessingFee::addTo(max(0, (float) $invoice->grand_total - $alreadyPaid), $gateway));
        $invoice->save();
    }

    /**
     * Map the invoice's client onto the package's Customer value object. The client, not the
     * authenticated user: a guest paying through a signed payment link is not logged in (for the
     * logged-in pay page both are the same person).
     */
    private function customer(Invoice $invoice): Customer
    {
        $user = $invoice->user ?? auth()->user();

        return new Customer(
            name: trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: null,
            email: $user->email ?? null,
            phone: trim(($user->mobile_code ?? '').($user->mobile ?? '')) ?: null,
            line1: $user->address ?? null,
            city: $user->town ?? null,
            state: $user->state ?? null,
            postalCode: $user->zip ?? null,
            country: $user->country ?? null,
        );
    }
}
