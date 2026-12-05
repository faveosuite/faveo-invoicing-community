# Payments Phase 1–2 (Hotfix + Payments Foundation) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Stop stuck Stripe auto-renewals now, then put every incoming payment on one accountable path: a webhook inbox that never loses an event, a record of every payment attempt, a "needs review" queue instead of log-only failures, duplicate-payment detection, refund/dispute recording, a reconciler for missed webhooks, and a daily health email.

**Architecture:** Webhooks are verified, stored in `gateway_events` and processed by a queued job. Each gateway driver (`app/Plugins/Payment/Gateways`) turns a verified webhook into normalized `PaymentEvent`s; `PaymentProcessor` applies them through `InvoicePaymentService::applyPayment()`, the single "this gateway charge succeeded" path also used by the browser confirm. Subscription webhook events keep going to the legacy `SubscriptionWebhookService` until the auto-renewal phases.

**Tech Stack:** Laravel 12, PHP 8.4, MySQL, PHPUnit 13 + Mockery, stripe-php v21, Razorpay SDK, Vue 3 admin SPA (`resources/assets/js`), yarn 4.

**Spec:** `docs/superpowers/specs/2026-12-03-payments-design.md` (sections 1.2, 4.6, 4.9, 6, 8, 9 phases 1–2, 10). Later phases (auto-renewal foundation, Stripe v2, Razorpay v2, cleanup) get their own plans once this lands.

## Global Constraints

- Run tests with `php artisan test --filter=<Name>` (uses `.env.testing`, DB `billing_testing_db`); tests use `DatabaseTransactions` and Mockery like `tests/Unit/Backend/Services/Payment/InvoicePaymentServiceTest.php`.
- Dependencies: yarn 4 (not npm); `vendor/` and `public/build` are committed; no new composer or npm packages.
- Commit messages: no Claude/AI attribution lines.
- Keep everything `InvoicePaymentService::confirm()` already guarantees: server-side amount, `referenceBelongsToInvoice`, `capturedCovers`, the atomic `UPDATE … WHERE status != 'success'` claim inside a transaction, coupon check, credit spent only on success.
- Gateway code in `app/Plugins/Payment` stays app-agnostic: no `Invoice`, `Order` or `User` imports there.
- `needs_review` reasons, exact strings: `duplicate_payment`, `amount_short`, `currency_mismatch`, `reference_mismatch`.
- `payment_attempts.status` values, exact strings: `started`, `succeeded`, `failed`, `abandoned`, `needs_review`, `refunded`.
- Reconciler: attempts `started` more than 30 minutes ago are re-checked; Razorpay orders unpaid after 24h and Stripe PaymentIntents unconfirmed after 24h become `abandoned`.
- Email sending always goes through `PhpMailController::sendEmail` (queued after commit) and respects `emailSendingStatus()`.

## Review Focus

1. **Customer re-clicks "confirm" after the webhook already paid the invoice** → must return success, not open a `needs_review` duplicate (same charge, already recorded). Test in Task 5.
2. **Webhook for an event whose processing throws** → stays in the inbox with `attempts`/`last_error`, is retried, and `payments:replay` finishes it; the gateway still gets 200. Test in Task 2.
3. **Stripe sends both `payment_intent.succeeded` and `checkout.session.completed` for one payment** → one attempt `succeeded`, one payment row. Test in Task 6.
4. **Credit balance covers part of the invoice and the gateway pays the rest** → not flagged as `amount_short`. Test in Task 5.
5. **Invoice paid by credit only (no gateway)** → no attempt row required, fulfilment unchanged, no review. Test in Task 5.

---

### Task 1: Hotfix: expired "Pending Authorization" Stripe renewals end as failed

**Files:**
- Modify: `app/Http/Controllers/Subscription/SubscriptionController.php` (`autoRenewal()`, `checkSubscriptionStatus()` `incomplete_expired` branch; new method)
- Test: `tests/Unit/Backend/Http/Controllers/Subscription/SubscriptionControllerTest.php`

**Interfaces:**
- Produces: `SubscriptionController::failExpiredPendingAuthorizations(): int` (number of subscriptions failed).

- [ ] **Step 1: Write the failing tests**

