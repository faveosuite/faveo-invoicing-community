# Auto-renewal Phases 3–6 (Foundation, Stripe v2, Razorpay v2, Cleanup) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Move auto-renewal to Method A (the gateway owns a subscription created at enable/opt-in with its first charge at expiry), with one state machine, one price, one processor, a reconciler, a grace period every expiry consumer respects, and an admin list. Rolled out per gateway behind an `auto_renewal_engine` switch, then the legacy code is removed.

**Architecture:** `AutoRenewalManager` (our decisions) and `RenewalProcessor` (gateway facts) are the only writers of `auto_renewals` and renewal dates. Drivers in `app/Plugins/Payment` turn webhooks into `RenewalEvent`s and subscriptions into `SubscriptionSnapshot`s; `WebhookInbox` and the hourly `RenewalReconciler` feed them to the processor. While a gateway's engine is `legacy`, the old code still acts and the processor only records events; `v2` makes the new code act. Phase 6 deletes the legacy path and the switch.

**Tech Stack:** Laravel 12 (composer.json; the brief says 11), PHP 8.4, MySQL, PHPUnit 13 + Mockery, stripe-php 21.1.1 (`ApiVersion::CURRENT = 2026-07-29.dahlia`), razorpay/razorpay 2.9, Vue 3 SPA (`resources/assets/js`), yarn 4.

**Spec:** `docs/superpowers/specs/2026-12-03-payments-design.md`: sections 2, 3, 4.1–4.5, 4.7, 4.8, 5, 6 (auto-renewal parts), 7, 8 (auto-renewal emails and the "Auto-renewals" list only; the payments review queue was removed on purpose and is not re-added), 9 phases 3–6, 10, 11. Phases 1–2 are done (`docs/superpowers/plans/2026-12-03-payments-phase-1-2.md`, commits `ed5f0fb09e`…`e54186da16`).

## Global Constraints

- Tests: `php artisan test --configuration=phpunit.nostop.xml --filter=<Name>`; DB tests extend `Tests\DBTestCase` (DatabaseTransactions, MySQL, `.env.testing`); run `php artisan migrate --env=testing` after adding a migration. Admin-route tests call `$this->withoutMiddleware(\App\Http\Middleware\Install::class)`.
- App tests never reach a real gateway: they use `Tests\Fakes\FakeSubscriptionGateway` (Task 3). Driver tests use the fake Stripe HTTP client pattern in `tests/Unit/Backend/Plugins/Payment/Gateways/StripeGatewayTest.php` (`ApiRequestor::setHttpClient`, reset in `tearDown`) and Mockery for the Razorpay `Api`.
- `php vendor/bin/phpstan analyse --memory-limit=4G` stays clean after every task. yarn 4 only (`yarn build`); `public/build` is committed with the Vue change that produced it. No new composer/npm packages.
- Commit messages: no Claude/AI attribution lines.
- Gateway code in `app/Plugins/Payment` stays app-agnostic (no `Order`/`Invoice`/`User`/`Subscription` imports). No gateway names in app logic: behaviour comes from `SubscriptionCapabilities`. Exception until phase 6: legacy-column mirroring and the legacy delegation, which are deleted in Tasks 23–25.
- Statuses, exact strings: `setting_up`, `active`, `action_required`, `past_due`, `cancelled`. Live = `active`, `action_required`, `past_due`.
- Event types, exact strings: `activated`, `renewed`, `action_required`, `payment_failed`, `cancelled` (gateway); `created`, `repriced`, `payment_method_changed`, `alert` (manager/reconciler). Sources: `webhook`, `reconciler`, `manager`.
- `cancel_reason`, exact strings: `customer`, `admin`, `gateway_gave_up`, `setup_expired`, `gateway_disabled`, `price_zero`, `replaced`, `order_closed`.
- Engine values: `legacy`, `v2`; default `legacy` for both gateways. Grace: `max(8, setting)` days, default 8. Approval window: setting, default 7 days. Enabling is refused when the order expiry is within 2 days or past.
- Plan length → interval (months): 28–31 → 1, 89–92 → 3, 180–184 → 6, 365–366 → 12, 730–732 → 24, 1095–1097 → 36; anything else is not eligible.
- Stripe: every version-sensitive object is re-read by id through the pinned SDK (pattern: `StripeGateway::fetchInvoice`); never trust webhook payload shape beyond `type` and `data.object.id`.
- Order expiry used for `firstChargeAt` and `current_period_end`: `update_ends_at ?? ends_at ?? support_ends_at` (what legacy cron and Razorpay `start_at` use today).
- Emails go through `PhpMailController::SendEmail` (queued after commit) and respect `emailSendingStatus()`. Customer-facing copy and admin labels are plain English. New translation keys go in `lang/en/message.php` only (fallback locale is `en`).
- Customer-facing dates are `current_period_end`; only the license server gets `current_period_end + grace` while the row is live.

## Review Focus

1. **A late or repeated gateway event that matches the row's current state** (an `activated` webhook after the browser confirm already activated the row; Stripe's `invoice.payment_failed` on every Smart Retry) → recorded, no change, no admin alert. Test in Task 7 (`test_same_state_event_is_recorded_without_alert`).
2. **Customer reloads the page or clicks "Turn on" twice while approving** → the same `setting_up` row and gateway subscription are returned; no second subscription. Test in Task 15 (`test_enable_twice_resumes_the_same_setup`).
3. **Engine switched back from `v2` to `legacy` with live v2 rows** → legacy webhook fulfilment still finds the order by `subscribe_id`, and `renewal:cron` does not create a second subscription for it. Test in Task 2 (`test_mirror_lets_legacy_code_find_a_v2_row`).
4. **A paying customer 3 days past expiry in `past_due`** → no post-expiry email, not in "needs renewal", cloud instance not deleted; 9 days past expiry → all three act again. Test in Task 10.
5. **A Stripe webhook endpoint still on an old API version** (invoice without `parent.subscription_details`, subscription without item-level `current_period_end`) → the driver re-reads by id and produces the same `RenewalEvent`. Test in Task 4 (`test_old_api_version_payload_parses_the_same`).

---

## Phase 3 — Auto-renewal foundation (both gateways stay `legacy`)

### Task 1: Per-gateway engine switch and auto-renewal settings

**Files:**
- Create: `database/migrations/2026_12_03_000004_add_auto_renewal_engine_to_status_settings.php`
- Modify: `app/Model/Common/StatusSetting.php` (helpers next to `autoRenewalEnabledFor`)
- Modify: `app/Plugins/Stripe/Controllers/SettingsController.php`, `app/Plugins/Razorpay/Controllers/SettingsController.php` (`updateApiKey` + the settings read endpoint that fills `form.auto_renewal`)
- Modify: `resources/assets/js/pages/admin/settings/settings/paymentGateway/PaymentGatewayEdit.vue` (a select under the auto-renewal switch)
- Modify: `app/Http/Controllers/Subscription/SubscriptionController.php` (`getOnDayExpiryInfoSubs`, `getCreatedSubscription`, `failExpiredPendingAuthorizations`)
- Modify: `lang/en/message.php`
- Test: `tests/Unit/Backend/Model/Common/StatusSettingAutoRenewalTest.php`, `tests/Unit/Backend/Http/Controllers/Subscription/SubscriptionControllerTest.php`

**Interfaces:**
- Produces:
  - Columns on `status_settings`: `stripe_auto_renewal_engine` string(10) default `legacy`, `razorpay_auto_renewal_engine` string(10) default `legacy`, `auto_renewal_grace_days` unsigned tinyint default 8, `auto_renewal_approval_days` unsigned tinyint default 7. No UI for the two day settings (change by SQL until someone asks).
  - `StatusSetting::ENGINE_LEGACY = 'legacy'`, `ENGINE_V2 = 'v2'`; `StatusSetting::autoRenewalEngine(string $gateway): string` (case-insensitive; unknown gateway → `legacy`); `StatusSetting::usesAutoRenewalV2(string $gateway): bool`; `StatusSetting::autoRenewalGraceDays(): int` (never below 8); `StatusSetting::autoRenewalApprovalDays(): int` (never below 1).
  - Both gateway `updateApiKey` accept `auto_renewal_engine` (`nullable|in:legacy,v2`); the read endpoint returns it. Label: "Auto-renewal engine" with options "Current (legacy)" / "New (v2)".
  - `renewal:cron` ignores a gateway whose engine is `v2` (same place it checks `autoRenewalEnabledFor`).

- [ ] **Step 1: Write the failing tests**

```php
public function test_engine_defaults_to_legacy_and_reads_per_gateway(): void
{
    $this->assertSame('legacy', StatusSetting::autoRenewalEngine('Stripe'));
    StatusSetting::where('id', 1)->update(['razorpay_auto_renewal_engine' => 'v2']);
    $this->assertTrue(StatusSetting::usesAutoRenewalV2('razorpay'));
    $this->assertFalse(StatusSetting::usesAutoRenewalV2('stripe'));
}

public function test_grace_days_never_below_eight(): void
{
    StatusSetting::where('id', 1)->update(['auto_renewal_grace_days' => 3]);
    $this->assertSame(8, StatusSetting::autoRenewalGraceDays());
}
```

In `SubscriptionControllerTest`: `test_renewal_cron_skips_a_gateway_on_v2` (Stripe `autoRenew_status=1` row expiring tomorrow, engine `v2` → `getOnDayExpiryInfoSubs()` returns `[]`, and `failExpiredPendingAuthorizations()` returns 0 for an expired `autoRenew_status=2` row).

- [ ] **Step 2: Run to verify they fail**

Run: `php artisan migrate --env=testing && php artisan test --configuration=phpunit.nostop.xml --filter='StatusSettingAutoRenewalTest|SubscriptionControllerTest'`
Expected: FAIL (columns/methods missing)

- [ ] **Step 3: Implement** migration, helpers, controller validation + read, Vue select, cron guards.

- [ ] **Step 4: Verify**

Run: same command, then `yarn build`
Expected: PASS; build exits 0

- [ ] **Step 5: Commit**

```bash
git add database/migrations app/Model/Common/StatusSetting.php app/Plugins/Stripe app/Plugins/Razorpay app/Http/Controllers/Subscription resources/assets/js public/build lang/en/message.php tests/Unit/Backend
git commit -m "Add a per-gateway auto-renewal engine switch and grace/approval settings"
```

---

### Task 2: Auto-renewal tables, model, status enum and legacy mirror

**Files:**
- Create: `database/migrations/2026_12_03_000005_evolve_auto_renewals_table.php`
- Create: `app/Enums/AutoRenewalStatus.php`
- Create: `app/Model/Payment/AutoRenewal.php`, `app/Model/Payment/AutoRenewalEvent.php`
- Modify: `app/Services/Payment/AutoRenewalActivationService.php` (`deactivate`: delete only legacy rows), `app/Jobs/CancelGatewaySubscriptionsJob.php` (same)
- Test: `tests/Unit/Backend/Model/Payment/AutoRenewalTest.php`, `tests/Unit/Backend/Enums/AutoRenewalStatusTest.php`

