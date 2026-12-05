# Payments: one design for purchases and auto-renewal (Stripe and Razorpay)

Date: 2026-12-03 · Status: draft for approval (revision 4: purchases added)

## 1. Why

This covers every way money comes in: purchases (cart checkout), invoices paid by hand (renewals,
upgrades/downgrades, agent changes), open "pay" links, credit balance, and auto-renewal. One structure
for all of them, on Stripe and Razorpay, so a fix or a new gateway lands once.

### 1.1 Purchases (one-time payments): what is already right

Keep these; they are the strongest part of today's code (`InvoicePaymentService`):
the amount is always recomputed server-side; a gateway payment is only accepted if its metadata names
this invoice and it captured at least what is due in the right currency; fulfilment is claimed with an
atomic `UPDATE … WHERE status != 'success'` inside a transaction, so the browser confirm and the webhook
racing each other cannot fulfil twice; coupon limits are checked before charging; credit is spent only
when the gateway payment succeeds; cloud provisioning runs after commit; Stripe calls carry
idempotency keys; one fulfilment pipeline (`PostPaymentService::handle`) covers purchase, renewal,
upgrade/downgrade and agent changes.

### 1.2 Purchases: what is wrong

- **A second payment for an already-paid invoice is silently kept.** `confirm()` returns "paid" as soon
  as the invoice has nothing outstanding, without looking at the new payment. A customer who pays twice
  (two tabs, a retry after a slow page) is charged twice and nobody is told.
- **Money taken but not fulfilled is only logged.** When the captured amount is short, the currency is
  wrong or the reference does not match, `confirm()` writes an exception log and returns false. The
  customer was charged, gets an error, and no admin is alerted.
- **No safety net if both the browser confirm and the webhook are missed.** Nothing re-checks a payment
  that was started; an invoice can stay unpaid while the gateway shows it paid.
- **Refunds and disputes are invisible.** No handling of Stripe `charge.refunded`,
  `charge.dispute.created` or Razorpay refund/dispute events; a refund made in a gateway dashboard never
  reaches our records.
- **All webhooks enter through `OpenPaymentService::handleWebhook`**, a service for open "pay" links,
  and are processed inline; a failure returns an error and relies on the gateway to retry (Razorpay can
  disable a failing webhook URL). Purchase events are not de-duplicated at the entry.
- **Open "pay" links mark paid with check-then-update** (`isPaid()` then `markPaid()`), so the webhook and
  the verify call racing each other send duplicate success emails.
- **Stripe card payments hardcode `payment_method_types: ['card']`**, against Stripe's guidance (dynamic
  payment methods from the Dashboard); two Stripe payment paths exist (Checkout Session in
  `createPayment`, PaymentIntent in `createCardPayment`).
- **Payment failures that happen after the page is closed** (async methods) email only the admin.

### 1.3 Auto-renewal: what is wrong

Auto-renewal fails today in ways nobody sees until a customer or the TL asks:

- Stripe orders stuck in "Pending Authorization" forever after expiry, with no failure email
  (live order 59088713; in the imported `saifbilling` data also 23017569 and 81113173).
- The Stripe subscription is only created on renewal day, so the bank asks for 3DS/OTP on that
  day and the customer often misses the email.
- Later charges that need approval or fail are only logged; nobody is told.
- Local expiry dates drift from the gateway's billing dates (30-day plans vs calendar months,
  180-day plans vs 6 months), for both gateways. An order can look expired while the customer is
  paying, which reaches the expiry crons and cloud tenant deletion.
- Fulfilment (extend dates, mark invoice paid, record payment) is not one transaction, so a retried
  webhook can extend dates twice.
- The renewal price is computed in three places (cron, Razorpay enable, webhook reverse-calculation),
  so they can disagree.
- Stripe and Razorpay run on separate paths (`autoRenew_status` vs `rzp_subscription`, cron vs
  webhook vs activation service, `if gateway === …` branches), so fixes land in one gateway only.
- There is no way to change the card or payment method.

## 2. Success: what "working" means

1. **No silent outcomes.** Every auto-renewal is always in one named state (4.2). Every state change
   that needs the customer emails them; every failure is visible to admins.
2. **Approve once.** The customer approves (3DS/OTP/mandate) when they turn auto-renewal on, buy, or
   change payment method; never as a surprise on renewal day. Exceptions the bank forces (Indian cards
   above ₹15,000 under RBI rules) get a clear "approve this payment" email with a link.
3. **A paying customer never expires.** While auto-renewal is live or the gateway is still retrying,
   no expiry email, expiry cron, license expiry or cloud deletion acts on the order.
4. **Every charge is applied exactly once.** Duplicate, late or out-of-order webhooks never double-extend
   or lose a charge, and a bug on our side never loses a gateway event.
5. **Admins can see it.** One list of auto-renewal orders with gateway, state, next charge, last event
   and last failure; the event history per order; a daily health summary.