```php
public function test_expired_pending_authorization_is_failed_and_customer_emailed(): void
{
    // Subscription autoRenew_status='2', subscribe_id='sub_x', update_ends_at = now()->subDay(), is_deleted=0
    // SubscriptionService mocked: cancelSubscription('Stripe','sub_x') once
    // ConcretePostSubscriptionHandleController spied: sendFailedPayment once with
    //   exceptionMessage 'Payment was not approved before the expiry date'
    $this->assertSame(1, $controller->failExpiredPendingAuthorizations());
}

public function test_pending_authorization_not_yet_expired_is_left_alone(): void
{
    // update_ends_at = now()->addDay() → returns 0, no cancel, no mail
}

public function test_incomplete_expired_after_expiry_fails_instead_of_resetting(): void
{
    // checkSubscriptionStatus with gateway status 'incomplete_expired' and update_ends_at in the past
    // → sendFailedPayment called; autoRenew_status is NOT reset to '1'
}
```

- [ ] **Step 2: Run to verify they fail**

Run: `php artisan test --filter=SubscriptionControllerTest`
Expected: FAIL (`failExpiredPendingAuthorizations` undefined; reset still happens)

- [ ] **Step 3: Implement**

`failExpiredPendingAuthorizations()`: rows with `autoRenew_status = '2'`, `is_deleted = 0`, and every non-null expiry among `update_ends_at`/`ends_at`/`support_ends_at` before `now()->startOfDay()`. For each: try `SubscriptionService::cancelSubscription('Stripe', subscribe_id)` (log and continue on error), then `$this->PostSubscriptionHandle->sendFailedPayment(...)` with message `'Payment was not approved before the expiry date'`, `payment: 'stripe'` (it disables auto-renewal and emails customer + admin). Call it from `autoRenewal()` before the existing loops. In `checkSubscriptionStatus()`, `incomplete_expired` resets to `'1'` only while the expiry is still in the future; otherwise it goes through the same failure call.

- [ ] **Step 4: Run to verify they pass**

Run: `php artisan test --filter=SubscriptionControllerTest`
Expected: PASS (all, including existing tests)

- [ ] **Step 5: Manual, no code: Stripe Dashboard checklist (record done-by and date in the PR description)**

Billing → Revenue recovery: Smart Retries on, retry for 1 week, after all retries → cancel subscription; Customer emails: failed payments and "payments that require 3D Secure" on.

- [ ] **Step 6: Commit**

```bash
git add app/Http/Controllers/Subscription/SubscriptionController.php tests/Unit/Backend/Http/Controllers/Subscription/SubscriptionControllerTest.php
git commit -m "Fail expired Stripe renewals stuck in Pending Authorization"
```

---

### Task 2: Webhook inbox in front of today's dispatcher

**Files:**
- Create: `database/migrations/2026_12_03_000001_add_inbox_columns_to_gateway_events_table.php`
- Create: `app/Services/Payment/WebhookInbox.php`
- Create: `app/Jobs/ProcessGatewayEvent.php`
- Create: `app/Console/Commands/ReplayGatewayEvents.php`
- Modify: `app/Model/Payment/GatewayEvent.php` (fillable, casts)
- Modify: `app/Http/Controllers/Front/PaymentController.php` (`stripeWebhook`, `razorpayWebhook`)
- Modify: `app/Services/Payment/SubscriptionWebhookService.php` (`handleStripeEvent`: drop `claimEvent`/`releasingClaimOnFailure` for Stripe; the inbox now de-duplicates by the same Stripe event id, and `releasingClaimOnFailure` would delete the inbox row)
- Modify: `app/Console/Kernel.php` (register command)
- Test: `tests/Unit/Backend/Services/Payment/WebhookInboxTest.php`, `tests/Unit/Backend/Http/Controllers/Front/PaymentControllerTest.php`

**Interfaces:**
- Produces:
  - `gateway_events` columns: `payload` JSON nullable, `received_at` timestamp nullable, `processed_at` timestamp nullable, `attempts` unsigned int default 0, `last_error` text nullable. Existing unique `(gateway, event_id)` kept.
  - `WebhookInbox::receive(string $gateway, string $rawPayload, string $signature, ?string $eventIdHeader): bool` (false only for a bad signature; a duplicate returns true and dispatches nothing).
  - `WebhookInbox::process(GatewayEvent $event): void` (no-op if `processed_at` set; sets it on success; on exception increments `attempts`, stores `last_error`, rethrows).
  - `ProcessGatewayEvent` job (`$tries = 8`, `backoff() = [60, 300, 900, 3600, 7200, 21600, 43200]`), dispatched after commit.
  - Command `payments:replay {id?} {--failed}`.
  - In this task `process()` routes to `WebhookDispatcher::stripe()/razorpay()->dispatch()` exactly as today; Task 6 changes routing.

- [ ] **Step 1: Write the failing tests**

