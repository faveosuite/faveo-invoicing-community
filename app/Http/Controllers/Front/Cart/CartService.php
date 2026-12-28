<?php

namespace App\Http\Controllers\Front\Cart;

use App\Services\Payment\PaymentService;
use App\Http\Controllers\Common\SettingsController;
use App\Http\Controllers\Front\ClientController;
use App\Model\Cart\Cart;
use App\Model\Cart\CartItem;
use App\Model\Common\StatusSetting;
use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Order\InvoiceTaxLine;
use App\Model\Payment\Plan;
use App\Model\Payment\PlanPrice;
use App\Model\Payment\PromoProductRelation;
use App\Model\Payment\Promotion;
use App\Model\Payment\TaxOption;
use App\Model\Product\Product;
use App\Services\Payment\InvoicePaymentService;
use App\Services\Payment\ProcessingFee;
use App\Services\Tax\TaxService;
use Exception;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class CartService // NOSONAR - large existing class, kept as is: splitting it is a big change for little gain
{
    public function __construct(
        private readonly GuestCart $guest,
        private readonly InvoicePaymentService $invoices,
    ) {
    }

    // --- Cart resolution ---

    public function resolveCart(Request $request): Cart
    {
        if ($user = $request->user()) {
            $cart = $this->dbCart($user)->load('items.product', 'items.plan.planPrice');
            $cart->items->each(fn ($item) => $item->setRelation('cart', $cart));

            return $cart;
        }

        return $this->guest->toCart();
    }

    // --- Item operations ---

    /**
     * @param  array<mixed>  $data
     */
    public function addItem(Request $request, array $data): void
    {
        if ($user = $request->user()) {
            $this->addToDbCart($this->dbCart($user), $data);

            return;
        }

        $currency = guestCurrency();
        $data['plan_id'] = $this->resolvePlanId($data, $currency);

        $this->guest->add($data, $currency, quantityLocked: ! $this->canModifyQuantity((int) $data['product_id']));
    }

    /**
     * @param  array<mixed>  $data
     * @return bool true when a plan change dropped add-ons the new plan doesn't sell
     */
    public function updateItem(Request $request, int|string $itemId, array $data): bool
    {
        if (isset($data['plan_id'])) {
            return $this->changePlan($request, $itemId, (int) $data['plan_id']);
        }

        // Quantity: fulfilment issues one order/licence for the line however many are
        // "bought", so a product that doesn't allow it must stay at 1.
        if (isset($data['quantity']) && ! $this->canModifyQuantity($this->itemProductId($request, $itemId))) {
            unset($data['quantity']);
        }

        if ($request->user()) {
            $item = CartItem::findOrFail($itemId);
            $item->update(array_filter([
                'quantity' => $data['quantity'] ?? null,
                'domain' => $data['domain'] ?? null,
                'extras' => isset($data['extras']) ? $item->cleanExtras($data['extras'], $item->cart->currency ?? 'USD') : null,
            ], fn ($v): bool => $v !== null));
            $this->recalculateCoupon($item->cart);

            return false;
        }

        $this->guest->update((int) $itemId, $data);

        return false;
    }

    /**
     * Switches a cart line to another plan of its product: on sale, and priced in the cart's
     * currency. Add-ons the new plan doesn't sell are dropped, so nothing unseen is charged.
     */
    private function changePlan(Request $request, int|string $itemId, int $planId): bool
    {
        $productId = $this->itemProductId($request, $itemId);
        $currency = $request->user() ? ($this->dbCart($request->user())->currency ?? 'USD') : $this->guest->currency(guestCurrency());
        if (! Plan::whereKey($planId)->where('status', 1)->exists()) {
            abort(422, __('message.product_add_cart_no_plan'));
        }
        $planId = $this->resolvePlanId(['product_id' => $productId, 'plan_id' => $planId], $currency);

        if (! $request->user()) {
            $this->guest->update((int) $itemId, ['plan_id' => $planId]);

            return false; // guests pick add-ons after logging in
        }

        $item = CartItem::findOrFail($itemId);
        $item->plan_id = $planId;
        $item->unsetRelation('plan');
        $onSale = array_column($item->availableExtras($currency), 'entitlement_id');
        $before = $item->extras ?? [];
        $item->extras = array_intersect_key($before, array_flip($onSale));
        $item->save();
        $this->recalculateCoupon($item->cart);

        return count($item->extras) < count($before);
    }

    public function removeItem(Request $request, int|string $itemId): void
    {
        if ($request->user()) {
            $item = CartItem::findOrFail($itemId);
            $cart = $item->cart;
            $item->delete();
            $this->recalculateCoupon($cart);

            return;
        }

        $this->guest->remove((int) $itemId);
    }

    public function clear(Request $request): void
    {
        if ($user = $request->user()) {
            $cart = $this->dbCart($user);
            $cart->items()->delete();
            $cart->update(['coupon_code' => null, 'coupon_discount' => 0, 'invoice_id' => null]);

            return;
        }

        $this->guest->clear();
    }

    public function ownsItem(Request $request, int|string $itemId): bool
    {
        if ($user = $request->user()) {
            return CartItem::where('id', $itemId)
                ->whereHas('cart', fn ($q) => $q->where('user_id', $user->getAuthIdentifier()))
                ->exists();
        }

        return $this->guest->has((int) $itemId);
    }

    // --- Coupons (auth only) ---

    public function applyCoupon(Request $request, string $code): void
    {
        $cart = $this->dbCart($request->user()); // @phpstan-ignore argument.type
        $promo = $this->validatedPromotion($code, $cart);

        $cart->update([
            'coupon_code' => $code,
            'coupon_discount' => $this->discountFor($this->couponableSubtotal($cart, $promo), $promo),
        ]);
    }

    public function removeCoupon(Request $request): void
    {
        $this->dbCart($request->user())->update(['coupon_code' => null, 'coupon_discount' => 0]); // @phpstan-ignore argument.type
    }

    // --- Checkout summary ---

    /**
     * Money summary for the checkout page. Uses the exact same per-line tax and
     * `rounding()` rules as invoice creation so the "Total" shown here always
     * equals the invoice's grand_total (and therefore the pay page's amount due).
     *
     * @return array<mixed>
     */
    public function checkoutExtras(Cart $cart, Authenticatable $user): array
    {
        $summary = $this->summary($cart, $user);
        $currency = $cart->currency ?? 'USD';

        $pricesIncludeTax = (int) TaxOption::find(1)?->inclusive === 1;
        $subtotalExTax = $pricesIncludeTax
            ? currencyFormat($summary['subtotal'] - $summary['tax_total'], $currency, includeSymbol: false)
            : currencyFormat($summary['subtotal'], $currency, includeSymbol: false);

        return [
            'taxes' => array_map(
                fn (array $t): array => array_merge($t, ['amount' => currencyFormat($t['amount'], $currency, includeSymbol: false)]),
                $summary['taxes']
            ),
            'tax_total' => currencyFormat($summary['tax_total'], $currency, includeSymbol: false),
            'subtotal_ex_tax' => $subtotalExTax,
            'prices_include_tax' => $pricesIncludeTax,
            'tax_label' => collect($summary['taxes'])->pluck('label')->unique()->implode(' + '),
            'gateways' => $gateways = $this->activeGateways($currency),
            'grand_total' => currencyFormat($summary['grand_total'], $currency, includeSymbol: false),
            'available_credit' => currencyFormat($credit = $this->invoices->availableCredit((int) $user->getAuthIdentifier(), $currency), $currency, includeSymbol: false),
            // "Use my balance" preview, formatted here so the page doesn't do money maths.
            'credit_preview' => currencyFormat($creditUsed = min((float) $summary['grand_total'], $credit), $currency, includeSymbol: false),
            'grand_total_after_credit' => currencyFormat((float) $summary['grand_total'] - $creditUsed, $currency, includeSymbol: false),
            // Auto-renewal is offered (and the card or mandate saved) only when something in the cart renews.
            'auto_renew' => $renewing = $this->renewingItems($cart),
            'auto_renew_gateways' => $renewing !== [] ? $this->autoRenewalGateways($gateways, (float) $summary['grand_total'], $currency) : [],
            'billing' => $this->billingDetails($user),
        ];
    }

    /**
     * Who the invoice is made out to, as checkout's "Billing details" shows it (names, not codes).
     *
     * @return array{name: string, company: ?string, email: ?string, address: list<string>, gstin: ?string}
     */
    private function billingDetails(Authenticatable $user): array
    {
        $country = (string) ($user->country ?? '');
        $state = (string) ($user->state ?? '');
        $stateName = null;
        if ($state !== '' && $country !== '') {
            $stateName = getStateByCode($country, $state)['name'] ?: $state;
        }

        return [
            'name' => trim(($user->first_name ?? '').' '.($user->last_name ?? '')),
            'company' => $user->company ?: null,
            'email' => $user->email ?? null,
            'address' => array_values(array_filter([
                $user->address ?? null,
                implode(', ', array_filter([$user->town ?? null, $stateName, $user->zip ?? null])),
                $country !== '' ? (getCountryByCode($country) ?? $country) : null,
            ])),
            'gstin' => $user->gstin ?: null,
        ];
    }

    /**
     * The cart's products that renew (a plan with a renewal period) and the day each will renew.
     *
     * @return list<array{product: string, date: string}>
     */
    private function renewingItems(Cart $cart): array
    {
        $cart->loadMissing('items.plan', 'items.product');

        return array_values($cart->items
            ->filter(fn ($item): bool => $item->plan?->renews() === true)
            ->map(fn ($item): array => ['product' => (string) $item->product?->name, 'date' => now()->addDays((int) $item->plan?->days)->toDateString()])
            ->all());
    }

    /**
     * Which of the active gateways can actually run auto-renewal right now —
     * mirrors {@see ClientController::autoRenewalGateways()},
     * the same check the existing post-purchase "Enable auto-renewal" tab
     * uses. A list, not a single yes/no: the checkout modal must only offer
     * auto-renew when it matches the gateway the customer actually selected,
     * not merely "some gateway supports it." Not product-specific — every
     * order gets a Subscription row regardless of product.
     *
     * A free order (nothing to charge) never collects a card, so there's
     * nothing to auto-renew — empty regardless of gateway support.
     *
     * @param  array<int, array{name: string, processing_fee: float|null}>  $gateways
     * @return array<int, string>
     */
    private function autoRenewalGateways(array $gateways, float $grandTotal, ?string $currency = null): array
    {
        if ($grandTotal <= 0) {
            return [];
        }

        $active = array_map(fn (array $g): string => strtolower($g['name']), $gateways);
        $manager = resolve(PaymentService::class)->manager();

        return array_values(array_filter(
            $manager->recurring(),
            fn (string $gateway): bool => StatusSetting::autoRenewalEnabledFor($gateway) && in_array(strtolower($gateway), $active, strict: true)
                // and it can renew in this currency (Razorpay mandates are rupees only)
                && ($currency === null || ! ($driver = $manager->gateway($gateway)) instanceof \App\Plugins\Payment\Contracts\RecurringPaymentGateway
                    || in_array(strtoupper($currency), $driver->recurringCapabilities()->currencies, true))
        ));
    }

    // --- Place order (invoice creation / reuse) ---

    /**
     * Turn the cart into a payable invoice and return it.
     *
     * A cart is linked to its invoice (carts.invoice_id). If that invoice is
     * still pending and unpaid we rebuild it in place — so editing the cart and
     * checking out again updates the same invoice instead of spawning a new one.
     * Only once payment succeeds (PostPaymentHandle::processPaymentSuccess) is
     * the cart emptied and the link cleared. Payment always charges the invoice,
     * never the cart.
     */
    public function placeOrder(Cart $cart, Authenticatable $user, bool $autoRenewOptIn = false, ?string $gateway = null): Invoice // NOSONAR - checkout invoice creation, kept as is to avoid changing checkout
    {
        $cart->loadMissing('items.plan.planPrice', 'items.product');
        $this->recalculateCoupon($cart);   // drop a coupon that expired since it was applied
        $cart->refresh()->loadMissing('items.plan.planPrice', 'items.product');

        $invoice = DB::transaction(function () use ($cart, $user, $autoRenewOptIn, $gateway) {
            // Two checkouts at the same moment: the second waits here, then reuses the first one's invoice.
            $cart->invoice_id = Cart::whereKey($cart->id)->lockForUpdate()->value('invoice_id');

            $summary = $this->summary($cart, $user);
            $invoice = $this->reusablePendingInvoice($cart);

            $cloudItem = $cart->items->first(
                fn ($item): bool => $item->domain && in_array($item->product_id, cloudPopupProducts())
            );

            $attributes = [
                'user_id' => $user->getAuthIdentifier(),
                'date' => Date::now(),
                'grand_total' => $summary['grand_total'],
                'status' => 'pending',
                'currency' => $cart->currency ?? 'USD',
                'coupon_code' => $cart->coupon_code,
                'discount' => $summary['discount'],
                'discount_mode' => 'coupon',
                'is_renewed' => 0,
                'cloud_domain' => $cloudItem?->domain ?: null,
                // Last write wins: re-checkout after changing the modal choice
                // overwrites this on the same reused pending invoice. Checked
                // against the specific selected gateway, not "any gateway" —
                // auto-renew must only apply if it's actually available for
                // however this invoice ends up getting paid.
                'metadata' => $autoRenewOptIn && $gateway && $this->renewingItems($cart) !== [] && in_array($gateway, $this->autoRenewalGateways($this->activeGateways($cart->currency ?? 'USD'), (float) $summary['grand_total'], $cart->currency ?? 'USD'), strict: true)
                    ? ['auto_renew_opt_in' => true]
                    : null,
            ];

            if ($invoice instanceof Invoice) {
                $invoice->update($attributes);
                $invoice->invoiceItem()->delete();
                InvoiceTaxLine::where('invoice_id', $invoice->id)->delete();
            } else {
                $invoice = Invoice::create($attributes + ['number' => random_int(11111111, 99999999)]);
            }

            foreach ($summary['items'] as $item) {
                $breakdown = $item['tax_breakdown'] ?? [];
                unset($item['tax_breakdown']); // not an invoice_items column

                $invoiceItem = InvoiceItem::create(['invoice_id' => $invoice->id] + $item);

                foreach ($breakdown as $taxLine) {
                    InvoiceTaxLine::create([
                        'invoice_id' => $invoice->id,
                        'invoice_item_id' => $invoiceItem->id,
                        'tax_rate_id' => $taxLine['tax_rate_id'],
                        'label' => $taxLine['label'],
                        'rate' => $taxLine['rate'],
                        'compound' => $taxLine['compound'],
                        'amount' => $taxLine['amount'],
                    ]);
                }
            }

            $cart->update(['invoice_id' => $invoice->id]);

            return $invoice;
        });

        // No invoice email: the customer is on the payment page now; the order email follows payment.
        return $invoice;
    }

    /**
     * The cart's linked invoice, but only if it is safe to rebuild — i.e. still
     * pending and with no payment recorded against it. A paid or part-paid
     * invoice is left untouched and a fresh one is created instead.
     */
    private function reusablePendingInvoice(Cart $cart): ?Invoice
    {
        // Locked (the caller is in a transaction): a payment confirming this invoice takes the
        // same lock, so a rebuild never swaps the items or total under a payment in progress, and
        // one that lands after it sees the invoice paid and starts a new one.
        $invoice = $cart->invoice_id ? Invoice::whereKey($cart->invoice_id)->lockForUpdate()->first() : null;

        if ($invoice && strtolower((string) $invoice->status) === 'pending' && $invoice->paidTotal() <= 0) {
            return $invoice;
        }

        return null;
    }

    // --- Merge guest cart on login ---

    public function mergeGuestCart(Authenticatable $user): void
    {
        if ($this->guest->isEmpty()) {
            $this->guest->clear();

            return;
        }

        $cart = $this->dbCart($user);

        foreach ($this->guest->all() as $data) {
            try {
                $this->addToDbCart($cart, $data);
            } catch (HttpException) {
                // A line the cart now refuses (plan gone, wrong product, no price in this
                // currency) is dropped — it must never fail the login it runs inside.
            }
        }

        $this->guest->clear();
    }

    // --- Private helpers ---

    /**
     * @param  array<mixed>  $data
     */
    private function resolvePlanId(array $data, string $currency): int
    {
        if (! empty($data['plan_id'])) {
            // The plan must be one of this product's own — as development's
            // `$product->planRelation->find($planid)` enforced. Otherwise any product could be
            // bought on another product's (e.g. free) plan.
            // Never the free trial: it starts through FreeTrialService, which records its one use.
            $planId = Plan::whereKey($data['plan_id'])->where('product', $data['product_id'])->where('is_trial', false)->value('id');
            if (! $planId) {
                abort(422, __('message.product_add_cart_no_plan'));
            }
        } else {
            $planId = Plan::where('product', $data['product_id'])->where('status', 1)->where('is_trial', false)->value('id');
            if (! $planId) {
                abort(422, __('message.cart_product_no_active_plan'));
            }
        }

        // No price row for this currency would price the line at 0 (CartItem::priceFor).
        if (! PlanPrice::where('plan_id', $planId)->where('currency', $currency)->exists()) {
            abort(422, __('message.cart_plan_no_price_in_currency'));
        }

        return (int) $planId;
    }

    /** More than 1 in the cart: only a service (no license), as a licensed order makes a single license */
    private function canModifyQuantity(?int $productId): bool
    {
        return Product::whereKey($productId)->where('can_modify_quantity', 1)->where('issues_license', 0)->exists();
    }

    private function itemProductId(Request $request, int|string $itemId): ?int
    {
        $productId = $request->user()
            ? CartItem::whereKey($itemId)->value('product_id')
            : (collect($this->guest->all())->firstWhere('id', (int) $itemId)['product_id'] ?? null);

        return $productId === null ? null : (int) $productId;
    }

    private function dbCart(Authenticatable $user): Cart
    {
        $currency = getCurrencyForClient($user->country);
        $cart = Cart::firstOrCreate(['user_id' => $user->getAuthIdentifier()], ['currency' => $currency]);

        // The cart row outlives orders, so its currency goes stale when the user's
        // country (or that country's currency) changes — follow the storefront's.
        $currencyChanged = $cart->currency !== $currency;
        if ($currencyChanged) {
            $cart->update(['currency' => $currency]);
        }

        // A deleted product, or a plan/price that is gone (or missing in the new currency),
        // would be charged 0 — drop those lines.
        $unavailable = $cart->items()->with('product', 'plan.planPrice')->get()
            ->reject(fn (CartItem $item): bool => $item->isAvailable($currency));
        CartItem::whereIn('id', $unavailable->modelKeys())->delete();

        if ($currencyChanged || $unavailable->isNotEmpty()) {
            // The coupon discount was worked out on the old lines / currency.
            $this->recalculateCoupon($cart);
            $cart->refresh();
        }

        $cart->itemsRemoved = $unavailable->isNotEmpty();

        return $cart;
    }

    /**
     * @param  array<mixed>  $data
     */
    private function addToDbCart(Cart $cart, array $data): void
    {
        $planId = $this->resolvePlanId($data, $cart->currency ?? 'USD');

        $existing = $cart->items()
            ->where('product_id', $data['product_id'])
            ->where('plan_id', $planId)
            ->where('billing_cycle', $data['billing_cycle'] ?? 'monthly')
            ->first();

        $quantityLocked = ! $this->canModifyQuantity((int) $data['product_id']);

        if ($existing) {
            // Adding a quantity-locked product again leaves it at 1 rather than charging twice.
            if (! $quantityLocked) {
                $existing->increment('quantity', $data['quantity'] ?? 1);
            }
            // Added again with another site name: the last one typed counts.
            if (filled($data['domain'] ?? null)) {
                $existing->update(['domain' => $data['domain']]);
            }
        } else {
            $cart->items()->create([
                'product_id' => $data['product_id'],
                'plan_id' => $planId,
                'quantity' => $quantityLocked ? 1 : ($data['quantity'] ?? 1),
                'domain' => $data['domain'] ?? null,
                'data_center_id' => $data['data_center_id'] ?? null,
                'billing_cycle' => $data['billing_cycle'] ?? 'monthly',
            ]);
        }

        $this->recalculateCoupon($cart);
    }

    /**
     * Single source of truth for cart money: per-line invoice items, grouped
     * taxes for display, and the totals. Both the checkout summary and invoice
     * creation read from here so the numbers can never drift apart.
     *
     * @return array{items: array<mixed>, subtotal: float, discount: float, taxes: array<mixed>, tax_total: float, grand_total: float}
     */
    private function summary(Cart $cart, Authenticatable $user): array
    {
        $currency = $cart->currency ?? 'USD';
        $items = [];
        $grouped = [];
        $taxTotal = 0.0;

        foreach ($this->lineTaxes($cart, $user) as $tax) {
            $line = $tax['line'];
            $lineTotal = $line->unitPrice($currency) * $line->quantity;

            $extras = $line->chosenExtras($currency);

            $items[] = [
                // Plain name: the add-ons charged on this line are kept in 'extras' and listed under it.
                'product_name' => $line->product?->name,
                'product_id' => $line->product_id,
                'regular_price' => $line->unitPrice($currency),
                'quantity' => $line->quantity,
                'tax_name' => $tax['name'],
                'tax_percentage' => $tax['percent_label'],
                'tax_rate_id' => $tax['tax_rate_id'],
                'tax_breakdown' => $tax['breakdown'], // stripped before persist; drives invoice_tax_lines
                'subtotal' => $lineTotal,
                // A cloud item's domain is the instance name (it goes to invoice cloud_domain). Kept off the
                // item so the order/license don't lock to it — that lock blocks a later custom domain.
                'domain' => in_array($line->product_id, cloudPopupProducts()) || ! $line->domain ? '' : $line->domain,
                'plan_id' => $line->plan_id ?? 0,
                'agents' => $line->totalAgents($currency), // the license code's last four digits
                'extras' => $extras ?: null,
            ];

            // Group taxes per rate (not the combined line label) so multiple
            // taxes show as separate lines — consistent with the invoice view.
            foreach ($tax['breakdown'] as $rateLine) {
                if ($rateLine['amount'] <= 0) {
                    continue;
                }

                $key = $rateLine['label'];
                $grouped[$key]['label'] = $rateLine['label'];
                $grouped[$key]['rate'] = $rateLine['rate'];
                $grouped[$key]['amount'] = ($grouped[$key]['amount'] ?? 0) + $rateLine['amount'];
                $taxTotal += $rateLine['amount'];
            }
        }

        $taxes = [];
        foreach ($grouped as $g) {
            $taxes[] = ['label' => $g['label'], 'rate' => $g['rate'], 'amount' => $g['amount']];
        }

        $subtotal = $cart->subtotal();
        $discount = (float) $cart->coupon_discount;

        // When prices are entered inclusive of tax, the tax is already inside
        // the subtotal — show it for information but do not add it again.
        $pricesIncludeTax = (int) TaxOption::find(1)?->inclusive === 1;
        $payable = $pricesIncludeTax
            ? max(0, $subtotal - $discount)
            : max(0, $subtotal - $discount + $taxTotal);

        return [
            'items' => $items,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'taxes' => $taxes,
            'tax_total' => $taxTotal,
            'grand_total' => rounding($payable, $cart->currency ?? 'USD'),
        ];
    }

    /**
     * Resolve the tax for every cart line once, via the generic tax engine.
     * Returns one entry per line so callers can group them (display), attach
     * them per-item (invoice) or persist the per-rate breakdown.
     *
     * @return array<int, array{line: CartItem, name: string, percent: float, percent_label: string, amount: float, tax_rate_id: ?int, breakdown: array<mixed>}>
     */
    private function lineTaxes(Cart $cart, Authenticatable $user): array
    {
        $currency = $cart->currency ?? 'USD';
        $tax = resolve(TaxService::class);
        $couponShares = $this->couponShares($cart, $currency);

        return $cart->items->map(function (CartItem $line) use ($user, $currency, $tax, $couponShares): array {
            $lineTotal = $line->unitPrice($currency) * $line->quantity;
            // Taxed on what is actually charged — the price after this line's share of the
            // coupon, as development (which discounted the item price itself) did.
            $result = $tax->calculate(max(0, $lineTotal - ($couponShares[$line->id] ?? 0.0)), (int) $line->product_id, $user);

            // A single applied rate can be referenced directly on the item;
            // multi-rate/compound lines rely on the persisted breakdown.
            $rateId = ($result['applicable'] && count($result['lines']) === 1)
                ? $result['lines'][0]['tax_rate_id']
                : null;

            return [
                'line' => $line,
                'name' => $result['applicable'] ? $result['name'] : '',
                'percent' => $result['percent'],
                'percent_label' => $result['applicable'] ? $this->percentLabel($result['percent']) : '',
                'amount' => $result['total'],
                'tax_rate_id' => $rateId,
                'breakdown' => $result['lines'],
            ];
        })->all();
    }

    private function percentLabel(float $percent): string
    {
        return rtrim(rtrim(number_format($percent, 4, '.', ''), '0'), '.').'%';
    }

    /**
     * @return array<mixed>
     */
    private function activeGateways(string $currency): array
    {
        try {
            $names = SettingsController::checkPaymentGateway($currency);

            return array_map(fn ($name): array => ['name' => $name, 'processing_fee' => ProcessingFee::percent($name) ?: null], $names);
        } catch (Throwable) {
            return [];
        }
    }

    private function recalculateCoupon(Cart $cart): void
    {
        $cart = $cart->fresh(['items']);

        if (empty($cart->coupon_code)) {
            return;
        }

        // An emptied cart drops its coupon outright — otherwise the code lingers
        // on the row and silently re-applies the moment an item is added back.
        if ($cart->items->isEmpty()) {
            $cart->update(['coupon_code' => null, 'coupon_discount' => 0]);

            return;
        }

        try {
            $promo = $this->validatedPromotion($cart->coupon_code, $cart);
        } catch (Exception) {
            $cart->update(['coupon_code' => null, 'coupon_discount' => 0]);

            return;
        }

        try {
            $eligible = $this->couponableSubtotal($cart, $promo);
        } catch (Exception) {
            // The coupon's product left the cart — the coupon goes with it.
            $cart->update(['coupon_code' => null, 'coupon_discount' => 0]);

            return;
        }

        $cart->update(['coupon_discount' => $this->discountFor($eligible, $promo)]);
    }

    /**
     * Subtotal of the cart lines a coupon applies to: only the products it is linked to
     * (promo_product_relations), as development's PromotionController::checkCode did. A cart
     * without one of them can't use the coupon.
     */
    private function couponableSubtotal(Cart $cart, Promotion $promo): float
    {
        $currency = $cart->currency ?? 'USD';
        $lines = $this->couponLines($cart->items()->with('plan.planPrice')->get(), $promo);

        if ($lines->isEmpty()) {
            throw new Exception(__('message.invalid_coupon_code'));
        }

        return (float) $lines->sum(fn (CartItem $item): float => $item->unitPrice($currency) * $item->quantity);
    }

    /**
     * @param  Collection<int, CartItem>  $items
     * @return Collection<int, CartItem>
     */
    private function couponLines(Collection $items, Promotion $promo): Collection
    {
        $productIds = PromoProductRelation::where('promotion_id', $promo->id)->pluck('product_id')->map(fn ($id): int => (int) $id)->all();

        return $items->filter(fn (CartItem $item): bool => in_array((int) $item->product_id, $productIds, strict: true))->values();
    }

    /**
     * The cart's coupon discount split across the lines it applies to, in proportion to their
     * totals (keyed by line id); rounding leftovers go to the last line so the shares add up to
     * the discount exactly.
     *
     * @return array<int|string, float>
     */
    private function couponShares(Cart $cart, string $currency): array
    {
        $discount = (float) $cart->coupon_discount;
        $promo = $cart->coupon_code ? Promotion::where('code', $cart->coupon_code)->first() : null;
        if ($discount <= 0 || ! $promo) {
            return [];
        }

        $lines = $this->couponLines($cart->items, $promo);
        $totals = $lines->mapWithKeys(fn (CartItem $item): array => [$item->id => $item->unitPrice($currency) * $item->quantity]);
        $base = (float) $totals->sum();
        if ($base <= 0) {
            return [];
        }

        $shares = [];
        $given = 0.0;
        $lastId = $totals->keys()->last();
        foreach ($totals as $id => $total) {
            $shares[$id] = $id === $lastId ? round($discount - $given, 2) : round($discount * $total / $base, 2);
            $given += $shares[$id];
        }

        return $shares;
    }

    /**
     * The product check runs before the usage check: a coupon for another product is
     * "invalid", not "used up".
     */
    private function validatedPromotion(string $code, Cart $cart): Promotion
    {
        $promo = Promotion::where('code', $code)->first();

        if (! $promo || ! $this->withinValidityWindow($promo) || $this->couponLines($cart->items, $promo)->isEmpty()) {
            throw new Exception(__('message.invalid_coupon_code'));
        }

        if ($promo->isUsedUp($cart->invoice_id)) {
            throw new Exception(__('message.usage-of-code-completed'));
        }

        // A Fixed Amount is money in one currency: "500 off" in INR is not 500 off a USD cart.
        // Re-checked on every refresh, so a coupon drops off if the cart's currency changes.
        if (! $promo->worksIn((string) $cart->currency)) {
            throw new Exception(__('message.coupon_wrong_currency', ['currency' => $cart->currency]));
        }

        return $promo;
    }

    private function discountFor(float $subtotal, Promotion $promo): float
    {
        $raw = (string) $promo->value;
        $isPercentage = str_contains($raw, '%') || (int) $promo->type === 1;
        $numeric = (float) preg_replace('/[^0-9.]/', '', $raw);

        return $isPercentage
            ? round($subtotal * ($numeric / 100), 2)
            : min($numeric, $subtotal);
    }

    private function withinValidityWindow(Promotion $promo): bool
    {
        $now = Date::now();

        if ($this->hasDateBound($promo->start) && $now->lt(Date::parse($promo->start))) {
            return false;
        }

        return ! $this->hasDateBound($promo->expiry) || ! $now->gt(Date::parse($promo->expiry));
    }

    /**
     * Whether a promotion date is a real bound. null/empty and the legacy
     * "0000-00-00" sentinel both mean "no limit" (a coupon with neither bound is
     * always valid) — Carbon would otherwise parse "0000-00-00" as year -1 and
     * read every such coupon as expired.
     */
    private function hasDateBound(mixed $value): bool
    {
        return ! empty($value) && ! str_starts_with((string) $value, '0000-00-00');
    }
}