6. **Every payment is accounted for.** Every payment attempt is recorded; every gateway charge ends
   as fulfilled, refunded, or in an admin "needs review" queue; never only in a log. A customer is
   never charged twice for one invoice without an admin seeing it.
7. **A new gateway is one driver.** Adding a gateway means implementing the gateway contract (4.4) and
   passing its contract tests. No change to app logic.

### Non-goals

- Mid-cycle plan upgrades/downgrades with proration.
- Stripe Tax (we keep calculating tax ourselves; 7.6).
- Laravel Cashier (Stripe-only, one-subscription-per-user model; we copy its patterns instead).
- Redesigning the cart, pricing, coupons or the fulfilment pipeline itself (`PostPaymentService`);
  this design changes how payments reach it, not what it does.
- Partial payments of one invoice across several gateway charges (credit + one gateway payment stays
  the only split).

### Anti-goals (a failure even if the code "works")

- A customer charged and the order not extended, or extended without a charge.
- A customer charged twice for one period.
- A paying customer's cloud tenant deleted or license expired.
- Our app creating renewal charges itself (the rejected Method B).

## 3. Approach (auto-renewal; one-time payments keep today's model, see 4.9)

**Chosen: Method A, the gateway owns the subscription.** For every gateway, a real gateway
subscription is created when auto-renewal is turned on (order page) or opted into (checkout), with its
first charge scheduled for the order's current expiry. The customer approves once, on the page. From
then on the gateway charges, retries, handles 3DS/mandates and emails card-update links; our app never
charges. It reacts to gateway webhooks through one processor, and the gateway's billing period decides
our expiry dates.

Considered and rejected:

- **Method B, our cron charges a saved card/mandate each period.** We would own retries, 3DS, dunning
  and RBI pre-debit notices for every gateway: the class of work that produced today's bugs. Stripe's
  guidance explicitly says not to build manual renewal loops.
- **Cashier for Stripe plus our own code for Razorpay.** Two models again.
- **Today's hybrid** (cron creates the subscription at renewal time, then the gateway charges).

## 4. Structure

### 4.1 Layers

```
 Controllers / jobs / crons / other services
     │ commands                                               ▲ invoices, orders, dates, emails
     ▼                                                        │
 ┌─────────────────────────┐                ┌─────────────────┴───────────────────┐
 │ InvoicePaymentService   │                │ PaymentProcessor   RenewalProcessor │
 │ AutoRenewalManager      │                │ (gateway facts → our DB, one each)  │
 │ (our decisions)         │                └─────────────────▲───────────────────┘
 └──────┬─────────┬────────┘                                  │ PaymentEvents / RenewalEvents
        │         │ uses RenewalQuote (one price)             │
        │         │                          ┌────────────────┴──────────────┐
        │         │                          │ Webhook inbox + Reconciler    │
        │         │                          │ (gateway_events, queued;      │
        │         │                          │  re-checks what we missed)    │
        ▼         ▼                          └────────────────▲──────────────┘
 ┌─────────────────────────────────────────────────────────────┴──────────┐
 │ PaymentService / SubscriptionService                                    │
 │   → PaymentGateway + SubscriptionGateway contracts                      │
 │   app/Plugins/Payment: StripeGateway, RazorpayGateway, … (one driver    │
 │   per gateway; talks to the gateway; knows nothing about orders)        │
 └─────────────────────────────────────────────────────────────────────────┘
```

The two sides are deliberately parallel: **commands** (what we decide) go down through a service into
a driver; **facts** (what the gateway says) come up through one inbox and the reconciler into a
processor. One-time payments and subscriptions share the drivers, the inbox, the reconciler, the
alerts and the admin health summary.

Rules that keep it structured:

- **One-time payments:** `InvoicePaymentService` (start, confirm from the browser, apply credit, admin
  refund) and `PaymentProcessor` (payment succeeded/failed/refunded/disputed from webhooks and the
  reconciler) are the only code that records gateway payments against invoices. Both end in the
  existing claim + `PostPaymentService::handle` pipeline. The browser confirm and the processor call
  the same `applyPayment()` so there is one code path for "this gateway charge succeeded".
- **Only two app classes change renewal state:** `AutoRenewalManager` (things we decide: enable,
  confirm, disable, change payment method, change plan, reprice) and `RenewalProcessor` (things the
  gateway tells us: activated, renewed, needs action, failed, cancelled). Controllers, jobs, crons,
  `PostPaymentService`, `TenantController`, `SoftDeleteController`, `CancelGatewaySubscriptionsJob`
  call the Manager; nothing else writes `auto_renewals` or renewal dates.
- **No gateway names in app logic.** Behaviour differences come from the gateway's declared
  capabilities (4.4), never `if ($gateway === 'razorpay')`.