```php
public function test_receive_stores_event_and_queues_job(): void
{
    Queue::fake();
    // PaymentService::verifyWebhook mocked true
    $this->assertTrue($inbox->receive('Stripe', '{"id":"evt_1","type":"x"}', 'sig', null));
    $this->assertDatabaseHas('gateway_events', ['gateway' => 'stripe', 'event_id' => 'evt_1', 'processed_at' => null]);
    Queue::assertPushed(ProcessGatewayEvent::class, 1);
}

public function test_duplicate_event_is_accepted_but_not_queued_twice(): void { /* second receive → true, 1 push total */ }

public function test_razorpay_uses_event_id_header(): void { /* receive('Razorpay', payload, sig, 'rzp_evt_9') → event_id 'rzp_evt_9' */ }

public function test_missing_razorpay_header_falls_back_to_payload_hash(): void { /* event_id === 'sha256:'.hash('sha256', $payload) */ }

public function test_bad_signature_returns_false_and_stores_nothing(): void {}

public function test_process_failure_records_attempt_and_error_then_replay_finishes(): void
{
    // dispatcher handler throws once → attempts 1, last_error set, processed_at null
    // second process() succeeds → processed_at set
}

public function test_processed_event_is_not_processed_again(): void {}
```

In `PaymentControllerTest`: `stripeWebhook` returns 200 when `WebhookInbox::receive` returns true and 400 when false.

- [ ] **Step 2: Run to verify they fail**

Run: `php artisan test --filter='WebhookInboxTest|PaymentControllerTest'`
Expected: FAIL (classes/columns missing)

- [ ] **Step 3: Implement migration, model, `WebhookInbox`, job, controller wiring, command, `SubscriptionWebhookService` change**

Gateway names are stored lower-case. `PaymentController` injects `WebhookInbox` in place of the `OpenPaymentService` webhook call; Razorpay passes `$request->header('X-Razorpay-Event-Id')`, Stripe passes null (the id is `$event['id']`). The insert and the dispatch run in one `DB::transaction` so the job only exists for a stored row.

- [ ] **Step 4: Run to verify they pass**

Run: `php artisan migrate --env=testing && php artisan test --filter='WebhookInboxTest|PaymentControllerTest|SubscriptionWebhookServiceTest|WebhookDispatcherTest'`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add database/migrations app/Services/Payment/WebhookInbox.php app/Jobs/ProcessGatewayEvent.php app/Console/Commands/ReplayGatewayEvents.php app/Model/Payment/GatewayEvent.php app/Http/Controllers/Front/PaymentController.php app/Services/Payment/SubscriptionWebhookService.php app/Console/Kernel.php tests/Unit/Backend
git commit -m "Store payment webhooks in an inbox and process them in a queued job"
```

---

### Task 3: Record every payment attempt and the gateway charge on each payment

**Files:**
- Create: `database/migrations/2026_12_03_000002_create_payment_attempts_table.php` (also adds `payments.gateway_reference` string(191) nullable, indexed)
- Create: `app/Model/Payment/PaymentAttempt.php`
- Modify: `app/Services/Payment/InvoicePaymentService.php` (`start()`)
- Modify: `app/Services/Payment/OpenPaymentService.php` (where a gateway payment is prepared: `preparePayment`/`stripeCardSession` call sites)
- Modify: `app/Services/Payment/PostPaymentService.php` (`handle()`, `recordPayment()`)
- Test: `tests/Unit/Backend/Services/Payment/PaymentAttemptTest.php`, `InvoicePaymentServiceTest.php`, `PostPaymentServiceTest.php`

**Interfaces:**
- Produces:
  - Table `payment_attempts`: `id`, `payable_type` string, `payable_id` unsigned bigint, `user_id` nullable, `gateway` string (lower-case), `gateway_reference` string unique per gateway (`unique(['gateway','gateway_reference'])`), `amount_minor` unsigned bigint, `currency` char(3), `credit_applied` decimal(12,2) default 0, `status` string default `started`, `status_reason` string nullable, `gateway_charge_id` string nullable, timestamps; index `(status, created_at)`.
  - `PaymentAttempt` (morphTo `payable`), constants `STARTED`, `SUCCEEDED`, `FAILED`, `ABANDONED`, `NEEDS_REVIEW`, `REFUNDED`.
  - `PaymentAttempt::matching(string $gateway, PaymentResult $result): ?PaymentAttempt`: first attempt of that gateway whose `gateway_reference` is one of `$result->reference`, `$result->raw['id']`, `$result->raw['order_id']`, `$result->raw['payment_intent']` (non-empty ones).
  - `PostPaymentService::handle(Invoice $invoice, string $gateway, ?string $gatewayReference = null): array` and `recordPayment(Invoice, string $gateway, ?string $gatewayReference = null)` store it in `payments.gateway_reference`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_start_records_a_started_attempt(): void
{
    // PaymentService::startCardPayment returns PaymentSession(gateway 'Stripe', id 'pi_123', ...)
    $this->service->start($invoice, 'Stripe');
    $this->assertDatabaseHas('payment_attempts', [
        'payable_type' => Invoice::class, 'payable_id' => $invoice->id, 'gateway' => 'stripe',
        'gateway_reference' => 'pi_123', 'status' => 'started',
    ]);
}

public function test_matching_finds_razorpay_attempt_by_order_id(): void
{
    // attempt gateway_reference 'order_abc'; PaymentResult(reference 'pay_1', raw ['order_id' => 'order_abc'])
}

public function test_record_payment_stores_gateway_reference(): void {}
```