**Interfaces:**
- Produces:
  - `auto_renewals` (existing rows kept): add `gateway` string(20) nullable (backfilled `= LOWER(payment_method)`), `status` string(20) nullable (NULL = legacy row not yet synced), `gateway_customer_id`, `gateway_subscription_id`, `gateway_payment_method_id`, `gateway_price_ref`, `action_url` (text), `payment_method_label`, `status_reason` (string 255), `cancel_reason` (string 30) all nullable; `quote` JSON nullable; `current_period_end`, `last_event_at`, `cancelled_at` timestamps nullable; `replaces_id` unsigned bigint nullable FK → `auto_renewals.id` null on delete; `customer_id` becomes nullable. Index `(gateway, gateway_subscription_id)`. Stored generated columns with unique indexes:
    - `live_order_id = IF(status IN ('setting_up','active','action_required','past_due') AND NOT (status = 'setting_up' AND replaces_id IS NOT NULL), order_id, NULL)`
    - `pending_replacement_order_id = IF(status = 'setting_up' AND replaces_id IS NOT NULL, order_id, NULL)`
    - So an order has at most one live row plus at most one replacement waiting for approval (spec 4.3 says "one non-cancelled row", which 7.4's replace-before-cancel flow cannot satisfy; this keeps both rules). The old unique `(order_id, payment_method)` stays until Task 25 because legacy `claimActivation` relies on it; v2 rows leave `payment_method` NULL.
  - `auto_renewal_events`: `id`, `auto_renewal_id` FK cascade on delete, `gateway` string(20), `type` string(30), `charge_key` string(191), `amount_minor` bigint nullable, `currency` char(3) nullable, `period_end` timestamp nullable, `reason` string(255) nullable, `source` string(20), `created_at`; unique `(gateway, charge_key)`.
  - `enum AutoRenewalStatus: string { SettingUp='setting_up'; Active='active'; ActionRequired='action_required'; PastDue='past_due'; Cancelled='cancelled' }` with `isLive(): bool`, `label(): string` ("Waiting for customer approval", "On", "Customer must approve a payment", "Payment failed, gateway retrying", "Off"), `static targetOf(string $eventType): ?self`, `static afterEvent(?self $from, string $eventType): ?self` (null = refused):

```php
return match ($eventType) {
    'activated' => $from === self::SettingUp ? self::Active : null,
    'renewed' => in_array($from, [self::SettingUp, self::Active, self::ActionRequired, self::PastDue], true) ? self::Active : null,
    'action_required' => in_array($from, [self::Active, self::PastDue], true) ? self::ActionRequired : null,
    'payment_failed' => in_array($from, [self::Active, self::ActionRequired], true) ? self::PastDue : null,
    'cancelled' => $from !== null && $from !== self::Cancelled ? self::Cancelled : null,
    default => null,
};
```

  - `AutoRenewal` model (`App\Model\Payment\AutoRenewal`, table `auto_renewals`, `$guarded = ['id', 'live_order_id', 'pending_replacement_order_id']`): casts `status` → `AutoRenewalStatus`, `quote` → array, the three timestamps → datetime; `order()`, `user()`, `events()` (HasMany, newest first), `replaces()`; `scopeLive`, `scopeV2` (`whereNotNull('status')`); `static liveFor(int $orderId): ?self`; `mirrorToSubscription(): void`.
  - `mirrorToSubscription()` writes `subscriptions` for `order_id` with the query builder (columns are not fillable): `is_subscribed` = 1 when the order has any `setting_up`/live row else 0; the row's gateway column (`autoRenew_status` for stripe, `rzp_subscription` for razorpay) = `2` for `setting_up`, `3` for live, `0` for cancelled; the other gateway column = 0; `subscribe_id` = `gateway_subscription_id ?? ''` (cleared on cancel). Trimmed to `is_subscribed` only in Task 23.
  - Legacy `deactivate()` and `CancelGatewaySubscriptionsJob` delete only `whereNotNull('payment_method')` rows, so v2 history survives.

- [ ] **Step 1: Write the failing tests**

```php
public function test_transition_table(): void
{
    $this->assertSame(AutoRenewalStatus::Active, AutoRenewalStatus::afterEvent(AutoRenewalStatus::SettingUp, 'renewed'));
    $this->assertNull(AutoRenewalStatus::afterEvent(AutoRenewalStatus::SettingUp, 'payment_failed'));
    $this->assertNull(AutoRenewalStatus::afterEvent(AutoRenewalStatus::Cancelled, 'activated'));
    $this->assertSame(AutoRenewalStatus::PastDue, AutoRenewalStatus::afterEvent(AutoRenewalStatus::ActionRequired, 'payment_failed'));
}
// one assertion per row of spec 4.2's table, plus every refused pair (data provider)

public function test_second_live_row_for_an_order_is_rejected(): void
{
    // two rows, same order_id, status 'active' → second insert throws UniqueConstraintViolationException
}

public function test_cancelled_rows_and_one_pending_replacement_may_coexist_with_a_live_row(): void
{
    // active row A; cancelled row B; setting_up row C with replaces_id = A → all insert
    // second setting_up row with replaces_id → throws
}

public function test_mirror_lets_legacy_code_find_a_v2_row(): void   // Review Focus 3
{
    // stripe row active, gateway_subscription_id 'sub_1' → mirrorToSubscription()
    // subscriptions: is_subscribed 1, autoRenew_status '3', rzp_subscription '0', subscribe_id 'sub_1'
    // then SubscriptionController::getOnDayExpiryInfoSubs() + processSubscriptionRenewal path for that row creates no gateway subscription (SubscriptionService mock: createSubscription never called)
}

public function test_legacy_deactivate_keeps_v2_rows(): void {}
```

- [ ] **Step 2: Run to verify they fail**

Run: `php artisan migrate --env=testing && php artisan test --configuration=phpunit.nostop.xml --filter='AutoRenewalTest|AutoRenewalStatusTest|AutoRenewalActivationServiceTest'`
Expected: FAIL

- [ ] **Step 3: Implement**

- [ ] **Step 4: Run to verify they pass** (same command). Expected: PASS, existing `AutoRenewalActivationServiceTest` included.

- [ ] **Step 5: Commit**

```bash
git add database/migrations app/Enums/AutoRenewalStatus.php app/Model/Payment app/Services/Payment/AutoRenewalActivationService.php app/Jobs/CancelGatewaySubscriptionsJob.php tests/Unit/Backend
git commit -m "Auto-renewal rows with a state machine, event history and one live row per order"
```

---

### Task 3: Subscription contract, DTOs, fake gateway

**Files:**
- Create: `app/Plugins/Payment/Dto/RenewalEvent.php`, `SubscriptionCapabilities.php`, `SubscriptionSnapshot.php`, `SubscriptionApproval.php`, `PaymentMethodInfo.php`
- Modify: `app/Plugins/Payment/Dto/SubscriptionRequest.php`, `SubscriptionResult.php` (append optional params only; legacy callers unchanged)
- Modify: `app/Plugins/Payment/Contracts/SubscriptionGateway.php`, `PaymentGateway.php` (`parseWebhook` docblock)
- Modify: `app/Plugins/Payment/Gateways/StripeGateway.php`, `RazorpayGateway.php` (`capabilities()` only, plus method stubs that throw `PaymentException('Not implemented yet')` for what Tasks 4, 5, 13, 14 and 21 fill in)
- Modify: `app/Services/Payment/SubscriptionService.php`
- Create: `tests/Fakes/FakeSubscriptionGateway.php`
- Test: `tests/Unit/Backend/Plugins/Payment/SubscriptionCapabilitiesTest.php`, `tests/Unit/Backend/Services/Payment/SubscriptionServiceTest.php`

**Interfaces:**
- Produces (all `final readonly`, namespace `App\Plugins\Payment\Dto`):
  - `RenewalEvent(string $type, string $gatewaySubscriptionId, ?string $chargeKey = null, ?int $amountMinor = null, ?string $currency = null, ?int $periodEnd = null, ?string $actionUrl = null, ?string $paymentMethodLabel = null, ?string $reason = null, ?int $occurredAt = null)`; constants `ACTIVATED`, `RENEWED`, `ACTION_REQUIRED`, `PAYMENT_FAILED`, `CANCELLED` with the Global Constraints strings. Timestamps are unix seconds. `chargeKey` is set for money events (Stripe invoice id, Razorpay payment id); null otherwise (the processor uses the inbox event id).
  - `SubscriptionCapabilities(list<int> $intervalMonths, int $maxFirstChargeDelayDays, int $minFirstChargeDelayMinutes, bool $inPlacePaymentMethodChange, bool $needsApprovalOnCreate)` with `supportsInterval(int $months): bool`.
  - `SubscriptionSnapshot(string $id, string $status, ?int $currentPeriodEnd, ?string $paymentMethodLabel = null, ?string $actionUrl = null, ?string $latestChargeId = null, ?int $latestChargeAmountMinor = null, ?string $latestChargeCurrency = null, ?int $latestChargePeriodEnd = null, ?string $paymentMethodId = null, ?string $customerReference = null, ?SubscriptionApproval $approval = null, array $raw = [])`; `$status` is one of `setting_up|active|action_required|past_due|cancelled`; `approval` is set while `setting_up` so a half-finished setup can be resumed.
  - `SubscriptionApproval(string $type, string $reference, array $clientConfig, ?string $url = null)`; `$type` is `stripe_setup_intent` or `razorpay_subscription`; `clientConfig` is what the browser needs (`client_secret` + `publishable_key`, or `subscription_id` + `key`); `url` is a hosted link usable in an email (Razorpay `short_url`; Stripe null).
  - `PaymentMethodInfo(string $id, ?string $label, ?string $customerReference)`.
  - `SubscriptionRequest` gains `?int $firstChargeAt = null, ?string $customerReference = null, ?Customer $customer = null, ?string $priceKey = null, ?int $intervalMonths = null, ?int $approvalDeadline = null` (unix; Razorpay `expire_by`, Stripe ignores it); `paymentMethodReference` now accepts `pi_…` (legacy) or `pm_…`.
  - `SubscriptionResult` gains `?SubscriptionApproval $approval = null, ?int $currentPeriodEnd = null, ?string $customerReference = null, ?string $priceReference = null`.
  - `SubscriptionGateway` gains `capabilities(): SubscriptionCapabilities`, `fetchSubscription(string $subscriptionId): SubscriptionSnapshot`, `startPaymentMethodChange(?string $customerReference, ?Customer $customer, array $metadata = []): SubscriptionApproval`, `completePaymentMethodChange(string $setupReference, ?string $subscriptionId): PaymentMethodInfo`; `cancelSubscription` documented idempotent. `getSubscriptionStatus` stays until Task 23.
  - `PaymentGateway::parseWebhook` returns `list<PaymentEvent|RenewalEvent>`.
  - Capabilities: Stripe `([1,3,6,12,24,36], 730, 60, true, false)`; Razorpay `([1,3,6,12], 400, 15, false, true)` (2- and 3-year Razorpay plans stay off until a test-mode check, Task 20).
  - `SubscriptionService::capabilities(string $gateway): SubscriptionCapabilities`, `fetchSubscription(string $gateway, string $id): SubscriptionSnapshot`, `startPaymentMethodChange(string $gateway, ?string $customerRef, ?Customer $customer, array $metadata = []): SubscriptionApproval`, `completePaymentMethodChange(string $gateway, string $setupRef, ?string $subscriptionId): PaymentMethodInfo`, `supports(string $gateway): bool`.
  - `Tests\Fakes\FakeSubscriptionGateway implements PaymentGateway, SubscriptionGateway`: public `$capabilities`, `$createResults` (queue of `SubscriptionResult`), `$snapshots` (`array<string, SubscriptionSnapshot>`), `$calls` (`list<array{0: string, 1: array}>`), `$failNext` (?Throwable); `static install(string $name = 'Stripe', ?SubscriptionCapabilities $caps = null): self` binds a `PaymentService` partial mock whose `manager()` registers the fake under `$name` (other gateways untouched). `cancelSubscription` on an already-cancelled id returns success.

- [ ] **Step 1: Write the failing tests**

```php
public function test_capabilities_are_declared_per_driver(): void
{
    $this->assertTrue((new StripeGateway('sk_test'))->capabilities()->supportsInterval(36));
    $this->assertFalse((new RazorpayGateway('k', 's'))->capabilities()->supportsInterval(24));
    $this->assertSame(15, (new RazorpayGateway('k', 's'))->capabilities()->minFirstChargeDelayMinutes);
}

public function test_subscription_service_passes_through_to_the_fake(): void
{
    $fake = FakeSubscriptionGateway::install('Stripe');
    $fake->snapshots['sub_1'] = new SubscriptionSnapshot('sub_1', 'active', 1_800_000_000);
    $this->assertSame('active', resolve(SubscriptionService::class)->fetchSubscription('Stripe', 'sub_1')->status);
}
```

- [ ] **Step 2: Run to verify they fail**

Run: `php artisan test --configuration=phpunit.nostop.xml --filter='SubscriptionCapabilitiesTest|SubscriptionServiceTest'`
Expected: FAIL

- [ ] **Step 3: Implement**

- [ ] **Step 4: Run to verify they pass** (same command, plus `--filter='StripeGatewayTest|RazorpayGatewayTest|PaymentEventParsingTest'`). Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add app/Plugins/Payment app/Services/Payment/SubscriptionService.php tests/Fakes tests/Unit/Backend
git commit -m "Extend the subscription gateway contract with capabilities, snapshots and renewal events"
```

---

### Task 4: Stripe: renewal webhooks and fetchSubscription through the pinned SDK

**Files:**
- Modify: `app/Plugins/Payment/Gateways/StripeGateway.php` (`client()`, `parseWebhook`, `fetchSubscription`)
- Create fixtures: `tests/Fixtures/webhooks/stripe/invoice.paid.cycle.json`, `invoice.payment_failed.json`, `invoice.payment_action_required.json`, `customer.subscription.updated.json`, `customer.subscription.deleted.json`, `invoice.paid.old_api.json` (2019-shape: top-level `subscription`, no `parent`), and the matching re-read bodies the fake HTTP client returns (`tests/Fixtures/stripe/api/invoice_in_cycle.json`, `subscription_trialing.json`, `subscription_past_due.json`, …)
- Test: `tests/Unit/Backend/Plugins/Payment/Gateways/StripeRenewalParsingTest.php`, `tests/Unit/Backend/Plugins/Payment/PaymentEventParsingTest.php` (adjust `test_subscription_invoice_event_returns_empty_list` to "returns no PaymentEvent")

**Interfaces:**
- Consumes: Task 3 DTOs.
- Produces:
  - `client()` builds `new StripeClient(['api_key' => …, 'stripe_version' => \Stripe\Util\ApiVersion::CURRENT])` (spec 4.4 explicit pin).
  - `parseWebhook` mapping (payment events from phase 2 unchanged). Every row re-reads `data.object.id`:

| Webhook | Re-read | RenewalEvent |
| --- | --- | --- |
| `invoice.paid`, `invoice.payment_succeeded` | `fetchInvoice` | `renewed` only when `billing_reason = subscription_cycle` and `amount_paid > 0`; `chargeKey` = invoice id, amount = `amount_paid`, currency upper-case, `periodEnd` = `lines.data[0].period.end`; subscription id from `parent.subscription_details.subscription` |
| `invoice.payment_action_required` | `fetchInvoice` | `action_required`, `actionUrl` = `hosted_invoice_url` |
| `invoice.payment_failed` | `fetchInvoice` | `payment_failed`, `reason` = "Payment attempt {attempt_count} failed" |
| `customer.subscription.created/updated/deleted` | `fetchSubscription` | from the snapshot status: `active` → `activated`, `past_due` → `payment_failed`, `action_required` → `action_required`, `cancelled` → `cancelled`, `setting_up` → none |
| `setup_intent.succeeded` | none | none (the SetupIntent carries no subscription; the subscription update or the reconciler finishes it) |

  - `fetchSubscription(string $id): SubscriptionSnapshot`: retrieve with `expand: ['latest_invoice', 'pending_setup_intent', 'default_payment_method']`. If `pending_setup_intent.status = succeeded` and the subscription has no `default_payment_method`, set it to the SetupIntent's payment method first (idempotent; covers Stripe not copying it). Status: `canceled`/`unpaid`/`incomplete_expired` → `cancelled`; `past_due` → `action_required` when `latest_invoice.payment_intent.status = requires_action` (actionUrl = `hosted_invoice_url`) else `past_due`; `trialing`/`active` with a default payment method → `active`; otherwise `setting_up` with `approval` built from `pending_setup_intent` (as Task 13). `currentPeriodEnd` = `items.data[0].current_period_end`. Latest charge = `latest_invoice` when `status = paid`, `billing_reason = subscription_cycle`, `amount_paid > 0`. Label = "{Brand} •••• {last4}" from the card, else the payment method type upper-cased.

- [ ] **Step 1: Write the failing tests** (fake HTTP client serves the re-read bodies by URL)

```php
public function test_cycle_invoice_becomes_renewed_with_period_end(): void
{
    $events = $this->stripe()->parseWebhook($this->fixture('invoice.paid.cycle'));
    $r = array_values(array_filter($events, fn ($e) => $e instanceof RenewalEvent))[0];
    $this->assertSame([RenewalEvent::RENEWED, 'sub_123', 'in_123', 49900, 'USD', 1_798_761_600],
        [$r->type, $r->gatewaySubscriptionId, $r->chargeKey, $r->amountMinor, $r->currency, $r->periodEnd]);
}
public function test_zero_amount_trial_invoice_is_ignored(): void {}
public function test_action_required_carries_the_hosted_invoice_url(): void {}
public function test_subscription_updated_to_past_due_becomes_payment_failed(): void {}
public function test_old_api_version_payload_parses_the_same(): void {}   // Review Focus 5
public function test_fetch_finishes_a_succeeded_setup_intent(): void
{
    // re-read shows trialing, no default_payment_method, pending_setup_intent succeeded with pm_9
    // → one POST /v1/subscriptions/sub_1 with default_payment_method=pm_9; snapshot status 'active'
}
public function test_client_pins_the_api_version(): void { /* Stripe-Version header === ApiVersion::CURRENT */ }
```

- [ ] **Step 2: Run to verify they fail**

Run: `php artisan test --configuration=phpunit.nostop.xml --filter='StripeRenewalParsingTest|PaymentEventParsingTest'`
Expected: FAIL

- [ ] **Step 3: Implement**

- [ ] **Step 4: Run to verify they pass** (same command, plus `--filter=StripeGatewayTest`). Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add app/Plugins/Payment/Gateways/StripeGateway.php tests/Fixtures tests/Unit/Backend/Plugins
git commit -m "Stripe driver: renewal events and subscription snapshots read through the pinned API version"
```

---

### Task 5: Razorpay: renewal webhooks and fetchSubscription

**Files:**
- Modify: `app/Plugins/Payment/Gateways/RazorpayGateway.php` (`parseWebhook`, `fetchSubscription`)
- Create fixtures: `tests/Fixtures/webhooks/razorpay/subscription.authenticated.json`, `subscription.activated.json`, `subscription.pending.json`, `subscription.halted.json`, `subscription.cancelled.json`, `subscription.completed.json` (`subscription.charged.json` exists)
- Test: `tests/Unit/Backend/Plugins/Payment/Gateways/RazorpayRenewalParsingTest.php`

**Interfaces:**
- Produces:
  - `parseWebhook`: `subscription.authenticated`, `subscription.activated` → `activated`; `subscription.charged` → `renewed` (`chargeKey` = `payload.payment.entity.id`, amount/currency from the payment, `periodEnd` = `payload.subscription.entity.current_end`, label from payment `method`: card → "Card •••• {last4}", `upi` → "UPI", else upper-case method); `subscription.pending`, `subscription.halted` → `payment_failed` (halted is not cancelled, spec 7.3; reason "Payment pending, Razorpay is retrying" / "Razorpay stopped retrying"); `subscription.cancelled`, `subscription.completed` → `cancelled`. Nothing maps to `action_required` (spec 7.3). Payment events unchanged.
  - `fetchSubscription`: status `created` → `setting_up` (actionUrl = `short_url`, `approval` as Task 21), `authenticated`/`active` → `active`, `pending`/`halted` → `past_due`, `cancelled`/`completed`/`expired` → `cancelled`; `currentPeriodEnd` = `current_end ?? charge_at ?? start_at`; latest charge from the newest `paid` invoice of `invoice->all(['subscription_id' => $id])` (payment_id, amount_paid, currency, billing_end).

- [ ] **Step 1: Write the failing tests**: one per fixture asserting `type`, `gatewaySubscriptionId`, `chargeKey`, `amountMinor`, `periodEnd`; `test_halted_is_payment_failed_not_cancelled`; `test_fetch_maps_created_to_setting_up_with_short_url` (Mockery `Api` via a protected `api()` seam overridden in an anonymous subclass is not possible on a `final` class: add an optional `?Api $api = null` constructor parameter used by `api()` when set).

- [ ] **Step 2: Run to verify they fail**

Run: `php artisan test --configuration=phpunit.nostop.xml --filter='RazorpayRenewalParsingTest|PaymentEventParsingTest'`
Expected: FAIL

- [ ] **Step 3: Implement**

- [ ] **Step 4: Run to verify they pass** (plus `--filter=RazorpayGatewayTest`). Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add app/Plugins/Payment/Gateways/RazorpayGateway.php tests/Fixtures tests/Unit/Backend/Plugins
git commit -m "Razorpay driver: renewal events and subscription snapshots"
```

---

### Task 6: One renewal price: RenewalQuote and BillingInterval

**Files:**
- Create: `app/Services/Payment/AutoRenewal/BillingInterval.php`, `app/Services/Payment/AutoRenewal/RenewalQuote.php`
- Test: `tests/Unit/Backend/Services/Payment/AutoRenewal/RenewalQuoteTest.php`, `BillingIntervalTest.php`

**Interfaces:**
- Produces:
  - `BillingInterval::months(int $planDays): ?int`:

```php
return match (true) {
    $planDays >= 28 && $planDays <= 31 => 1,
    $planDays >= 89 && $planDays <= 92 => 3,
    $planDays >= 180 && $planDays <= 184 => 6,
    $planDays >= 365 && $planDays <= 366 => 12,
    $planDays >= 730 && $planDays <= 732 => 24,
    $planDays >= 1095 && $planDays <= 1097 => 36,
    default => null,
};
```

  - `final readonly class RenewalQuote(float $net, float $taxRate, float $taxAmount, float $feePercent, float $feeAmount, float $total, string $currency, ?int $intervalMonths)`; `static for(Order $order, Plan $plan, User $user, string $gateway): ?self` (null when the plan has no price in the customer's currency); `totalMinor(): int` (`Money::toMinor`); `toArray(): array`; `static fromArray(array $a): self`; `priceKey(string $productName): string` = `"{currency}-{totalMinor}-{intervalMonths}m-".substr(md5($productName), 0, 8)` (lower-case).
  - Money, in this order (the invoice convention: fee on the taxed total): `net = BaseRenewController::renewalCost($order->id, userCurrencyAndPrice($user->id, $plan)['plan'])`; `taxRate = TaxCalculation::calculateTax(product_id, state, country)['value']`; `taxed = calculateTotal(taxRate, net)`; `total = rounding(ProcessingFee::addTo(taxed, $gateway))`. This replaces `processSubscriptionRenewal`'s cost, `razorpayRecurringUnitCost` (which charged tax on the fee) and the webhook's gross→net reverse calculation.

- [ ] **Step 1: Write the failing tests**

```php
public function test_quote_adds_fee_after_tax(): void
{
    // plan renew_price 100 USD, tax 18%, stripe fee 3% → net 100, taxAmount 18, total rounding(118 * 1.03) = 121.54
}
public function test_no_price_in_currency_returns_null(): void {}
public function test_round_trips_through_array(): void {}
public function test_interval_boundaries(): void
{
    foreach ([28 => 1, 31 => 1, 32 => null, 92 => 3, 184 => 6, 366 => 12, 732 => 24, 1097 => 36, 1825 => null] as $days => $m) {
        $this->assertSame($m, BillingInterval::months($days));
    }
}
```

- [ ] **Step 2–4:** `php artisan test --configuration=phpunit.nostop.xml --filter='RenewalQuoteTest|BillingIntervalTest'` → FAIL, implement, → PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Services/Payment/AutoRenewal tests/Unit/Backend/Services/Payment/AutoRenewal
git commit -m "One renewal price (RenewalQuote) and the plan-length to billing-interval map"
```

---

### Task 7: RenewalProcessor, renewal invoice, dates and notifications

**Files:**
- Create: `app/Services/Payment/AutoRenewal/RenewalProcessor.php`, `RenewalInvoiceFactory.php`, `AutoRenewalNotifier.php`
- Modify: `app/Services/SubscriptionRenewalService.php` (new `setPeriodEnd`)
- Modify: `database/seeders/v4_0_2_8_RC_1/DatabaseSeeder.php` (new method `autoRenewalEmailTemplates()`, called from `run()`)
- Test: `tests/Unit/Backend/Services/Payment/AutoRenewal/RenewalProcessorTest.php`, `tests/Unit/Backend/Services/SubscriptionRenewalServiceTest.php`

**Interfaces:**
- Consumes: `AutoRenewal`, `AutoRenewalStatus` (Task 2), `RenewalEvent` (Task 3), `RenewalQuote` (Task 6), `StatusSetting::usesAutoRenewalV2/autoRenewalGraceDays` (Task 1), `PostPaymentService::recordPayment(Invoice, string, ?string)`, `ConcretePostSubscriptionHandleController::sendPaymentSuccessMail/PaymentSuccessMailtoAdmin`.
- Produces:
  - `RenewalProcessor::apply(string $gateway, RenewalEvent $event, string $source, ?string $eventId = null): string`, returning `applied`, `duplicate`, `same_state`, `refused`, `no_row` or `recorded`. Charge key = `$event->chargeKey ?? ($eventId !== null ? 'evt:'.$eventId : "{$source}:{$event->type}:{$event->gatewaySubscriptionId}:{$event->periodEnd}")`.
  - Steps, in one `DB::transaction` (spec 4.8):
    1. Row by `(gateway, gateway_subscription_id)`, `lockForUpdate()`. None → `no_row`; admin alert only when the gateway is on v2.
    2. Insert the `auto_renewal_events` row (type, charge key, amount, currency, period end, reason, source); unique violation → `duplicate`. Set `last_event_at`.
    3. Gateway on `legacy` → `recorded` (no status, invoice, payment or date change: legacy code already acted, and the recorded charge key keeps a later v2 switch from applying it twice).
    4. `afterEvent(status, type)` null: when `status === targetOf(type)` → `same_state`, no alert; `renewed` on `cancelled` → fulfil (step 5) and alert "A cancelled auto-renewal was charged"; otherwise insert an `alert` event and alert admin → `refused`.
    5. Apply: `renewed` → `RenewalInvoiceFactory::create($row, $event)`, `PostPaymentService::recordPayment($invoice, $gateway, $chargeKey)`, `SubscriptionRenewalService::setPeriodEnd($sub, period end, grace)`, `current_period_end` = period end, `action_url`/`status_reason` cleared; amount ≠ `quote.totalMinor` → `alert` event + admin alert (invoice keeps the charged amount). Others → status, `action_url`, `status_reason`, `payment_method_label` (when given), `current_period_end` (when given). Activation of a row with `replaces_id` on the same order: set the replaced row `cancelled`/`replaced` first (unique-index order), then the new row; after commit cancel the replaced subscription at the gateway (failure → admin alert). `cancelled` → `cancel_reason` = `gateway_gave_up`, `cancelled_at`, and `SubscriptionRenewalService::syncLicense($sub)` (real dates) after commit.
    6. `mirrorToSubscription()`; after commit: `AutoRenewalNotifier::stateChanged($row, $from)` and, for `renewed`, `AutoRenewalNotifier::renewed($row, $invoice)`.
  - `RenewalInvoiceFactory::create(AutoRenewal $row, RenewalEvent $event): Invoice`: `BaseRenewController::generateInvoice($product, $user, $order->id, $plan->id, $quote['net'], '', $agents, $currency)` with the agents lookup copied from `SubscriptionWebhookService::findOrCreateRenewalInvoice` (latest invoice item → serial key → original invoice), then `grand_total` = charged amount (`Money::fromMinor`) and `processing_fee` = `ProcessingFee::label(quote.feePercent)` when > 0. A row without a quote (synced legacy row) uses `RenewalQuote::for(...)` now and records an `alert` event.
  - `SubscriptionRenewalService::setPeriodEnd(Subscription $sub, CarbonInterface $periodEnd, ?int $licenseGraceDays): array<string, array{0: ?string, 1: string}>`: each of `ends_at`/`update_ends_at`/`support_ends_at` that the product's permissions allow (same map as `extendDates`) is set to `$periodEnd`; returns what moved (`field => [old, new]`); license server gets `periodEnd + grace` when `$licenseGraceDays` is not null, inside `DB::afterCommit`.
  - `AutoRenewalNotifier`: `stateChanged(AutoRenewal $row, ?AutoRenewalStatus $from): void`, `finishSetup(AutoRenewal $row, string $url): void`, `renewed(AutoRenewal $row, Invoice $invoice): void`, `notStarted(Order $order, string $reason): void` (customer = the order's client), `admin(?AutoRenewal $row, string $subject, string $detail): void` (company email, body names order number, customer email, gateway, subscription id; same call as `PaymentProcessor::alertAdmin`). Rules (spec 8): → `active` from null/`setting_up` → `auto_renewal_on`; → `action_required` → `auto_renewal_action_required` (deadline = `current_period_end + grace`); → `past_due` → `auto_renewal_payment_failed` + admin; → `cancelled` → `auto_renewal_cancelled` + admin, except `cancel_reason = replaced` (silent, the new one is on); `renewed` → existing `sendPaymentSuccessMail` + `PaymentSuccessMailtoAdmin`. Links point to `url('my-order/'.$order_id)`.
  - Seeder `autoRenewalEmailTemplates()`: template types + templates `auto_renewal_finish_setup` ("Finish turning on auto-renewal"), `auto_renewal_on` ("Auto-renewal is on"), `auto_renewal_action_required` ("Your bank needs you to approve this payment"), `auto_renewal_payment_failed` ("Your payment didn't go through, we'll try again"), `auto_renewal_cancelled` ("Auto-renewal is off"); placeholders `{{name}}`, `{{number}}`, `{{product}}`, `{{date}}`, `{{total}}`, `{{method}}`, `{{url}}`, `{{reason}}`, `{{deadline}}`, `{{contact}}`, `{{logo}}`; same HTML frame as `paymentUnderReviewEmailTemplate()`.

- [ ] **Step 1: Write the failing tests** (engine `v2` unless stated; `Queue::fake()` for mail)

```php
public function test_renewed_creates_paid_invoice_from_quote_and_sets_dates_to_period_end(): void
{
    // row active, quote net 100 total 121.54 USD; event renewed in_1, 12154 USD, periodEnd 2027-12-03
    $this->assertSame('applied', $this->processor->apply('stripe', $event, 'webhook'));
    // new invoice status 'success', grand_total 121.54; payments.gateway_reference 'in_1'
    // subscription update_ends_at == 2027-12-03; licence updates date == 2027-12-11 (grace 8)
    // row current_period_end == 2027-12-03, status active
}
public function test_same_charge_twice_is_applied_once(): void { /* second → 'duplicate'; one invoice */ }
public function test_renewed_before_activated_activates_and_fulfils(): void {}
public function test_same_state_event_is_recorded_without_alert(): void   // Review Focus 1
{
    // row active; 'activated' → 'same_state'; row past_due; 'payment_failed' → 'same_state'; no admin SendEmail queued
}
public function test_refused_transition_is_recorded_and_alerts_admin(): void { /* setting_up + payment_failed → 'refused', 'alert' event */ }
public function test_renewed_on_cancelled_row_is_fulfilled_and_alerts(): void {}
public function test_amount_different_from_quote_keeps_charged_amount_and_alerts(): void {}
public function test_failure_mid_transaction_rolls_back(): void
{
    // RenewalInvoiceFactory mock throws → no event row, no status change; exception propagates (inbox retries)
}
public function test_legacy_engine_only_records(): void { /* engine legacy → 'recorded'; no invoice; status unchanged */ }
public function test_activation_of_replacement_cancels_the_replaced_row(): void {}
public function test_unknown_subscription_returns_no_row(): void {}
```

In `SubscriptionRenewalServiceTest`: `test_set_period_end_moves_only_permitted_dates_and_reports_them`.

- [ ] **Step 2: Run to verify they fail**

Run: `php artisan test --configuration=phpunit.nostop.xml --filter='RenewalProcessorTest|SubscriptionRenewalServiceTest'`
Expected: FAIL

- [ ] **Step 3: Implement**

- [ ] **Step 4: Verify**

Run: same command; `php artisan db:seed --class='Database\Seeders\v4_0_2_8_RC_1\DatabaseSeeder' --env=testing`
Expected: PASS; seeder exits 0 and running it twice leaves one row per template type

- [ ] **Step 5: Commit**

```bash
git add app/Services/Payment/AutoRenewal app/Services/SubscriptionRenewalService.php database/seeders/v4_0_2_8_RC_1/DatabaseSeeder.php tests/Unit/Backend
git commit -m "RenewalProcessor: apply gateway renewal events once, with dates from the gateway period"
```

---

### Task 8: Inbox routes renewal events to the processor

**Files:**
- Modify: `app/Services/Payment/WebhookInbox.php` (`processUnlocked`)
- Test: `tests/Unit/Backend/Services/Payment/WebhookInboxTest.php`

**Interfaces:**
- Consumes: `RenewalProcessor::apply` (Task 7), `StatusSetting::usesAutoRenewalV2` (Task 1).
- Produces: in `processUnlocked`: `PaymentEvent`s → `PaymentProcessor::handle` (unchanged). Then, when the gateway is on `legacy` and (there are renewal events or there are no events at all) → `GatewayEventRouter::route` (unchanged legacy fulfilment) first. Then every `RenewalEvent` → `RenewalProcessor::apply($gateway, $e, 'webhook', $event->event_id)`. On `v2` the legacy router is not called for renewal events.

- [ ] **Step 1: Write the failing tests**: `test_legacy_engine_runs_legacy_handler_then_records` (router spy called once, processor `apply` called with eventId), `test_v2_engine_skips_legacy_handler`, `test_legacy_handler_failure_records_nothing` (router throws → `apply` not called, `attempts` 1).

- [ ] **Step 2–4:** `php artisan test --configuration=phpunit.nostop.xml --filter=WebhookInboxTest` → FAIL, implement, → PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Services/Payment/WebhookInbox.php tests/Unit/Backend/Services/Payment/WebhookInboxTest.php
git commit -m "Route subscription webhooks to the renewal processor, legacy handler first while on legacy"
```

---

### Task 9: AutoRenewalManager core: eligibility, summary, disable, legacy sync

**Files:**
- Create: `app/Services/Payment/AutoRenewal/AutoRenewalManager.php`, `app/Services/Payment/AutoRenewal/Eligibility.php`
- Create: `app/Console/Commands/SyncLegacyAutoRenewals.php`; modify `app/Console/Kernel.php` (register; `auto-renewals:sync-legacy` hourly, `withoutOverlapping()->onOneServer()`)
- Modify callers (all go through the Manager): `app/Model/Order/Order.php` (`delete`), `app/Http/Controllers/User/ClientController.php` (`deleteBulkUsers`), `app/Http/Controllers/Tenancy/TenantController.php` (`statusChange`), `app/Jobs/CancelGatewaySubscriptionsJob.php`, `app/Http/Controllers/ConcretePostSubscriptionHandleController.php` (`disableAutorenewalStatusByOrderId`), `app/Http/Controllers/Front/AutoRenewalController.php` (`disable`), `app/Http/Controllers/Subscription/SubscriptionController.php` (zero-cost branch), `app/Policies/OrderPolicy.php` (`enableAutoRenew`, `renew`), `app/Model/Order/Order.php` (`renewBlockedReason`)
- Test: `tests/Unit/Backend/Services/Payment/AutoRenewal/AutoRenewalManagerTest.php`, `tests/Unit/Backend/Console/SyncLegacyAutoRenewalsTest.php`, `tests/Unit/Backend/Policies/OrderPolicyTest.php` (create if missing)

**Interfaces:**
- Consumes: Tasks 1–3, 6, 7.
- Produces:
  - `final readonly class Eligibility(bool $allowed, ?string $reason, ?int $intervalMonths = null, ?RenewalQuote $quote = null, ?CarbonImmutable $firstChargeAt = null)`.
  - `AutoRenewalManager::eligibility(Order $order, string $gateway): Eligibility`, checked in this order, reasons verbatim: gateway not in `AutoRenewalActivationService::gatewaysFor(country)` → "Auto-renewal is not available with {Gateway}."; no subscription/expiry, terminated or deleted → "This order can't renew."; `BillingInterval::months(plan->days)` null → "This plan's length can't renew automatically."; not in capabilities → "{Gateway} can't bill every {N} months."; quote null or total ≤ 0 → "This plan has no price to renew at."; expiry ≤ now + 2 days → "Auto-renewal can't be turned on within 2 days of expiry. Renew now and tick “Turn on auto-renewal”.". `firstChargeAt` = expiry.
  - `summary(Order $order): array` for both order pages: `state` (status value or legacy `autoRenewState()` when there is no v2 row), `state_label`, `gateway`, `engine` (per gateway: `['stripe' => …, 'razorpay' => …]`), `next_charge_at` (Y-m-d), `next_charge_amount` (formatted from quote), `payment_method_label`, `action_url`, `status_reason`, `pending_replacement` (bool), `can_change_payment_method` (live v2 row).
  - `disable(Order $order, string $reason): void`: v2 live or setting_up rows → `cancel($row, $reason)`; otherwise legacy `AutoRenewalActivationService::deactivate($subscription, cancelAtGateway: true)` when the legacy columns are on.
  - `cancel(AutoRenewal $row, string $reason, bool $atGateway = true): void`: gateway cancel first (skipped when there is no subscription id) (an error is logged and an `alert` event recorded; the row is still cancelled), then in a transaction: status `cancelled`, `cancel_reason`, `cancelled_at`, a `cancelled` event (`source=manager`), mirror, `syncLicense` after commit, then `AutoRenewalNotifier::stateChanged`.
  - `disableGateway(string $gateway): int` (v2 rows of that gateway → `cancel(…, 'gateway_disabled')`); `CancelGatewaySubscriptionsJob::handle` calls it, then its legacy loop.
  - `syncFromLegacy(Subscription $sub): void` (phases 3–5 only; deleted in Task 23), for gateways on `legacy`: Stripe `autoRenew_status` 3 → `active`, 2 → `action_required`, 1 → `active` with no subscription id; Razorpay `rzp_subscription` 3 → `active`, 2 → `setting_up`, 1 → `setting_up` with no subscription id; `gateway_subscription_id` = `subscribe_id` when set; `current_period_end` = order expiry; upserts the legacy row of that `payment_method` (creates one with `customer_id` NULL if missing); any other non-cancelled row of the order → `cancelled`/`replaced`; is_subscribed 0 → that order's rows `cancelled` with `status_reason` "Turned off (legacy)". Never calls a gateway, never mirrors.
  - `auto-renewals:sync-legacy`: chunks subscriptions with `is_subscribed = 1` or with a non-cancelled legacy row, calls `syncFromLegacy`; prints counts.
  - Policies: `enableAutoRenew` on a `v2` gateway also requires `eligibility()->allowed` (deny message = reason). `renew` and `Order::renewBlockedReason` deny/return "Auto-renewal is on. Turn it off before renewing by hand." when the order has a live v2 row.
  - Callers: `Order::delete`, `TenantController::statusChange` and user soft-delete (`User\ClientController::deleteBulkUsers`, each of the user's orders before `delete()`) → `disable($order, 'order_closed')`; `AutoRenewalController::disable` → `disable($order, admin ? 'admin' : 'customer')`; `disableAutorenewalStatusByOrderId` and the zero-cost branch keep the legacy call (they only run for legacy gateways).

- [ ] **Step 1: Write the failing tests**

```php
public function test_eligibility_refuses_with_reasons(): void
{
    // data provider: 45-day plan; Razorpay + 730-day plan; price 0; expiry tomorrow; gateway switched off → exact reason strings
}
public function test_eligibility_allows_three_year_stripe_plan(): void {}
public function test_disable_cancels_the_v2_row_at_gateway_and_locally(): void
{
    $fake = FakeSubscriptionGateway::install('Stripe');
    // live row sub_1 → disable($order, 'customer') → fake calls include ['cancelSubscription', ['sub_1']]
    // row cancelled, cancel_reason 'customer'; subscriptions.is_subscribed 0; auto_renewal_cancelled mail queued
}
public function test_disable_falls_back_to_legacy_deactivate(): void {}
public function test_gateway_cancel_error_still_cancels_locally_and_records_alert(): void {}
public function test_sync_maps_legacy_states(): void { /* one row per mapping above */ }
public function test_sync_cancels_the_other_gateways_row(): void {}
public function test_sync_skips_gateways_on_v2(): void {}
public function test_manual_renew_refused_while_v2_row_is_live(): void {}
```

- [ ] **Step 2: Run to verify they fail**

Run: `php artisan test --configuration=phpunit.nostop.xml --filter='AutoRenewalManagerTest|SyncLegacyAutoRenewalsTest|OrderPolicyTest|AutoRenewalControllerTest|TenantControllerTest|KernelTest'`
Expected: FAIL

- [ ] **Step 3: Implement**

- [ ] **Step 4: Run to verify they pass** (same command). Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add app/Services/Payment/AutoRenewal app/Console app/Model/Order/Order.php app/Http/Controllers app/Jobs app/Policies tests/Unit/Backend
git commit -m "AutoRenewalManager: eligibility, disable through one place, hourly sync from legacy columns"
```

---

### Task 10: Grace period in every expiry consumer

**Files:**
- Modify: `app/Model/Product/Subscription.php` (scope + `expiry()`)
- Modify: `app/Http/Controllers/Common/CronController.php` (`getPostSubscriptions`), `app/Services/Cloud/ExpiredCloudInstanceCleaner.php`, `app/Model/Order/Order.php` (`scopeNeedsRenewal`), `app/Http/Controllers/HomeController.php:245` (self-hosted download), `app/Http/Controllers/BaseHomeController.php:206` (`getData` update check)
- Test: `tests/Unit/Backend/Model/Product/SubscriptionGraceTest.php`

Consumers checked and left alone, with reason: `BaseCronController::get*ExpiryInfo` and `CronController::getSubscriptions` already require `is_subscribed = 0` (the mirror keeps it 1 while a row is live); `getautoSubscriptions` is the "will renew" reminder; `OrderSearchController`, `DashboardController`, exports and `CloudExtraActivities` only display or price; license expiry is covered by `setPeriodEnd`'s grace.

**Interfaces:**
- Produces:
  - `Subscription::expiry(): ?Carbon` = `update_ends_at ?? ends_at ?? support_ends_at`.
  - `Subscription::scopeOutsideAutoRenewalGrace(Builder $query): void`:

```php
$graceStart = now()->subDays(StatusSetting::autoRenewalGraceDays());
$query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('auto_renewals')
    ->whereColumn('auto_renewals.order_id', 'subscriptions.order_id')
    ->whereIn('auto_renewals.status', ['active', 'action_required', 'past_due'])
    ->where('auto_renewals.current_period_end', '>', $graceStart));
```

  - The two controller checks use `Subscription::inAutoRenewalGrace(): bool` (same rule for one row).

- [ ] **Step 1: Write the failing tests** (Review Focus 4)

```php
public function test_past_due_three_days_after_expiry_is_protected_everywhere(): void
{
    // cloud product; ends_at/update_ends_at = now()->subDays(3); row past_due current_period_end = same
    // Condition 'cloud' active with 1 day → ExpiredCloudInstanceCleaner: destroyTenant never called
    // CronController::getPostSubscriptions([3]) → does not contain the order
    // Order::needsRenewal()->pluck('id') → does not contain it
}
public function test_nine_days_after_expiry_grace_is_over(): void { /* same three now include it */ }
public function test_cancelled_row_gives_no_grace(): void {}
```

- [ ] **Step 2–4:** `php artisan test --configuration=phpunit.nostop.xml --filter='SubscriptionGraceTest|ExpiredCloudInstanceCleanerTest|CronControllerTest'` → FAIL, implement, → PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Model app/Http/Controllers app/Services/Cloud tests/Unit/Backend
git commit -m "Keep paying customers out of expiry mails, renewal lists and cloud deletion during grace"
```

---

### Task 11: Reconciler (report-only on legacy, live on v2) and health summary

**Files:**
- Create: `app/Services/Payment/AutoRenewal/RenewalReconciler.php`, `app/Console/Commands/ReconcileAutoRenewals.php`
- Modify: `app/Console/Kernel.php` (`auto-renewals:reconcile` hourly, `withoutOverlapping()->onOneServer()`)
- Modify: `app/Console/Commands/PaymentsHealthSummary.php` (`collect()`, `LABELS`)
- Test: `tests/Unit/Backend/Services/Payment/AutoRenewal/RenewalReconcilerTest.php`, `tests/Unit/Backend/Console/PaymentsHealthSummaryTest.php`

**Interfaces:**
- Consumes: `SubscriptionService::fetchSubscription` (Task 3), `RenewalProcessor::apply` (Task 7), `AutoRenewalManager::cancel` (Task 9).
- Produces:
  - `RenewalReconciler::run(): array<string, int>` (counts per action). Never charges; never creates a subscription except the deferred one Task 15 adds (Task 16 adds the daily reprice). Rules:
    - rows with a `gateway_subscription_id` that are live with `last_event_at` older than 1 day (or null) or `current_period_end` passed by 3 hours or more, or `setting_up` older than 10 minutes: `fetchSubscription`, then `eventsFromSnapshot` → `RenewalProcessor::apply(..., 'reconciler')`. On `legacy` the processor only records, so this is the report-only mode.
    - `public static RenewalReconciler::eventsFromSnapshot(AutoRenewal $row, SubscriptionSnapshot $s): list<RenewalEvent>`: a latest charge whose period end is after the row's `current_period_end` → `renewed` (chargeKey = latest charge id); then the snapshot status when it differs from the row: `active` → `activated` (only from `setting_up`), `action_required`, `past_due` → `payment_failed`, `cancelled`.
    - v2 only, with or without a subscription id: `setting_up` older than `autoRenewalApprovalDays()` → `Manager::cancel($row, 'setup_expired')`; `action_required`/`past_due` with `current_period_end + grace` passed → `Manager::cancel($row, 'gateway_gave_up')`.
    - A gateway error leaves the row untouched and is logged; a snapshot it cannot map → `alert` event + admin alert.
  - Health summary keys: `auto_renewals_action_required`, `auto_renewals_past_due`, `auto_renewals_stuck` (live, `current_period_end` passed by more than 1 day), `auto_renewal_alerts_24h` (`auto_renewal_events.type = 'alert'`), `auto_renewals_out_of_sync_24h` (events with `source = reconciler` recorded on a legacy gateway). Labels: "Auto-renewals waiting for the customer to approve a payment", "Auto-renewals with a failed payment", "Auto-renewals past their charge date with no news", "Auto-renewal problems (last 24 hours)", "Auto-renewals where the gateway disagreed with us (last 24 hours)".

- [ ] **Step 1: Write the failing tests**: `test_missed_renewal_is_recovered_once` (snapshot latest charge `in_9` → invoice paid; second run → still one invoice), `test_setup_older_than_window_is_cancelled_on_v2`, `test_past_grace_is_cancelled_gateway_gave_up`, `test_legacy_gateway_is_report_only` (no status/invoice change, event recorded with source `reconciler`), `test_gateway_error_leaves_row_untouched`; health: `test_collect_counts_auto_renewal_rows`.

- [ ] **Step 2–4:** `php artisan test --configuration=phpunit.nostop.xml --filter='RenewalReconcilerTest|PaymentsHealthSummaryTest|KernelTest'` → FAIL, implement, → PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Services/Payment/AutoRenewal app/Console tests/Unit/Backend
git commit -m "Hourly auto-renewal reconciler and auto-renewal counts in the health summary"
```

---

### Task 12: Admin "Auto-renewals" list and order event history

**Files:**
- Create: `app/Http/Controllers/Order/AutoRenewalAdminController.php` (constructor `middleware('auth')`, `middleware('admin')` like `OrderController`)
- Modify: `routes/web.php` (admin API block, after `Route::get('order/{id}', …)`)
- Create: `resources/assets/js/pages/admin/orders/AutoRenewalIndex.vue` (list pattern from `pages/admin/orders/OrderIndex.vue`)
- Modify: `resources/assets/js/routes/admin/orders.js` (`/auto-renewals`, before `/orders/:id`), `resources/assets/js/themes/adminlte/components/common/Sidebar.vue` (entry under Orders), `resources/assets/js/pages/admin/orders/OrderShow.vue` (state, next charge, method, last failure, event history table), `app/Http/Controllers/Order/OrderController.php` (`getOrder` adds `auto_renewal` = `Manager::summary`), `lang/en/message.php`
- Test: `tests/Unit/Backend/Http/Controllers/Order/AutoRenewalAdminControllerTest.php`

**Interfaces:**
- Produces:
  - `GET auto-renewals?state=&page=` → paginated (25) rows with a status (v2 and synced): `order_id`, `order_number`, `customer` (name, email), `gateway`, `state`, `state_label`, `next_charge_at`, `amount` (formatted from quote), `payment_method_label`, `last_event` (type label + `last_event_at`), `last_failure` (`status_reason` of the latest `payment_failed`/`action_required`/`cancelled`/`alert` event). `state` filter must be one of the five statuses.
  - `GET order/{id}/auto-renewal-events` → every event of every row of the order, newest first: `date`, `event` (plain label: "Turned on", "Renewed", "Payment needs approval", "Payment failed", "Turned off", "Price updated", "Payment method changed", "Problem"), `amount`, `source`, `reason`.

- [ ] **Step 1: Write the failing tests**: non-admin → 403; list filtered by `state=past_due` returns only past_due rows with the fields above; events endpoint ordered newest first.

- [ ] **Step 2: Run to verify they fail**

Run: `php artisan test --configuration=phpunit.nostop.xml --filter=AutoRenewalAdminControllerTest`
Expected: FAIL

- [ ] **Step 3: Implement**

- [ ] **Step 4: Verify**: same command (PASS); `yarn build` (exit 0); open `/admin/auto-renewals` and an order page against local data after `php artisan auto-renewals:sync-legacy`.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/Order routes/web.php resources/assets/js public/build lang/en/message.php tests/Unit/Backend
git commit -m "Admin list of auto-renewals and event history on the order page"
```

---

## Phase 4 — Stripe auto-renewal on v2

### Task 13: Stripe driver: subscription with first charge at expiry

**Files:**
- Modify: `app/Plugins/Payment/Gateways/StripeGateway.php` (`createSubscription`, `cancelSubscription`, private `priceFor`)
- Test: `tests/Unit/Backend/Plugins/Payment/Gateways/StripeSubscriptionTest.php`

**Interfaces:**
- Produces: `createSubscription` when `$request->firstChargeAt !== null` (the legacy branch without it is unchanged until Task 23):
  - Customer: `customerReference`, else from a `pi_` `paymentMethodReference` (its `customer`), else create from `$request->customer` with name, email and address (export rule, as `createCardPayment`), idempotency key from `metadata.auto_renewal_id`.
  - Price: `prices->all(['lookup_keys' => [$priceKey], 'active' => true])`; reuse, else create a product (`planName`) and a price with `lookup_key = $priceKey`, `recurring` from `intervalMonths` (`% 12 === 0` → `year` × n/12, else `month` × n).
  - Subscription: `trial_end = firstChargeAt`, `proration_behavior = none`, `payment_behavior = default_incomplete`, `payment_settings.save_default_payment_method = on_subscription`, `payment_settings.payment_method_types = ['card']` unless `dynamicPaymentMethods`, `default_payment_method` when a `pm_` (or the `pi_`'s payment method) is known, `metadata`, `expand: ['pending_setup_intent']`, `off_session = true` when a payment method is given; idempotency key `'sub_'.metadata.auto_renewal_id`.
  - Result: `approval` = `SubscriptionApproval('stripe_setup_intent', seti id, ['client_secret' => …, 'publishable_key' => …])` when a pending SetupIntent needs the customer, else null; `currentPeriodEnd` = `trial_end`; `customerReference`; `priceReference`.
  - `cancelSubscription`: `resource_missing` or an already-`canceled` subscription → success result with status `canceled`.

- [ ] **Step 1: Write the failing tests** (fake HTTP client records requests)

```php
public function test_without_saved_card_returns_setup_intent_approval(): void
{
    $r = $this->stripe()->createSubscription($this->request(firstChargeAt: 1_800_000_000, customer: $this->customer()));
    $this->assertSame('stripe_setup_intent', $r->approval?->type);
    // POST /v1/subscriptions params: trial_end 1800000000, payment_behavior default_incomplete,
    // payment_settings[save_default_payment_method] on_subscription
}
public function test_saved_card_from_purchase_needs_no_approval(): void { /* pi_ ref → default_payment_method pm_x, approval null */ }
public function test_price_is_reused_by_lookup_key(): void { /* prices list returns one → no POST /v1/prices */ }
public function test_two_and_three_year_intervals(): void { /* 24 → year×2, 36 → year×3 */ }
public function test_cancel_twice_succeeds(): void {}
```

- [ ] **Step 2–4:** `php artisan test --configuration=phpunit.nostop.xml --filter='StripeSubscriptionTest|StripeGatewayTest'` → FAIL, implement, → PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Plugins/Payment/Gateways/StripeGateway.php tests/Unit/Backend/Plugins
git commit -m "Stripe driver: create the subscription at enable time with the first charge at expiry"
```

---

### Task 14: Stripe driver: payment-method change and reprice during the trial

**Files:**
- Modify: `app/Plugins/Payment/Gateways/StripeGateway.php` (`startPaymentMethodChange`, `completePaymentMethodChange`, `updateSubscriptionPrice`)
- Test: `tests/Unit/Backend/Plugins/Payment/Gateways/StripeSubscriptionTest.php`

**Interfaces:**
- Produces:
  - `startPaymentMethodChange(?string $customerReference, ?Customer $customer, array $metadata = []): SubscriptionApproval`: creates the customer when null (as Task 13), then a SetupIntent `usage = off_session`, card-only unless dynamic methods, `metadata`; approval as in Task 13 plus `clientConfig.customer_reference`.
  - `completePaymentMethodChange(string $setupReference, ?string $subscriptionId): PaymentMethodInfo`: SetupIntent must be `succeeded` (else `PaymentException`); when `$subscriptionId` is given, set the subscription's `default_payment_method`; when that subscription is `past_due` or its `latest_invoice` is `open`, `invoices->pay(latest_invoice)` (spec 7.4); returns id, label, customer.
  - `updateSubscriptionPrice`: works for `trialing`, `active` and `past_due` (only `active` today); price via lookup key; never cancels a `trialing` subscription (the old "not active after update → cancel" rule applies only when it was `active` before).

- [ ] **Step 1: Write the failing tests**: `test_complete_sets_default_and_pays_open_invoice_when_past_due`, `test_complete_refuses_unfinished_setup`, `test_reprice_during_trial_updates_item_without_cancel`, `test_reprice_with_same_price_does_nothing`.

- [ ] **Step 2–4:** `php artisan test --configuration=phpunit.nostop.xml --filter=StripeSubscriptionTest` → FAIL, implement, → PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Plugins/Payment/Gateways/StripeGateway.php tests/Unit/Backend/Plugins
git commit -m "Stripe driver: change the payment method in place and reprice trialing subscriptions"
```

---

### Task 15: Manager: turn on, confirm, opt-in, long plans

**Files:**
- Modify: `app/Services/Payment/AutoRenewal/AutoRenewalManager.php`, `RenewalReconciler.php` (deferred creation)
- Test: `tests/Unit/Backend/Services/Payment/AutoRenewal/AutoRenewalManagerEnableTest.php`

**Interfaces:**
- Consumes: Tasks 3, 6, 7, 9, 11; driver behaviour of Tasks 13 and 21 via the fake.
- Produces:
  - `enable(Order $order, User $user, string $gateway): ?SubscriptionApproval` (null = already active, nothing for the browser to do). Refuses (`InvalidArgumentException` with the eligibility reason) when not eligible. An existing `setting_up` row of that gateway created within the approval window and with the same `quote.total` is resumed (its approval is `fetchSubscription(...)->approval`); a stale one is cancelled (`setup_expired`) first. Otherwise: row created first (`setting_up`, quote, gateway, `user_id`; `created` event, `source=manager`) so its id is in `metadata` (`order_id`, `auto_renewal_id`), then `createSubscription` with `firstChargeAt` = `max(expiry, now + minFirstChargeDelayMinutes)`, `intervalMonths`, `amountMinor` = `quote.totalMinor()`, `priceKey`, `customerReference` (latest `gateway_customer_id` of this user and gateway), `customer` DTO from the user, `planName` = product name. No approval in the result → `active` (spec 4.2 "(none) → active"). Gateway error → row deleted, exception rethrown (nothing half-made).
  - Long plan (`firstChargeAt − now > maxFirstChargeDelayDays`, spec 11.2): `startPaymentMethodChange` instead of `createSubscription`; row `setting_up` without subscription; `confirm` stores `gateway_payment_method_id` and makes it `active`.
  - `confirm(Order $order, array $payload = []): AutoRenewal`: for the order's `setting_up` row: with a subscription → `fetchSubscription` → `RenewalReconciler::eventsFromSnapshot` → `RenewalProcessor::apply(..., 'manager')`; without one → `completePaymentMethodChange($payload['setup_intent'], null)`. Returns the fresh row (the page shows the real state without waiting for the webhook).
  - `optIn(Order $order, User $user, string $gateway, ?string $paymentReference): void` (spec 7.2): ineligible → `AutoRenewalNotifier::notStarted` with the reason; else as `enable` with `paymentMethodReference = $paymentReference` and `firstChargeAt` = the new expiry; an approval in the result → `setting_up` + `AutoRenewalNotifier::finishSetup($row, approval url or order page)`. Never throws (logs and records an `alert` event).
  - `createDeferredSubscription(AutoRenewal $row): void`: `createSubscription` with `paymentMethodReference = gateway_payment_method_id`, `off_session`; approval needed → `action_required` with `action_url` = order page. `RenewalReconciler::run` calls it for `active` rows without a subscription whose `current_period_end − now` is under `maxFirstChargeDelayDays − 1`.

- [ ] **Step 1: Write the failing tests** (`FakeSubscriptionGateway`)

```php
public function test_enable_with_approval_creates_setting_up_row_and_returns_approval(): void
{
    // fake createResults: approval stripe_setup_intent; row setting_up, gateway_subscription_id 'sub_1',
    // quote stored; fake createSubscription request firstChargeAt == order expiry timestamp, intervalMonths 12
}
public function test_enable_without_approval_is_active_at_once(): void {}
public function test_enable_twice_resumes_the_same_setup(): void   // Review Focus 2
{
    // second enable() → same approval reference; fake createSubscription called once
}
public function test_enable_refused_within_two_days_of_expiry(): void {}
public function test_confirm_applies_the_snapshot_without_waiting_for_the_webhook(): void {}
public function test_opt_in_needing_approval_emails_finish_setup_link(): void {}
public function test_opt_in_for_ineligible_plan_emails_why(): void {}
public function test_three_year_plan_saves_method_now_and_reconciler_creates_later(): void
{
    // expiry in 1095 days → startPaymentMethodChange called, no createSubscription; confirm → active, no sub id
    // travel to expiry − 700 days → reconciler run → createSubscription once, row gets sub id
}
public function test_gateway_error_leaves_no_row(): void {}
```

- [ ] **Step 2–4:** `php artisan test --configuration=phpunit.nostop.xml --filter='AutoRenewalManagerEnableTest|RenewalReconcilerTest'` → FAIL, implement, → PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Services/Payment/AutoRenewal tests/Unit/Backend/Services/Payment/AutoRenewal
git commit -m "AutoRenewalManager: turn on with one approval, confirm, checkout opt-in, deferred long plans"
```

---

### Task 16: Manager: change payment method, switch gateway, plan change, reprice

**Files:**
- Modify: `app/Services/Payment/AutoRenewal/AutoRenewalManager.php`, `RenewalReconciler.php` (daily reprice; abandoned plan-change replacement)
- Test: `tests/Unit/Backend/Services/Payment/AutoRenewal/AutoRenewalManagerChangeTest.php`

**Interfaces:**
- Produces:
  - `startPaymentMethodChange(Order $order, User $user, ?string $gateway = null): SubscriptionApproval`: requires a live row. Same gateway with `inPlacePaymentMethodChange` → driver `startPaymentMethodChange(gateway_customer_id, …)`. Otherwise (no in-place change, or another gateway) → replacement row via `enable`'s create path with `replaces_id` = live row and `firstChargeAt` = `max(current_period_end, now + minFirstChargeDelayMinutes)`: the next charge date never moves.
  - `completePaymentMethodChange(Order $order, string $setupReference): AutoRenewal`: in-place → driver call, `payment_method_label`, `gateway_payment_method_id`, `payment_method_changed` event; replacement → `confirm()` (activation cancels the old row, Task 7).
  - `replaceForPlanChange(Order $old, Order $new): void` (spec 11.1): no live row on `$old` → nothing. `eligibility($new, row.gateway)` refused → `cancel($oldRow, 'replaced')` and `notStarted($new, $reason)`. Else a new row on `$new` with `replaces_id` = old row, `firstChargeAt` = new order expiry, fresh quote, `customerReference` = old row's `gateway_customer_id`, `paymentMethodReference` = `fetchSubscription(old)->paymentMethodId` (Stripe: no approval → active → old cancelled `replaced`); approval needed (Razorpay) → `setting_up` + `finishSetup` email; the old row stays until the new one is active.
  - `reprice(AutoRenewal $row): void` (spec 4.5/7.5): fresh quote; total 0 or null → `cancel($row, 'price_zero')`; same total → nothing; else `updateSubscriptionPrice` from the next period, store quote + `gateway_price_ref`, `repriced` event; a gateway that could not update (Razorpay before its first charge returns the subscription unchanged) → `alert` event "Price change waits for the first charge", retried by the daily sweep.
  - Reconciler, once a day (first run after 02:00): `reprice` every live v2 row (covers plan price, tax and agent changes, spec 7.6); and a `setup_expired` replacement whose replaced row belongs to a `Terminated` order → `cancel(replaced row, 'order_closed')` (otherwise the old subscription keeps charging a closed order).

- [ ] **Step 1: Write the failing tests**: `test_in_place_change_keeps_row_and_date`, `test_change_without_in_place_support_creates_replacement_with_same_charge_date`, `test_old_row_cancelled_only_after_replacement_is_active`, `test_abandoned_replacement_leaves_old_row_live`, `test_plan_change_on_stripe_replaces_immediately`, `test_plan_change_to_ineligible_plan_cancels_and_emails`, `test_abandoned_plan_change_replacement_closes_the_terminated_orders_row`, `test_reprice_only_when_total_changed`, `test_zero_price_cancels`.

- [ ] **Step 2–4:** `php artisan test --configuration=phpunit.nostop.xml --filter='AutoRenewalManagerChangeTest|RenewalReconcilerTest'` → FAIL, implement, → PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Services/Payment/AutoRenewal tests/Unit/Backend/Services/Payment/AutoRenewal
git commit -m "AutoRenewalManager: payment-method and gateway change, plan-change replacement, repricing"
```

---

### Task 17: HTTP endpoints and wiring the purchase paths to the Manager

**Files:**
- Modify: `app/Http/Controllers/Front/AutoRenewalController.php` (new actions), `routes/web.php` (inside `auto-renewal/{order}`)
- Modify: `app/Http/Controllers/Front/ClientController.php` (order payload: `auto_renewal` = `Manager::summary`)
- Modify: `app/Services/Payment/InvoicePaymentService.php` (`activateAutoRenewalOptIn`), `app/Services/Payment/PostPaymentService.php` (`activateRazorpayAutoRenewalOptIn`, `moveAutoRenewalToNewOrder`, `updateSubscriptionPriceIfNeeded`)
- Modify: `app/Http/Controllers/Order/RenewController.php` (`renewByClient` accepts `auto_renew_opt_in`)
- Test: `tests/Unit/Backend/Http/Controllers/Front/AutoRenewalControllerTest.php`, `InvoicePaymentServiceTest.php`, `PostPaymentServiceTest.php`

**Interfaces:**
- Produces (JSON via `successResponse`/`errorResponse`; enable/start guarded by `OrderAbility::EnableAutoRenew`, the rest by ownership like today):
  - `POST auto-renewal/{order}/enable` `{gateway}` → `{approval: {type, client_config} | null, auto_renewal: summary}`; 422 with the eligibility reason when refused.
  - `POST auto-renewal/{order}/confirm` `{setup_intent?, razorpay_subscription_id?, razorpay_payment_id?, razorpay_signature?}` → Razorpay fields are signature-checked with `PaymentService::capture('Razorpay', …)` and the subscription id must equal the `setting_up` row's; then `Manager::confirm` → `{auto_renewal: summary}`.
  - `POST auto-renewal/{order}/payment-method` `{gateway?}` → `{approval}`; `POST auto-renewal/{order}/payment-method/confirm` (same body as confirm) → `{auto_renewal}`.
  - `disable` unchanged (Task 9 already routes it).
  - Per engine (`StatusSetting::usesAutoRenewalV2($gateway)`): opt-in (one place for both gateways: `InvoicePaymentService::fulfil` → `Manager::optIn($order, $user, $gateway, $result->reference)`; `PostPaymentService::activateRazorpayAutoRenewalOptIn` returns early on v2); plan change → `Manager::replaceForPlanChange($terminated, $new)`; agent change → `Manager::reprice(AutoRenewal::liveFor($orderId))`. Legacy branches unchanged.
  - `renewByClient`: `auto_renew_opt_in` boolean merged into the new invoice's `metadata` (spec 5 "Renew now" with "Turn on auto-renewal" ticked).

- [ ] **Step 1: Write the failing tests**: `test_enable_returns_approval_for_v2_gateway`, `test_enable_refused_with_reason`, `test_confirm_rejects_another_orders_razorpay_subscription`, `test_other_users_order_is_403`, `test_opt_in_goes_to_manager_on_v2_for_both_gateways`, `test_opt_in_stays_legacy_on_legacy`, `test_plan_change_on_v2_replaces_instead_of_moving_columns`, `test_renew_by_client_stamps_opt_in`.

- [ ] **Step 2–4:** `php artisan test --configuration=phpunit.nostop.xml --filter='AutoRenewalControllerTest|InvoicePaymentServiceTest|PostPaymentServiceTest|RenewControllerTest'` → FAIL, implement, → PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers app/Services/Payment routes/web.php tests/Unit/Backend
git commit -m "Auto-renewal endpoints for v2 and opt-in, plan change and agent change through the Manager"
```

---

### Task 18: Order page: turn on, approve once, change payment method

**Files:**
- Modify: `resources/assets/js/pages/client/orders/OrderShow.vue`, `resources/assets/js/pages/client/orders/components/RenewModal.vue`, `lang/en/message.php`

**Interfaces:**
- Consumes: Task 17 endpoints, `order.auto_renewal` summary.
- Produces:
  - When `auto_renewal.engine[gateway] === 'v2'`: "Turn on" posts `enable`. `approval.type === 'stripe_setup_intent'` → the existing Stripe modal (split `cardNumber`/`cardExpiry`/`cardCvc` Elements; the app has no Payment Element) calls `stripe.confirmCardSetup(client_secret, { payment_method: { card: renewalCardNumber, billing_details } })` then `confirm` with `setup_intent`; `razorpay_subscription` → the existing Razorpay popup with `subscription_id` then `confirm`. No verification charge, no refund.
  - Shows the state label, "Next charge {amount} on {date} with {method}", the reason and an "Approve payment" link when `action_url` is set, "Finish turning on" when `setting_up` (calls `enable`, which resumes), "Change payment method" when `can_change_payment_method` (gateway choice among `available_gateways`), and hides "Renew" while live (Task 9 policy). When eligibility refuses near expiry, the message is shown and the renew button opens `RenewModal` with "Turn on auto-renewal" ticked (`auto_renew_opt_in`).
  - Legacy branch untouched for gateways still on `legacy`.

- [ ] **Step 1: Build check**: `yarn build` → exit 0.
- [ ] **Step 2: Manual check in Stripe test mode** (engine Stripe = `v2` locally): turn on with `4242…` → state "On", next charge = expiry; with `4000 0027 6000 3184` (3DS) → one 3DS prompt, then "On"; reload during the modal → same setup resumes; change payment method to `4000 0025 0000 3155` → label changes, date unchanged.
- [ ] **Step 3: Commit**

```bash
git add resources/assets/js public/build lang/en/message.php
git commit -m "Order page: turn on auto-renewal with one approval and change the payment method"
```

---

### Task 19: Migration command for existing rows (Stripe rules)

**Files:**
- Create: `app/Console/Commands/MigrateAutoRenewals.php`; modify `app/Console/Kernel.php` (register)
- Test: `tests/Unit/Backend/Console/MigrateAutoRenewalsTest.php`

**Interfaces:**
- Consumes: Manager (Tasks 9, 15, 16), `SubscriptionRenewalService::setPeriodEnd` (Task 7).
- Produces: `auto-renewals:migrate {gateway : stripe|razorpay} {--execute}`. Without `--execute` it is a dry run: it prints one table row per order (order number, today's state, action, dates that would move) and changes nothing, gateway calls included (read-only `fetchSubscription` is allowed). Counts below are from the imported `saifbilling` copy; live counts will differ.

| Today (Stripe) | saifbilling | `--execute` |
| --- | --- | --- |
| `autoRenew_status=3` | 16 | Row `active` with quote, `fetchSubscription` → `current_period_end`, label; `setPeriodEnd` and print every date that moved |
| `autoRenew_status=1` (card saved, no subscription) | 62 | `createSubscription` off-session with the legacy `Auto_renewal.payment_intent_id` as `paymentMethodReference`, `firstChargeAt` = expiry → `active`, or `setting_up` + `finishSetup` email |
| `autoRenew_status=2` (stuck) | 2 | Cancel the stale subscription; row `cancelled`/`setup_expired`; `auto_renewal_cancelled` email |
| Order with rows for both gateways | 1 | Keep both; older one `cancelled`/`replaced` |
| Plan over 3 years (the 7-year order) or interval not eligible | 1+ | Turn off: `cancelled`, `cancel_reason` `admin`, `status_reason` "This plan's length can't renew automatically", + email (spec 11.2) |
| Expired, gateway subscription still live (e.g. 21252231) | – | Report only, admin decides |

  Every executed row ends with `mirrorToSubscription()` so legacy code treats it as handled (status `3`), and each order is its own transaction plus `try/catch` (one failure does not stop the rest; it is printed). Re-running is safe: orders that already have a v2 row are skipped.

- [ ] **Step 1: Write the failing tests**: `test_dry_run_changes_nothing` (no DB writes, fake has no write calls), `test_status_3_aligns_dates_and_reports_moves`, `test_status_1_creates_subscription_at_expiry`, `test_status_2_is_cancelled_with_email`, `test_seven_year_plan_is_turned_off`, `test_expired_with_live_sub_is_report_only`, `test_rerun_skips_migrated_orders`.

- [ ] **Step 2–4:** `php artisan test --configuration=phpunit.nostop.xml --filter=MigrateAutoRenewalsTest` → FAIL, implement, → PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Console tests/Unit/Backend/Console
git commit -m "Command to move existing Stripe auto-renewals onto v2 (dry run by default)"
```

---

### Task 20: Stripe rollout (manual, record in the PR)

- [ ] **Step 1:** `php artisan test --configuration=phpunit.nostop.xml` (whole suite; no new failures against `development`) and `php vendor/bin/phpstan analyse --memory-limit=4G` (clean).
- [ ] **Step 2: Stripe Dashboard:** webhook endpoint API version = `2026-07-29.dahlia`; events add `invoice.paid`, `invoice.payment_action_required`, `customer.subscription.created`, `customer.subscription.updated`, `setup_intent.succeeded` (spec 8); Smart Retries 1 week then cancel (done in phase 1); **turn off the "trial ending" reminder email** (every v2 subscription is a trial until expiry).
- [ ] **Step 3: Test mode with a test clock:** turn on → advance past trial end → `renewed` applied once, dates = period end; advance 2 more periods; 3DS-every-charge card (`4000 0027 6000 3184`) → `action_required` email with link; decline card (`4000 0000 0000 0341`) → `past_due`, then gateway cancel → `cancelled` email; Indian test card above and below ₹15,000; confirm `fetchSubscription` shows `default_payment_method` set by Stripe after `confirmCardSetup` (if Stripe does not set it, Task 4's repair does; note which).
- [ ] **Step 4: Production:** `php artisan auto-renewals:migrate stripe` (dry run) on a copy of production; review; then on production `--execute`, then set Stripe engine = `v2` in the gateway settings. Rollback = set it back to `legacy` (mirror keeps legacy code working, Task 2).

---

## Phase 5 — Razorpay auto-renewal on v2

### Task 21: Razorpay driver: subscription starting at expiry, approval in the popup

**Files:**
- Modify: `app/Plugins/Payment/Gateways/RazorpayGateway.php` (`createSubscription`, `cancelSubscription`, `startPaymentMethodChange`, `completePaymentMethodChange`)
- Modify: `app/Console/Commands/MigrateAutoRenewals.php` (Razorpay rules)
- Test: `tests/Unit/Backend/Plugins/Payment/Gateways/RazorpaySubscriptionTest.php`, `tests/Unit/Backend/Console/MigrateAutoRenewalsTest.php`

**Interfaces:**
- Produces:
  - `createSubscription` when `firstChargeAt !== null`: plan from `intervalMonths` (`% 12 === 0` → `yearly` × n/12, else `monthly` × n), `start_at = firstChargeAt`, `expire_by = min(approvalDeadline, firstChargeAt − 15 min)` (the Manager passes `now + autoRenewalApprovalDays()`), `total_count` via `planPeriodAndCount`, `customer_notify = 1`, `notes = metadata`, never an upfront addon; result `approval = SubscriptionApproval('razorpay_subscription', sub id, ['subscription_id' => …, 'key' => keyId], short_url)`, `currentPeriodEnd = start_at`. Razorpay has no plan lookup: a plan per subscription, as today.
  - `cancelSubscription`: already `cancelled`/`completed`/`expired` → success.
  - `startPaymentMethodChange` / `completePaymentMethodChange` throw `PaymentException('Razorpay changes the payment method by replacing the subscription')` (`inPlacePaymentMethodChange = false`).
  - Migration rules: `rzp_subscription=3` → `active` + `fetchSubscription` dates; `=2` (4 in saifbilling) → `setting_up` keeping the subscription id; `=1` (2) → create now (as `createRazorpaySubscriptionNow` did) → `setting_up` + `finishSetup` email.

- [ ] **Step 1: Write the failing tests**: `test_subscription_starts_at_first_charge_without_addon`, `test_expire_by_never_after_start_minus_15_minutes`, `test_yearly_interval_for_twelve_months`, `test_cancel_twice_succeeds`; migration `test_razorpay_states`.

- [ ] **Step 2–4:** `php artisan test --configuration=phpunit.nostop.xml --filter='RazorpaySubscriptionTest|MigrateAutoRenewalsTest'` → FAIL, implement, → PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Plugins/Payment/Gateways/RazorpayGateway.php app/Console tests/Unit/Backend
git commit -m "Razorpay driver and migration rules for auto-renewal v2"
```

---

### Task 22: Razorpay rollout (manual, record in the PR)

- [ ] **Step 1:** Order page Razorpay flow with engine `v2` locally (Task 18 already handles `razorpay_subscription`): turn on → popup authorises → state "On", next charge = expiry; change payment method → replacement row, old one cancelled only after the new authorisation.
- [ ] **Step 2: Razorpay test mode:** authorise, charge at `start_at`, `pending`, `halted` → card update → recovery (`renewed` on a `past_due` row), cancel from the dashboard (`cancelled` email), and whether any event means "approve this charge" (spec 7.3; if one exists, map it to `action_required` in Task 5's parser in a follow-up). Try a 2-year and a 3-year plan: if Razorpay accepts `yearly` × 2/3 with `start_at` that far, add 24/36 to the Razorpay capabilities and raise `maxFirstChargeDelayDays` (one-line change + test).
- [ ] **Step 3: Razorpay Dashboard webhook events:** `subscription.authenticated`, `subscription.activated`, `subscription.charged`, `subscription.pending`, `subscription.halted`, `subscription.cancelled`, `subscription.completed` (plus the payment events from phase 2).
- [ ] **Step 4: Production:** `auto-renewals:migrate razorpay` dry run → review → `--execute` → Razorpay engine = `v2`.

---

## Phase 6 — ship only after v2 has run in production

Each task below is its own commit and can be held back. Do not start until both gateways have run on `v2` in production through at least one renewal cycle of a monthly plan and no rollback was needed.

### Task 23: Remove the legacy auto-renewal code and the engine switch

**Files:**
- Delete: `app/Services/Payment/SubscriptionWebhookService.php`, `app/Services/Payment/WebhookDispatcher.php`, `app/Services/Payment/GatewayEventRouter.php`, `app/Services/Payment/AutoRenewalActivationService.php` (move `gatewaysFor` to `AutoRenewalManager::gatewaysFor`), `app/Http/Controllers/Subscription/SubscriptionController.php`, `app/Console/Commands/RenewalCron.php`, `app/Console/Commands/SyncLegacyAutoRenewals.php`, `app/Http/Controllers/RazorpayController.php` (`handleRzpAutoPay`; delete the file if nothing else remains), `Plugins/Stripe/Controllers/SettingsController::handleStripeAutoPay`, `App\Auto_renewal` (repoint `User::auto_renewal()` to `AutoRenewal`), and their tests (`SubscriptionWebhookServiceTest`, `WebhookDispatcherTest`, `AutoRenewalActivationServiceTest`, `SubscriptionControllerTest`)
- Modify: `app/Console/Kernel.php` (drop `renewal:cron`, sync), `WebhookInbox` (no router; renewal events always applied), `RenewalProcessor` (no record-only branch), `AutoRenewalManager` (no `syncFromLegacy`, no legacy fallback in `disable`/`summary`), `AutoRenewalController` (drop `stripeSession`/`stripeConfirm`/`razorpayOrder`/`razorpayConfirm` + routes), `InvoicePaymentService`/`PostPaymentService` (no engine branches; `moveAutoRenewalToNewOrder`, `updateSubscriptionPriceIfNeeded`, `activateRazorpayAutoRenewalOptIn` deleted), `CancelGatewaySubscriptionsJob` (only `disableGateway`), `ConcretePostSubscriptionHandleController::disableAutorenewalStatusByOrderId` (→ Manager), `CronController::getautoSubscriptions` (drop the `CHARGE_DAYS_BEFORE` branch), `StatusSetting` (drop engine helpers), gateway settings controllers + `PaymentGatewayEdit.vue` (drop the engine select), `SubscriptionGateway` (drop `getSubscriptionStatus`), drivers (drop the `firstChargeAt === null` legacy branches), `SubscriptionRequest` (drop `startAt`, `expireBy`, `totalCount`, `includeUpfrontCharge`, `intervalDays`; `intervalMonths` becomes required), `AutoRenewal::mirrorToSubscription` (writes only `is_subscribed`)

- [ ] **Step 1:** `grep -rn "autoRenew_status\|rzp_subscription\|subscribe_id\|auto_renewal_engine\|usesAutoRenewalV2\|Auto_renewal\b" app routes resources/assets/js` → only the column drops of Task 25 and the Vue legacy branch of Task 24 remain.
- [ ] **Step 2:** `php artisan test --configuration=phpunit.nostop.xml` (no new failures) and phpstan clean; tests that asserted engine branches keep only their v2 case.
- [ ] **Step 3: Commit**

```bash
git add -A app routes tests resources/assets/js/pages/admin/settings public/build
git commit -m "Remove the legacy auto-renewal path and the engine switch"
```

### Task 24: Remove the legacy order-page flows

**Files:**
- Modify: `resources/assets/js/pages/client/orders/OrderShow.vue` (drop the verification-charge Stripe flow, `/stripe/session`, `/stripe/confirm`, `/razorpay/order`, `/razorpay/confirm` calls, the engine checks), `resources/assets/js/pages/admin/orders/OrderShow.vue` (`autoRenewState` → `auto_renewal.state`), `app/Http/Controllers/Front/ClientController.php` (drop `autorenew_status`, `auto_renew_state`, legacy columns in the `subscription:` select), `app/Http/Controllers/Order/OrderController.php` (drop `auto_renew_state`), `app/Model/Product/Subscription.php` (`autoRenewState()` deleted)

- [ ] **Step 1:** `yarn build` (exit 0); manual: turn on / change method / turn off on both gateways in test mode.
- [ ] **Step 2: Commit**

```bash
git add resources/assets/js public/build app/Http/Controllers app/Model/Product/Subscription.php
git commit -m "Order pages use only the v2 auto-renewal summary"
```

### Task 25: Drop the old columns

**Files:**
- Create: `database/migrations/2026_12_03_000006_drop_legacy_auto_renewal_columns.php`
- Modify: `app/Model/Payment/AutoRenewal.php`, `app/Model/Product/Subscription.php` (docblocks)

**Interfaces:**
- Produces: drops `subscriptions.autoRenew_status`, `subscriptions.rzp_subscription`, `subscriptions.subscribe_id`; on `auto_renewals` drops unique `auto_renewals_order_gateway_unique`, then `payment_method`, `customer_id`, `payment_intent_id`, `invoice_number`; `gateway` becomes NOT NULL, rows with NULL `status` (never synced) are deleted first and counted in the migration output. `down()` re-adds the columns nullable (data is not restored).

- [ ] **Step 1:** `php artisan migrate --env=testing && php artisan test --configuration=phpunit.nostop.xml` → no new failures; phpstan clean.
- [ ] **Step 2: Commit**

```bash
git add database/migrations app/Model
git commit -m "Drop the legacy auto-renewal columns"
```