- **Gateway code stays in `app/Plugins/Payment`**, app-agnostic, as today.
- `AutoRenewalActivationService` evolves into `AutoRenewalManager`; `SubscriptionWebhookService` and the
  renewal half of `SubscriptionController` are replaced by `RenewalProcessor` and the reconciler (6).

### 4.2 State machine

One status enum, `AutoRenewalStatus`, with an explicit allowed-transitions table in code. An event
that would cause a transition not in the table is recorded, not applied, and alerts an admin.

| State | Means | Product usable? |
| --- | --- | --- |
| `setting_up` | Gateway subscription created; waiting for the customer's one-time approval | yes, until current expiry |
| `active` | Approved; the gateway charges on `current_period_end` | yes |
| `action_required` | A renewal charge needs the customer to approve (3DS / auth link) | yes, within grace |
| `past_due` | A renewal charge failed; the gateway is retrying | yes, within grace |
| `cancelled` | Terminal; will not charge again | until current expiry |

| From → To | Caused by |
| --- | --- |
| (none) → `setting_up` | Manager: enable / opt-in / payment-method change / plan change |
| (none) → `active` | Manager: enable where the gateway needs no customer step |
| `setting_up` → `active` | event `activated` |
| `active`/`action_required`/`past_due` → `active` | event `renewed` |
| `setting_up` → `active` | event `renewed` (out-of-order delivery) |
| `active`/`past_due` → `action_required` | event `action_required` |
| `active`/`action_required` → `past_due` | event `payment_failed` |
| any but `cancelled` → `cancelled` | event `cancelled`; Manager: disable / replace; reconciler: setup expired, gave up |

A `renewed` event on a `cancelled` row is still fulfilled (money was taken) but the row stays
`cancelled` and an admin is alerted: a gateway subscription we thought was gone is still charging.

### 4.3 Data