- [ ] **Step 2: Run to verify they fail**

Run: `php artisan test --filter='PaymentAttemptTest|InvoicePaymentServiceTest|PostPaymentServiceTest'`
Expected: FAIL

- [ ] **Step 3: Implement**

`amount_minor` via `Money::toMinor($request->amount, $currency)` from the same `PaymentRequest` `start()` builds. Re-starting a payment for the same invoice creates a new attempt (new gateway reference); older `started` ones are left for the reconciler.

- [ ] **Step 4: Run to verify they pass** (same command, expected PASS)

- [ ] **Step 5: Commit**

```bash
git add database/migrations app/Model/Payment/PaymentAttempt.php app/Services/Payment tests/Unit/Backend/Services/Payment
git commit -m "Record payment attempts and the gateway charge on each payment"
```

---

### Task 4: Drivers normalize payment webhooks and can fetch a payment

**Files:**
- Create: `app/Plugins/Payment/Dto/PaymentEvent.php`
- Modify: `app/Plugins/Payment/Contracts/PaymentGateway.php`
- Modify: `app/Plugins/Payment/Gateways/StripeGateway.php`, `app/Plugins/Payment/Gateways/RazorpayGateway.php`
- Modify: `app/Services/Payment/PaymentService.php` (pass-throughs)
- Create fixtures: `tests/Fixtures/webhooks/stripe/*.json`, `tests/Fixtures/webhooks/razorpay/*.json` (one per event type in the table below; copied from the gateways' docs/test-mode deliveries, ids anonymised)
- Test: `tests/Unit/Backend/Plugins/Payment/PaymentEventParsingTest.php`

**Interfaces:**
- Produces:
  - `final readonly class PaymentEvent { public function __construct(public string $type, public string $gatewayReference, public ?string $chargeId, public int $amountMinor, public string $currency, public array $metadata, public ?string $reason, public ?string $refundId = null) }` with type constants `SUCCEEDED='succeeded'`, `FAILED='failed'`, `REFUNDED='refunded'`, `DISPUTED='disputed'`.
  - `PaymentGateway::parseWebhook(array $event): array` → `list<PaymentEvent>`; subscription events return `[]`.
  - `PaymentGateway::fetchPayment(string $reference): PaymentResult` (Stripe: PaymentIntent `pi_…` or Checkout Session `cs_…`, same shape as `capturePayment`; Razorpay: order `order_…` → its captured payment if any, else `paid=false` with the order status).
  - `PaymentService::parseWebhook(string $gateway, array $event): array`, `PaymentService::fetchPayment(string $gateway, string $reference): PaymentResult`, `PaymentService::refund(string $gateway, string $reference, ?float $amount = null): PaymentResult` (pass-through to the existing `refundPayment`; today callers reach it via `manager()->gateway(...)`).
  - Mapping (`gatewayReference` = the id `payment_attempts.gateway_reference` holds):

| Event | type | gatewayReference | chargeId |
| --- | --- | --- | --- |
| Stripe `payment_intent.succeeded` | succeeded | PaymentIntent id | PaymentIntent id |
| Stripe `checkout.session.completed` with `payment_status=paid`, `checkout.session.async_payment_succeeded` | succeeded | session id | `payment_intent` |
| Stripe `payment_intent.payment_failed`, `checkout.session.async_payment_failed` | failed | PI / session id | null |
| Stripe `charge.refunded` | refunded (one event per new refund in `refunds.data`) | `payment_intent` | `payment_intent` |
| Stripe `charge.dispute.created`, `charge.dispute.closed` | disputed (`reason` = dispute status) | `payment_intent` | `payment_intent` |
| Razorpay `payment.captured`, `order.paid` | succeeded | `order_id` | payment id |
| Razorpay `payment.failed` | failed | `order_id` | payment id |
| Razorpay `refund.processed` | refunded | payment's `order_id` (from payload `payment.entity` if present, else fetched) | payment id |
| Razorpay `payment.dispute.created/won/lost` | disputed | payment's `order_id` | payment id |

`metadata` = Stripe `metadata` / Razorpay `notes`. Events whose `metadata` carries an open-payment `order_id` and no `invoice_id` are still returned; routing happens in Task 6.

- [ ] **Step 1: Write the failing tests**: one test per fixture asserting `type`, `gatewayReference`, `chargeId`, `amountMinor`, `currency`; plus `test_subscription_invoice_event_returns_empty_list` (Stripe `invoice.paid`) and `test_unknown_event_returns_empty_list`.

- [ ] **Step 2: Run to verify they fail**

Run: `php artisan test --filter=PaymentEventParsingTest`
Expected: FAIL

- [ ] **Step 3: Implement** in each driver; no network calls in `parseWebhook` except the Razorpay refund fallback noted above (mock it in tests).

- [ ] **Step 4: Run to verify they pass** (same command, expected PASS)

- [ ] **Step 5: Commit**

```bash
git add app/Plugins/Payment app/Services/Payment/PaymentService.php tests/Fixtures tests/Unit/Backend/Plugins
git commit -m "Normalize payment webhooks in the gateway drivers"
```

---

### Task 5: One "charge succeeded" path with a needs-review outcome

**Files:**
- Modify: `app/Services/Payment/InvoicePaymentService.php` (new `applyPayment()`, `confirm()` uses it)
- Create: `app/Services/Payment/PaymentReviewNotifier.php`
- Modify: `database/seeders/v4_0_2_7_RC_1/DatabaseSeeder.php` (new template type `payment_under_review`, following `razorpayAutoRenewSetupEmailTemplate()`; placeholders `{{name}}`, `{{number}}`, `{{total}}`, `{{contact}}`, `{{logo}}`)
- Test: `tests/Unit/Backend/Services/Payment/InvoicePaymentServiceTest.php`

**Interfaces:**
- Consumes: `PaymentAttempt::matching()`, `PostPaymentService::handle(..., ?string $gatewayReference)` (Task 3).
- Produces:
  - `InvoicePaymentService::applyPayment(Invoice $invoice, string $gateway, PaymentResult $result, string $source): string` returning `'fulfilled'`, `'already_applied'` or `'needs_review'`. `$source` is `'browser'`, `'webhook'` or `'reconciler'`.
  - `confirm()` keeps its signature and returns `true` for `fulfilled`/`already_applied`, `false` for `needs_review` or unpaid.
  - `PaymentReviewNotifier::flag(PaymentAttempt|null $attempt, Invoice $invoice, PaymentResult $result, string $reason): void`: sets attempt `needs_review` + `status_reason`, emails admin (`PostPaymentService::sendFailedPaymenttoAdmin` with reason text `"Needs review: {reason}"`) and customer (`payment_under_review`).

Order inside `applyPayment` (transaction, invoice `lockForUpdate`):
1. `payments.gateway_reference = $result->reference` exists → `already_applied`.
2. Invoice already fully paid → `needs_review` / `duplicate_payment`.
3. `! referenceBelongsToInvoice` → `reference_mismatch`; currency differs → `currency_mismatch`; `! capturedCovers` → `amount_short`.
4. Otherwise today's claim → credit → fee → `PostPaymentService::handle($invoice, $gateway, $result->reference)` → auto-renew opt-in; attempt `succeeded` with `gateway_charge_id`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_second_charge_for_paid_invoice_goes_to_review_not_fulfilment(): void
{
    // invoice paid with payment gateway_reference 'pi_1'; capture returns paid PaymentResult reference 'pi_2'
    // postPayment->handle never called; attempt pi_2 status 'needs_review', status_reason 'duplicate_payment'
    $this->assertFalse($this->service->confirm($invoice, 'Stripe', ['payment_intent' => 'pi_2']));
}

public function test_reconfirming_the_charge_that_paid_returns_true_without_review(): void
{
    // payment row with gateway_reference 'pi_1' exists; capture returns reference 'pi_1' → true; no review mail
}

public function test_short_amount_goes_to_review_and_alerts(): void { /* status_reason 'amount_short'; Queue has SendEmail for admin + customer */ }

public function test_wrong_currency_goes_to_review(): void { /* 'currency_mismatch' */ }

public function test_foreign_reference_goes_to_review(): void { /* metadata invoice_id of another invoice → 'reference_mismatch' */ }

public function test_partial_credit_plus_gateway_is_fulfilled_not_short(): void
{
    // credit 40 available, invoice 100, captured covers 60 + fee, metadata credit_applied 40 → 'fulfilled'
}

public function test_success_marks_attempt_succeeded_and_passes_reference_to_fulfilment(): void {}
```

Existing `InvoicePaymentServiceTest` tests must keep passing (adjust only the `handle()` expectation for the new third argument).

- [ ] **Step 2: Run to verify they fail**

Run: `php artisan test --filter=InvoicePaymentServiceTest`
Expected: FAIL

- [ ] **Step 3: Implement**; capture happens before any "already paid" check (that early return is the duplicate-payment bug).

- [ ] **Step 4: Run to verify they pass** (same command, expected PASS); then `php artisan db:seed --class='Database\Seeders\v4_0_2_7_RC_1\DatabaseSeeder' --env=testing` succeeds.

- [ ] **Step 5: Commit**

```bash
git add app/Services/Payment database/seeders/v4_0_2_7_RC_1/DatabaseSeeder.php tests/Unit/Backend/Services/Payment
git commit -m "Hold duplicate and mismatched payments for review instead of logging them"
```

---

### Task 6: PaymentProcessor: route webhook payment events, refunds, disputes, open-pay claim

**Files:**
- Create: `app/Services/Payment/PaymentProcessor.php`
- Create: `database/migrations/2026_12_03_000003_create_payment_refunds_table.php`, `app/Model/Payment/PaymentRefund.php`
- Modify: `app/Services/Payment/WebhookInbox.php` (`process()` routing)
- Modify: `app/Services/Payment/OpenPaymentService.php` (`markPaid()` atomic claim; webhook entry removed)
- Modify: `app/Services/Payment/WebhookDispatcher.php` (delete payment handlers; keep only subscription routing until phase 3)
- Test: `tests/Unit/Backend/Services/Payment/PaymentProcessorTest.php`, `OpenPaymentServiceTest.php`, `WebhookDispatcherTest.php`

**Interfaces:**
- Consumes: `PaymentService::parseWebhook/fetchPayment` (Task 4), `InvoicePaymentService::applyPayment` (Task 5), `PaymentAttempt` (Task 3).
- Produces:
  - `PaymentProcessor::handle(string $gateway, PaymentEvent $event, string $source): void`.
  - `WebhookInbox::process()`: `PaymentService::parseWebhook()` events → `PaymentProcessor::handle(..., 'webhook')`; if the list is empty, fall back to `WebhookDispatcher` (subscription events, legacy).
  - `payment_refunds`: `id`, `payment_id` nullable, `payment_attempt_id` nullable, `gateway`, `gateway_refund_id` (unique with gateway), `amount_minor`, `currency`, `reason` nullable, timestamps.
  - `OpenPaymentService::markPaid(OpenPaymentOrder $order, ?string $ref): bool` (true only for the call that changed `payment_status` to `completed`; emails only then).

Behaviour per event type:
- `succeeded`: `metadata.invoice_id` → `fetchPayment()` for the authoritative `PaymentResult`, then `applyPayment(..., $source)`. `metadata.order_id` (open pay) → `markPaid`.
- `failed`: attempt `failed` (`status_reason` = event reason); invoice → `InvoicePaymentService::notifyFailure()` (admin, as today); customer email (`payment_failed`-style "pay again" with the invoice link) only when the attempt was created more than 15 minutes earlier, with `// ponytail: age heuristic for "customer already left the page"; use the payment method's async flag if it misfires`. Open pay → today's `notifyFailure`.
- `refunded`: insert `payment_refunds` (duplicate `gateway_refund_id` → no-op); full refund of the attempt's charge → attempt `refunded`; admin alert. Invoice status and provisioning are not changed (admin decides).
- `disputed`: admin alert with order/invoice and the dispute status; no state change.

- [ ] **Step 1: Write the failing tests**

```php
public function test_succeeded_event_fulfils_via_apply_payment(): void {}
public function test_pi_and_checkout_session_events_for_one_payment_fulfil_once(): void
{
    // both events processed → one payments row, attempt succeeded, handle() once
}
public function test_failed_event_marks_attempt_failed_and_emails_customer_only_when_old(): void {}
public function test_refund_is_recorded_once_and_alerts_admin(): void {}
public function test_dispute_alerts_admin_without_state_change(): void {}
public function test_open_pay_mark_paid_twice_sends_one_email(): void {}
public function test_subscription_event_still_reaches_legacy_dispatcher(): void {}
```

- [ ] **Step 2: Run to verify they fail**

Run: `php artisan test --filter='PaymentProcessorTest|OpenPaymentServiceTest|WebhookDispatcherTest|WebhookInboxTest'`
Expected: FAIL

- [ ] **Step 3: Implement**

- [ ] **Step 4: Run to verify they pass** (same command plus `--filter=InvoicePaymentServiceTest`, expected PASS)

- [ ] **Step 5: Commit**

```bash
git add app/Services/Payment app/Model/Payment/PaymentRefund.php database/migrations tests/Unit/Backend/Services/Payment
git commit -m "Process payment webhooks through PaymentProcessor; record refunds and disputes"
```

---

### Task 7: Admin "Payments needing review" queue

**Files:**
- Create: `app/Http/Controllers/Payment/PaymentReviewController.php`
- Modify: `routes/web.php` (admin group, after the invoice endpoints near `Route::get('invoices', …)`)
- Create: `resources/assets/js/pages/admin/payments/PaymentReviewIndex.vue` (list pattern from `resources/assets/js/pages/admin/invoices/InvoiceIndex.vue`)
- Modify: `resources/assets/js/routes/admin/invoices.js` (route `/payments/review`), admin nav entry next to Invoices
- Test: `tests/Unit/Backend/Http/Controllers/Payment/PaymentReviewControllerTest.php`

**Interfaces:**
- Consumes: `PaymentAttempt`, `InvoicePaymentService`, `PaymentService::refund` (Task 4), `CreditBalanceService::grant(int $userId, string $currency, float $amount, string $type, ?int $paymentId, ?int $invoiceId, ?string $note)`.
- Produces (admin-only, JSON via `successResponse`/`errorResponse`):
  - `GET payment-reviews` → paginated attempts with `status = needs_review`: id, created_at, gateway, gateway_reference, amount (formatted), status_reason, invoice number + link, customer name/email.
  - `POST payment-reviews/{attempt}/fulfil` → runs the normal claim + `PostPaymentService::handle` for that charge, bypassing only the check that flagged it; attempt `succeeded`. Refused for `duplicate_payment` (the invoice is already paid; use refund or credit).
  - `POST payment-reviews/{attempt}/refund` → `PaymentService::refund(gateway, gateway_charge_id)`; attempt `refunded`; `payment_refunds` row.
  - `POST payment-reviews/{attempt}/credit` → amount added to the customer's credit balance in the attempt's currency via `CreditBalanceService::grant(..., type: 'payment_review', invoiceId: the attempt's invoice, note: gateway reference)`; attempt `succeeded` with `status_reason` `moved_to_credit`.
  - Every action writes an `activity_log` entry with the admin id.

- [ ] **Step 1: Write the failing tests**: non-admin gets 403; list shows only `needs_review`; each action changes status as above; `fulfil` on `duplicate_payment` returns an error; actions are idempotent (second click on a resolved attempt returns an error, no second refund).

- [ ] **Step 2: Run to verify they fail**

Run: `php artisan test --filter=PaymentReviewControllerTest`
Expected: FAIL

- [ ] **Step 3: Implement controller, routes, Vue page** (lock the attempt row in each action)

- [ ] **Step 4: Verify**

Run: `php artisan test --filter=PaymentReviewControllerTest` (PASS) and `yarn build` (exit 0); open `/admin/payments/review` against local data and confirm the list renders.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/Payment routes/web.php resources/assets/js public/build tests/Unit/Backend/Http/Controllers/Payment
git commit -m "Admin queue for payments needing review"
```

---

### Task 8: Reconciler for payment attempts

**Files:**
- Create: `app/Console/Commands/ReconcilePayments.php`
- Modify: `app/Console/Kernel.php` (`payments:reconcile` every fifteen minutes, `withoutOverlapping()->onOneServer()`)
- Test: `tests/Unit/Backend/Console/ReconcilePaymentsTest.php`

**Interfaces:**
- Consumes: `PaymentService::fetchPayment` (Task 4), `PaymentProcessor::handle` (Task 6).
- Produces: command `payments:reconcile`; for each attempt `started` and older than 30 minutes (batch 200, oldest first): `fetchPayment(gateway, gateway_reference)`; paid → `PaymentProcessor::handle(gateway, new PaymentEvent(SUCCEEDED, …), 'reconciler')` and an `activity_log` line "recovered by reconciler"; gateway says failed/cancelled → `failed`; older than 24h and still unpaid → `abandoned`. A gateway error leaves the attempt untouched and is logged.

- [ ] **Step 1: Write the failing tests**: paid-at-gateway attempt gets fulfilled once (running twice → still one payment); 20-minute-old attempt is skipped; 25-hour-old unpaid → `abandoned`; gateway exception → unchanged.

- [ ] **Step 2: Run to verify they fail**

Run: `php artisan test --filter=ReconcilePaymentsTest`
Expected: FAIL

- [ ] **Step 3: Implement**

- [ ] **Step 4: Run to verify they pass** (same command, expected PASS)

- [ ] **Step 5: Commit**

```bash
git add app/Console tests/Unit/Backend/Console
git commit -m "Reconcile payment attempts whose webhook never arrived"
```

---

### Task 9: Daily payments health email

**Files:**
- Create: `app/Console/Commands/PaymentsHealthSummary.php`
- Modify: `app/Console/Kernel.php` (`payments:health` daily at 06:00)
- Modify: `database/seeders/v4_0_2_7_RC_1/DatabaseSeeder.php` (template type `payments_health_summary`, placeholder `{{summary}}` holding an HTML table)
- Test: `tests/Unit/Backend/Console/PaymentsHealthSummaryTest.php`

**Interfaces:**
- Produces: `PaymentsHealthSummary::collect(): array` with keys `needs_review` (open count), `refunds_24h`, `disputes_24h`, `recovered_by_reconciler_24h`, `abandoned_24h`, `inbox_failing` (`gateway_events` with `processed_at` null and `attempts > 0`), `inbox_unprocessed_over_1h`; the command emails it to the company email (`Setting::find(1)->company_email`), and sends nothing when every count is 0.

- [ ] **Step 1: Write the failing tests**: `collect()` counts seeded rows correctly; all-zero → no `SendEmail` queued; non-zero → one queued.

- [ ] **Step 2–4:** run `php artisan test --filter=PaymentsHealthSummaryTest` (FAIL), implement, run again (PASS).

- [ ] **Step 5: Commit**

```bash
git add app/Console database/seeders/v4_0_2_7_RC_1/DatabaseSeeder.php tests/Unit/Backend/Console
git commit -m "Daily payments health summary for admins"
```

---

### Task 10: Stripe dynamic payment methods (switchable)

**Files:**
- Modify: `config/services.php` → `'stripe' => [..., 'dynamic_payment_methods' => env('STRIPE_DYNAMIC_PAYMENT_METHODS', false)]` (merge into the existing `stripe` key if present)
- Modify: `app/Plugins/Payment/PaymentGatewayManager.php` (pass the flag into `StripeGateway`'s constructor)
- Modify: `app/Plugins/Payment/Gateways/StripeGateway.php` (`createCardPayment`)
- Test: `tests/Unit/Backend/Plugins/Payment/StripeGatewayTest.php` (create if missing; mock `StripeClient`)

**Interfaces:**
- Produces: `StripeGateway::__construct(..., bool $dynamicPaymentMethods = false)`. When true, `createCardPayment` sends `automatic_payment_methods: ['enabled' => true]` and no `payment_method_types`; when false, today's `['card']`.

- [ ] **Step 1: Write the failing tests**: params with flag on contain `automatic_payment_methods.enabled === true` and no `payment_method_types`; flag off keeps `['card']`; with `saveForFutureUse` and flag on, `setup_future_usage === 'off_session'` is still sent.

- [ ] **Step 2–4:** run `php artisan test --filter=StripeGatewayTest` (FAIL), implement, run again (PASS).

- [ ] **Step 5: Manual check before turning it on in production:** with the flag on in a Stripe test account, pay an invoice through the SPA with a card and with a 3DS test card; both fulfil.

- [ ] **Step 6: Commit**

```bash
git add config app/Plugins/Payment tests/Unit/Backend/Plugins
git commit -m "Allow Stripe dynamic payment methods behind a setting"
```

---

### Task 11: Full regression and webhook endpoint settings

- [ ] **Step 1:** `php artisan test` (whole suite). Expected: no new failures compared with `development` (record the baseline failures, if any, in the PR).
- [ ] **Step 2:** `vendor/bin/phpstan analyse` with the project config. Expected: no new errors beyond `phpstan-baseline.neon`.
- [ ] **Step 3: Manual, record in PR:** Stripe webhook endpoint subscribed to `payment_intent.succeeded`, `payment_intent.payment_failed`, `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`, `charge.refunded`, `charge.dispute.created`, `charge.dispute.closed` (plus the subscription events already in use). Razorpay webhook subscribed to `payment.captured`, `payment.failed`, `order.paid`, `refund.processed`, `payment.dispute.created`, `payment.dispute.won`, `payment.dispute.lost` (plus subscription events in use). Queue worker running for the queue `ProcessGatewayEvent` uses.
- [ ] **Step 4:** On staging, `stripe trigger payment_intent.succeeded` (Stripe CLI) against a test invoice → `gateway_events` row processed, invoice paid; stop the queue worker, send another, start the worker → processed. Then pay one invoice twice in two tabs → second appears in the review queue.