**`auto_renewals`**: evolved from today's table (`order_id`, `user_id`, `payment_method`,
`customer_id`, `payment_intent_id`, `invoice_number`). **One row per gateway subscription; at most one
non-cancelled row per order**, enforced by a unique index on a generated column `live_order_id`
(= `order_id` when `status <> 'cancelled'`, else NULL). Cancelled rows stay as history so late
webhooks from an old subscription still find their row. Today's unique key `(order_id,
payment_method)` is dropped.

| Column | Meaning |
| --- | --- |
| `order_id`, `user_id` | owner |
| `gateway` | driver name (rename of `payment_method`) |
| `status` | 4.2 |
| `gateway_customer_id`, `gateway_subscription_id` | gateway ids (`gateway_subscription_id` replaces `subscriptions.subscribe_id`) |
| `gateway_price_ref` | Stripe price id / Razorpay plan id billed |
| `quote` (JSON) | the `RenewalQuote` this subscription was created/repriced with: net price, tax rate + amount, fee, total, currency, interval (4.5) |
| `current_period_end` | the gateway's next charge date |
| `action_url` | link the customer must open, when one is pending |
| `payment_method_label` | e.g. "Visa •••• 4242", "UPI", for the order page |
| `status_reason`, `last_event_at` | why it is in this state; when we last heard from the gateway |
| `cancelled_at`, `cancel_reason` | `customer`, `admin`, `gateway_gave_up`, `setup_expired`, `gateway_disabled`, `price_zero`, `replaced`, `order_closed` |
| `replaces_id` | the row this one replaced (payment-method, gateway or plan change) |
| `lock_version` | not needed if every writer uses `lockForUpdate()`; listed so the builder decides explicitly |

**`auto_renewal_events`**: append-only history and idempotency: `auto_renewal_id`, `type`,
`charge_key`, `amount_minor`, `currency`, `period_end`, `reason`, `source` (`webhook`, `reconciler`,
`manager`), `created_at`; unique on `(gateway, charge_key)`.

**`gateway_events`** (exists, today `gateway` + `event_id` only) becomes the webhook inbox (4.6): add
`payload` (JSON), `received_at`, `processed_at`, `attempts`, `last_error`.

**`payments`**: add nullable `gateway_reference` (the gateway charge id).

**`subscriptions`**: `is_subscribed` stays as a derived mirror ("has a live auto-renewal"), written
only by Manager/Processor, because the expiry crons filter on it. `autoRenew_status`,
`rzp_subscription`, `subscribe_id` are dropped in the last phase.

### 4.4 Gateway contract (extend what exists)

`App\Services\Payment\SubscriptionService` stays the entry point and
`App\Plugins\Payment\Contracts\SubscriptionGateway` stays the contract `StripeGateway` and
`RazorpayGateway` implement. Changes:

| Today | Change |
| --- | --- |
| none | `capabilities(): SubscriptionCapabilities`: `intervals` it can bill (e.g. Stripe up to 3 years, Razorpay to confirm), `maxFirstChargeDelayDays` (Stripe ~730), `minFirstChargeDelayMinutes` (Razorpay 15), `inPlacePaymentMethodChange` (Stripe yes, Razorpay no), `needsApprovalOnCreate`. The Manager reads these; no gateway names in app logic. |
| `createSubscription(SubscriptionRequest)` | Request gains `firstChargeAt`, `customerReference`, `paymentMethodReference` (nullable), `priceKey` (drivers reuse one Stripe Price / Razorpay Plan per key instead of creating one per call), `metadata` (`order_id`, `auto_renewal_id`). Result gains `approval` (what the browser needs for the one-time approval, or null) and `currentPeriodEnd`. |
| `getSubscriptionStatus()` → string | Replaced by `fetchSubscription()` → result with normalized `status`, `currentPeriodEnd`, latest charge (id, amount, currency, period end). Used by the reconciler. |
| `cancelSubscription()` | Keep. Must be idempotent (cancelling an already-cancelled one is success). |
| `updateSubscriptionPrice()` | Keep. From next period, no proration. |
| none | `parseWebhook(array $verifiedEvent): list<PaymentEvent\|RenewalEvent>` (on the base `PaymentGateway` contract, since it covers one-time payments too): all event-shape knowledge lives here (e.g. Stripe's `invoice.parent.subscription_details.subscription`). |
| none | `startPaymentMethodChange()` / `completePaymentMethodChange()`, only when `inPlacePaymentMethodChange`. |

Pin the Stripe API version explicitly in `StripeGateway::client()` and set the Stripe webhook endpoint
to the same version, so upgrades are deliberate (today the SDK is on `2026-07-29.dahlia` while the
endpoint is on an older version; the code only works by accident of that mismatch).

### 4.5 One price: `RenewalQuote`

`RenewalQuote::for(Order, Plan, User, gateway)` returns net plan price in the customer's currency, tax
rate and amount, processing fee, total, currency and interval. It is the only place renewal money is
computed (replacing `processSubscriptionRenewal`'s cost, `razorpayRecurringUnitCost` and the webhook's
gross→net reverse calculation).

- Used at create, at reprice, and for the order page ("next charge ₹X on date").
- Stored on the row (`quote`). On `renewed`, the invoice is built from the stored quote, not
  reverse-computed. If the gateway's amount differs from `quote.total`, the invoice still shows the
  amount actually charged and an admin is alerted.
- Reprice = compute a new quote, compare totals, call `updateSubscriptionPrice` only if different.

### 4.6 Webhook inbox (all payment webhooks)

Today every webhook enters through `OpenPaymentService::handleWebhook`, is processed inline and returns
an error on failure, relying on the gateway to retry. Gateways retry for a limited time, and Razorpay
can disable a webhook URL that keeps failing, so a bug on our side can lose events for good. Instead:

1. One `PaymentWebhookController` per gateway route (the existing `/pay/webhook/stripe` and
   `/pay/webhook/razorpay` URLs stay) verifies the signature (as today), inserts into `gateway_events`
   (unique `(gateway, event_id)`; Razorpay uses its `x-razorpay-event-id` header) with the payload, and
   returns 200 at once.
2. A queued job asks the driver to parse it (`parseWebhook`) into normalized events and routes each to
   its processor: `PaymentEvent` → `PaymentProcessor`, `RenewalEvent` → `RenewalProcessor`, open-pay
   events → `OpenPaymentService`. On failure it records `attempts`/`last_error` and retries with backoff.
3. `php artisan payments:replay {id?}` re-runs failed or chosen events after a fix.

`WebhookDispatcher` and the webhook part of `OpenPaymentService` are replaced by this.

### 4.7 Normalized renewal events

`RenewalEvent { type, gatewaySubscriptionId, chargeKey, amountMinor, currency, periodEnd, actionUrl,
paymentMethodLabel, reason, occurredAt }`

| type | Stripe | Razorpay |
| --- | --- | --- |
| `activated` | `setup_intent.succeeded` for the subscription's pending setup intent; `customer.subscription.updated` → `trialing`/`active` with a default payment method | `subscription.authenticated`, `subscription.activated` |
| `renewed` | `invoice.paid`, `billing_reason=subscription_cycle` (includes the first charge after the trial) | `subscription.charged` |
| `action_required` | `invoice.payment_action_required` (`hosted_invoice_url`) | none known (7.3) |
| `payment_failed` | `invoice.payment_failed`; `customer.subscription.updated` → `past_due` | `subscription.pending`, `subscription.halted` |
| `cancelled` | `customer.subscription.deleted`; `customer.subscription.updated` → `unpaid`/`canceled` | `subscription.cancelled`, `subscription.completed` |

`chargeKey`: the gateway invoice id (Stripe) or payment id (Razorpay) for money events; the gateway
event id for the rest.

### 4.8 `RenewalProcessor::apply(RenewalEvent)`

In one DB transaction:

1. Find the row by `(gateway, gateway_subscription_id)`, `lockForUpdate()`. None → admin alert, done.
2. Insert into `auto_renewal_events`; duplicate `(gateway, charge_key)` → already applied, done.
3. Check the transition table (4.2); not allowed → record + alert, done.
4. Apply. For `renewed`: create the renewal invoice from the stored quote, mark it paid, record the
   payment with `gateway_reference`, set dates (5). For the others: status, `action_url`,
   `status_reason`, `payment_method_label`.
5. Commit. Emails (already queued after commit by `PhpMailController::sendEmail`) and license sync
   run after commit.

### 4.9 One-time payments

**`payment_attempts`** (new): one row each time a gateway payment is started for an invoice or an open
"pay" order: `payable_type`/`payable_id` (invoice or open-pay order), `user_id`, `gateway`,
`gateway_reference` (PaymentIntent / Checkout Session / Razorpay order id), `amount_minor`, `currency`,
`credit_applied`, `status` (`started`, `succeeded`, `failed`, `abandoned`, `needs_review`, `refunded`),
`status_reason`, `gateway_charge_id`, timestamps. It is what the reconciler re-checks, what admins see,
and what links a gateway charge to an invoice even when metadata is missing.

**Normalized `PaymentEvent`** `{ type, gatewayReference, chargeId, amountMinor, currency, metadata,
reason }`:

| type | Stripe | Razorpay |
| --- | --- | --- |
| `succeeded` | `payment_intent.succeeded`, `checkout.session.completed` (paid), `checkout.session.async_payment_succeeded` | `payment.captured`, `order.paid` |
| `failed` | `payment_intent.payment_failed`, `checkout.session.async_payment_failed` | `payment.failed` |
| `refunded` | `charge.refunded` (full or partial) | `refund.processed` |
| `disputed` | `charge.dispute.created` / `closed` | `payment.dispute.created` / `won` / `lost` |

**`PaymentProcessor` / `InvoicePaymentService::applyPayment()`**, in one transaction with the invoice
locked:

1. Find the attempt by `gateway_reference` (fallback: metadata `invoice_id`), lock it. Already
   `succeeded`/`needs_review` with this charge → done (idempotent).
2. Existing checks, unchanged: reference belongs to the invoice; captured amount covers what is due in
   the invoice's currency (credit re-clamped).
3. Invoice **already paid by a different charge** → attempt `needs_review` (reason `duplicate_payment`).
   Checks fail → `needs_review` (reason `amount_short` / `currency_mismatch` / `reference_mismatch`).
   In every `needs_review` case: admin alert email, customer email "we have received your payment and
   are checking it", and the invoice is not fulfilled. Admin resolves from the queue with one click:
   **fulfil** (runs the normal pipeline), **refund** (`PaymentService::refund`, attempt `refunded`), or
   **move to credit balance**.
4. Otherwise: attempt `succeeded`, the existing atomic claim, credit spent, processing fee recorded,
   `PostPaymentService::handle`, auto-renew opt-in (7.2).

`refunded`: record the refund against the payment (amount, gateway refund id), invoice status
re-derived, admin alert; a full refund of a purchase does not undo provisioning automatically (admin
decides). `disputed`: admin alert with the order, no automatic action.

**Open "pay" links** use the same attempt table and claim (`UPDATE … WHERE payment_status !=
'completed'`), so racing confirmations send one email.

**Stripe payment method types.** Remove `payment_method_types: ['card']`; use Dashboard-managed dynamic
payment methods (`automatic_payment_methods`). When the payment must save a method for auto-renewal,
Stripe only offers reusable methods. One Stripe path for invoice payments (the PaymentIntent +
Payment Element flow the SPA already uses); the Checkout Session path stays only where open "pay" links
need a hosted page.

**Async failures** (customer already left the page): customer email with a "pay again" link, plus
the admin alert that exists today.

## 5. Dates

On `renewed`, each of `ends_at`, `update_ends_at`, `support_ends_at` that the product's permissions
say should move (today's `SubscriptionRenewalService::extendDates` permission logic is kept) is set to
the gateway's period end for that charge; never "old date + `plan->days`".
`auto_renewals.current_period_end` gets the same value.

**Grace.** An order with a live (`active`, `action_required`, `past_due`) auto-renewal is not
expired until `current_period_end + grace_days`. Grace is longer than the gateways' retry windows so
they always give up first: Stripe Smart Retries set to 1 week (8), Razorpay T+1/T+2/T+3; default
`grace_days = 8`, a setting with that minimum. One shared query scope (e.g.
`Subscription::scopeExpiredForAccess()`) is used by every expiry consumer: reminder crons
(`BaseCronController::get*ExpiryInfo`, `CronController`), cloud tenant suspension/deletion, anything
comparing `ends_at`/`update_ends_at` with now (the builder greps for all of them).

**License server.** `SubscriptionRenewalService::syncLicenseServer` writes the dates self-hosted
installs enforce. While the auto-renewal is live it writes `current_period_end + grace_days`; on cancel
it writes the real `current_period_end`. Customer-facing dates stay `current_period_end`.

**Intervals.** `plan->days` maps to a billing interval: 28–31 → 1 month, 89–92 → 3 months, 180–184 →
6 months, 365–366 → 1 year, 730–732 → 2 years, 1095–1097 → 3 years. A plan can auto-renew on a
gateway only if that interval is in the gateway's `capabilities().intervals`; otherwise the order
page does not offer it and says why. One function, `AutoRenewalManager::eligibility(Order, gateway)`,
decides this and is used by the page, the policy (`OrderPolicy::enableAutoRenew`) and the Manager.

**Near or after expiry.** First charge must be in the future (and at least the gateway's
`minFirstChargeDelayMinutes`). Enabling is refused within 2 days of expiry or after it; the page
offers "Renew now" with "turn on auto-renewal" ticked (the checkout opt-in path).

## 6. Reconciler (all payments; replaces `renewal:cron`)

Hourly, `withoutOverlapping()->onOneServer()`. It never charges and never creates subscriptions,
except the deferred creation for long plans (section 11, decision 2).

- Live rows with `last_event_at` older than a day, or `current_period_end` passed by a few hours:
  `fetchSubscription()`; turn what the gateway shows into `RenewalEvent`s (`source=reconciler`) for
  the same processor. The unique `charge_key` makes a later webhook for the same charge a no-op.
- `setting_up` older than the approval window (our setting, default 7 days; Razorpay's `expire_by`
  is set to match) → cancel at gateway, `cancelled` (`setup_expired`), email.
- `action_required`/`past_due` past grace → cancel at gateway, `cancelled` (`gateway_gave_up`),
  emails. Normally the gateway's own cancel comes first.
- **Payment attempts** `started` more than 30 minutes ago: ask the gateway for the payment's status;
  succeeded → feed a `PaymentEvent` (`source=reconciler`) to the processor; failed → `failed`; older
  than the gateway's expiry (Stripe PaymentIntent left unconfirmed, Razorpay order unpaid after 24h)
  → `abandoned`.
- Inbox events failing for more than an hour → admin alert.
- Anything it cannot classify → admin alert; it never guesses.
- Once a day: health summary email to admins: auto-renewals per state, stuck rows, amount mismatches;
  payments in `needs_review`, refunds and disputes since yesterday, attempts recovered by the
  reconciler (each one is a missed webhook worth investigating); failed inbox events.

## 7. Flows

### 7.1 Turn on (order page)

1. `eligibility()` must pass.
2. Manager computes a `RenewalQuote`, calls `createSubscription` with `firstChargeAt` = order expiry,
   creates the row (`setting_up`, or `active` if no approval is needed), returns `approval` to the
   browser.
   - Stripe: subscription with `trial_end` = expiry, `payment_behavior=default_incomplete`,
     `payment_settings.save_default_payment_method=on_subscription`; the browser confirms the
     `pending_setup_intent` with Stripe.js (3DS/mandate once). Replaces today's verification charge +
     refund in `AutoRenewalController::stripeSession/stripeConfirm`.
   - Razorpay: as today (`start_at` = expiry, Checkout popup authorizes).
3. The confirm endpoint asks the Manager to `fetchSubscription()` and apply, so the page shows the
   result without waiting for the webhook. The webhook later is a no-op.

### 7.2 Opt in at checkout

After the purchase is fulfilled, the Manager does 7.1 step 2 with `firstChargeAt` = the new expiry.
Stripe reuses the card saved by the purchase (`setup_future_usage=off_session`), usually needing no
customer step. Razorpay sends the authorization link (as today). If approval is needed, the row is
`setting_up` and the customer is emailed a link to finish.

### 7.3 Renewal, failure, approval

All gateway-driven, handled by the processor (4.8). Notes:

- Razorpay `halted` is `payment_failed` (not cancelled): Razorpay can still recover when the customer
  updates the card through its own email. The reconciler cancels after grace.
- Razorpay re-approval: no event is known that means "approve this charge". Confirm in test mode;
  until then Razorpay never enters `action_required`.
- Indian cards above ₹15,000 on Stripe reach `action_required` every period; that is expected.

### 7.4 Change payment method / switch gateway

A "Change payment method" button, shown while live; the failure and approval emails link to it. Rule:
**the new method is approved before anything old is cancelled, and the next charge date never moves.**

- Gateway with `inPlacePaymentMethodChange` (Stripe): `startPaymentMethodChange` (a SetupIntent),
  browser confirms (3DS once), `completePaymentMethodChange` sets it as the subscription default. Same
  row. If `past_due`/`action_required`, the driver asks the gateway to retry the open invoice now.
- Otherwise (Razorpay), and for switching gateway: a new row via 7.1 with `firstChargeAt` =
  `current_period_end` (or the earliest allowed if past due), `replaces_id` = old row. When the new
  row becomes `active`, the Manager cancels the old one (`replaced`). If the customer abandons, the new
  row expires via the reconciler; the old one is untouched.

### 7.5 Other commands (all through the Manager)

- **Turn off (customer/admin):** cancel at gateway, `cancelled`.
- **Plan change:** replace flow (section 11, decision 1).
- **Price or tax change:** reprice every live row of the affected plan/region (4.5).
- **Zero price:** `eligibility()` refuses; a live row is cancelled (`price_zero`).
- **Gateway auto-renewal switched off globally:** `CancelGatewaySubscriptionsJob` → Manager,
  `gateway_disabled`, emails.
- **Order/tenant deleted, user soft-deleted:** Manager, `order_closed`.
- **Manual renewal while live:** hidden on the order page; refused for admins until they turn
  auto-renewal off, so the gateway never charges for a period already paid by hand.

### 7.6 Tax

We keep computing tax ourselves inside `RenewalQuote`; it is part of the gateway price. A tax-rate
change triggers a reprice of the affected rows. Stripe Tax is a non-goal.

## 8. Emails, admin, gateway settings

| Transition | To | Content |
| --- | --- | --- |
| `setting_up` needing a customer step (checkout, plan change) | customer | "Finish turning on auto-renewal" + link |
| → `active` (first time) | customer | "Auto-renewal is on; next charge {date} {amount} with {method}" |
| `renewed` | customer + admin | existing payment-success mails |
| → `action_required` | customer | "Your bank needs you to approve this payment" + link; deadline = end of grace |
| → `past_due` | customer + admin | "Payment failed, we'll retry; change payment method" + link |
| → `cancelled` | customer + admin | reason, what happens at expiry, how to turn it on again |

| payment `needs_review` | customer + admin | customer: "payment received, we're checking it"; admin: reason + fulfil/refund/credit links |
| async payment `failed` | customer + admin | customer: "payment didn't go through" + pay-again link |
| `refunded`, `disputed` | admin | amount, order, gateway link |

Same templates for every gateway. The existing `stripe_subscription_authentication` wording is
replaced by the `action_required` template.

Admin: a "Payments needing review" queue (attempt, invoice, customer, amount, reason, actions) and a
payment-attempts list per invoice on the invoice page; an "Auto-renewals" list (order, customer, gateway, state, next charge, amount, method, last
event, last failure; filter by state) and, on the order page, the same plus the event history.

**Stripe Dashboard (no code, do now):** Smart Retries for 1 week; after retries → cancel the
subscription; customer emails for failed payments and for payments needing 3DS; webhook events
`invoice.paid`, `invoice.payment_failed`, `invoice.payment_action_required`,
`customer.subscription.created`, `customer.subscription.updated`, `customer.subscription.deleted`,
`setup_intent.succeeded`, `payment_intent.succeeded`, `payment_intent.payment_failed`,
`checkout.session.completed`, `checkout.session.async_payment_succeeded`,
`checkout.session.async_payment_failed`, `charge.refunded`, `charge.dispute.created`,
`charge.dispute.closed`; endpoint API version pinned to the SDK's (4.4). Payment methods managed in the
Dashboard.
**Razorpay Dashboard:** webhook events `subscription.authenticated`, `subscription.activated`,
`subscription.charged`, `subscription.pending`, `subscription.halted`, `subscription.cancelled`,
`subscription.completed`, `payment.captured`, `payment.failed`, `order.paid`, `refund.processed`,
`payment.dispute.created`, `payment.dispute.won`, `payment.dispute.lost`.

## 9. Rollout

A setting per gateway, `auto_renewal_engine` = `legacy` | `v2`, decides which code path runs for that
gateway. No dual writes into old code.

1. **Hotfix (old code, now):** stuck `autoRenew_status=2` past expiry → failure email + reset;
   Stripe Dashboard settings.
2. **Payments foundation:** webhook inbox replacing `WebhookDispatcher` (both purchase and subscription
   events), `payment_attempts`, `PaymentProcessor` + `needs_review` queue, duplicate-payment detection,
   reconciler for attempts, refund/dispute events, open-pay atomic claim, health summary. Ships on its
   own; does not depend on the auto-renewal work. Stripe dynamic payment methods behind a setting so it
   can be switched back.
3. **Auto-renewal foundation (both gateways still `legacy`):** tables, state machine, `RenewalQuote`, inbox,
   processor, reconciler (report-only mode), grace scope wired into every expiry consumer, admin list.
   A sync command fills `auto_renewals` hourly from the old columns so the grace scope and admin list
   have data; in this phase the processor records events only (no invoices, payments or dates).
4. **Stripe auto-renewal → `v2`:** driver changes (4.4), order-page and checkout changes, migration command for
   Stripe rows, reconciler live for Stripe.
5. **Razorpay auto-renewal → `v2`:** same for Razorpay.
6. **Cleanup:** drop old columns and the legacy paths.

Each auto-renewal step is reversible by switching the engine back until step 6.

**Migration command** (`--dry-run` default; counts from `saifbilling`, live will differ):

| Today | Count | Action |
| --- | --- | --- |
| Stripe `autoRenew_status=3` | 16 | Row `active`; `fetchSubscription()`; align dates to `current_period_end` (report every date that moves) |
| Stripe `autoRenew_status=1` (card saved, no sub) | 62 | Create the subscription off-session with `firstChargeAt` = expiry; `active`, or `setting_up` + email |
| Stripe `autoRenew_status=2` (stuck) | 2 | Cancel stale sub; `cancelled` (`setup_expired`); email |
| Razorpay `rzp_subscription=3` | – | Row `active`; `fetchSubscription()` dates |
| Razorpay `rzp_subscription=2` | 4 | Row `setting_up` |
| Razorpay `rzp_subscription=1` | 2 | Create now, as `createRazorpaySubscriptionNow` does |
| Orders with rows for both gateways | 1 | Keep both; older one `cancelled` (`replaced`) |
| Expired with a live gateway sub (e.g. 21252231), plans not eligible | – | Report only; admin decides |

## 10. Testing

- **Contract tests** every `SubscriptionGateway` driver must pass (create with future first charge,
  fetch, cancel twice, reprice, parse each event type from recorded fixtures), plus a
  `FakeSubscriptionGateway` used by all app tests.
- **Processor:** every allowed and refused transition; duplicate event; `renewed` before `activated`;
  `renewed` on `cancelled`; failure mid-transaction rolls back.
- **Manager:** eligibility (intervals, near expiry, zero price); payment-method change keeps the date;
  replace cancels the old only after the new is active.
- **Payments:** pay twice for one invoice → second goes to `needs_review`, not fulfilled, admin
  alerted; short amount / wrong currency / foreign reference → `needs_review`; browser confirm and
  webhook racing → one fulfilment; browser confirm and webhook both lost → reconciler fulfils; refund
  in the Stripe/Razorpay dashboard → recorded; open-pay link confirmed twice → one email; async
  payment method failing after the page closed → customer email.
- **Grace scope:** an order 1 day past `current_period_end` in `past_due` gets no expiry mail, license
  expiry or tenant deletion.
- **Stripe test mode with test clocks** through trial end and several renewals; 3DS-on-setup,
  3DS-every-charge and decline cards; an Indian test card above and below ₹15,000.
- **Razorpay test mode:** authorize, charge, pending, halted → recovery, cancel from dashboard,
  re-approval behaviour (7.3).
- Migration dry-run on a copy of production data.

## 11. Product decisions (decided 2026-12-03)

1. **Plan change while auto-renewal is on: replace automatically.** Today
   `PostPaymentService::moveAutoRenewalToNewOrder` moves the gateway subscription to the new order;
   that is replaced by the Manager's replace flow (7.4 rule): a new row for the new order with
   `firstChargeAt` = the new order's expiry and a new `RenewalQuote`; the old row is cancelled
   (`replaced`) only once the new one is `active`. Stripe needs no customer step (saved card); Razorpay
   needs a new authorization (`setting_up` + email). If the new plan is not eligible (5), the old row is
   cancelled and the customer is emailed why.
2. **Multi-year plans: eligible up to 3 years.** 2- and 3-year plans can auto-renew where the gateway's
   `capabilities().intervals` allows it. When the first charge is more than the gateway's
   `maxFirstChargeDelayDays` away, the Manager saves the payment method now (row `active`, no gateway
   subscription yet, `gateway_subscription_id` null) and the reconciler creates the subscription
   off-session once the first charge comes inside that limit; if the gateway then needs a customer
   step, the row goes to `action_required` with the link. Plans longer than 3 years are not eligible;
   the existing 7-year order with auto-renewal on is turned off by the migration with an email.

## 12. Decided vs left to the builder

Decided: one inbox, one reconciler and one set of drivers for all payments; `payment_attempts` with a
`needs_review` queue so no charge ends only in a log; duplicate payments are held for admin, not
auto-refunded; Stripe dynamic payment methods; Method A for auto-renewal; Manager + Processor as the only state writers; the state machine and its
transition table; one row per gateway subscription, one live per order; extend
`SubscriptionService`/`SubscriptionGateway` with capabilities and webhook parsing; `RenewalQuote` as
the only price; webhook inbox in `gateway_events`; gateway period end decides dates; grace 8 days with
license server and expiry consumers following it; intervals via gateway capabilities; payment-method
change approves the new before cancelling the old; per-gateway engine switch for rollout; Stripe API
version pinned; plan change replaces automatically; plans up to 3 years eligible.

Left to the builder: class/file names and namespaces; column types and indexes; event payload
trimming; Stripe.js and Razorpay popup UI details; email copy; reconciler and inbox retry timings;
admin list layout.
