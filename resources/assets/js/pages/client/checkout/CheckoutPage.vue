<template>
  <!-- One page, like the cart: 1 Billing details, 2 Payment (the chosen method opens below it: card fields
       inline, Razorpay's own window), and the order summary on the side. A cart becomes an invoice on
       "Continue to payment", then this same page pays it (?invoice=ID). -->
  <div class="main shop pb-4">
    <div class="container pt-4">
      <!-- Loading -->
      <div v-if="loading && !summaryItems.length" class="row justify-content-center py-3"><loader /></div>

      <!-- Empty / not found -->
      <div v-else-if="isEmpty" class="d-flex flex-column align-items-center justify-content-center text-center py-6">
        <template v-if="mode === 'invoice'">
          <i class="fas fa-file-invoice fa-3x text-color-grey-lighten mb-3 d-block" aria-hidden="true"></i>
          <p class="text-color-grey mb-0">{{ invError || __('message.err_msg') }}</p>
          <RouterLink to="/my-invoices" class="btn btn-light mt-3">{{ __('message.back_to_invoices') }}</RouterLink>
        </template>
        <template v-else>
          <div class="empty-state">
            <span class="empty-state-icon" aria-hidden="true"><i class="fas fa-shopping-cart"></i></span>
            <h2 class="empty-state-title">{{ __('message.cart_empty_title') }}</h2>
            <p class="empty-state-text">{{ __('message.cart_empty_hint') }}</p>
            <RouterLink to="/store" class="btn btn-primary btn-modern btn-px-4">{{ __('message.browse_products') }}</RouterLink>
          </div>
        </template>
      </div>

      <!-- Checkout -->
      <div v-else class="pb-5">
        <RouterLink :to="mode === 'invoice' ? '/my-invoices' : '/cart'" class="co-link mb-3">
          <i class="fas fa-arrow-left" aria-hidden="true"></i>{{ mode === 'invoice' ? __('message.back_to_invoices') : __('message.co_back_to_cart') }}
        </RouterLink>
        <div class="row g-4">
          <div class="col-lg-7 col-xl-8">
            <!-- 1. Billing details: who the invoice is made out to (tax follows this address) -->
            <section v-if="mode === 'cart' && cartStore.billing" class="cart-item co-step" aria-labelledby="bill-h">
              <div class="co-step-head">
                <h2 id="bill-h" class="co-step-title"><span class="co-step-num" aria-hidden="true">1</span>{{ __('message.co_billing_details') }}</h2>
                <RouterLink to="/my-profile" class="co-link">{{ __('message.edit') }}<span class="visually-hidden"> {{ __('message.co_billing_details') }}</span></RouterLink>
              </div>
              <!-- Label : value rows; the address on one line, as it prints on the invoice -->
              <dl class="co-billing mb-0">
                <dt>{{ __('message.name') }}</dt>
                <dd>{{ cartStore.billing.name }}</dd>
                <template v-if="cartStore.billing.company">
                  <dt>{{ __('message.company') }}</dt>
                  <dd>{{ cartStore.billing.company }}</dd>
                </template>
                <template v-if="cartStore.billing.address.length">
                  <dt>{{ __('message.address') }}</dt>
                  <dd>{{ cartStore.billing.address.join(', ') }}</dd>
                </template>
                <template v-if="cartStore.billing.email">
                  <dt>{{ __('message.email') }}</dt>
                  <dd class="text-break">{{ cartStore.billing.email }}</dd>
                </template>
                <template v-if="cartStore.billing.gstin">
                  <dt>{{ __('message.gstin') }}</dt>
                  <dd>{{ cartStore.billing.gstin }}</dd>
                </template>
              </dl>
              <p v-if="!cartStore.billing.address.length" class="co-note mt-2 mb-0" role="status">
                <i class="fas fa-info-circle me-1" aria-hidden="true"></i>{{ __('message.co_billing_missing') }}
              </p>
            </section>

            <!-- 2. Payment -->
            <section class="cart-item co-step" aria-labelledby="pay-h">
              <div class="co-step-head">
                <h2 id="pay-h" class="co-step-title"><span v-if="mode === 'cart' && cartStore.billing" class="co-step-num" aria-hidden="true">2</span>{{ mode === 'invoice' ? __('message.co_pay_invoice', { number: invoice.number }) : __('message.co_payment_method') }}</h2>
                <span v-if="mode === 'invoice'" class="badge rounded-pill" :class="statusBadge.cls">{{ statusBadge.label }}</span>
              </div>

              <!-- Nothing left to charge (free / trial / credit covers it): no method to pick -->
              <p v-if="!requiresGateway" class="co-note mb-0">{{ __('message.co_nothing_to_pay') }}</p>
              <fieldset v-else :disabled="busy || placing">
                <legend class="visually-hidden">{{ __('message.co_choose_payment') }}</legend>
                <p v-if="!gateways.length" class="co-note mb-0">{{ __('message.no_payment_gateway') }}</p>
                <div v-for="gateway in gateways" :key="gateway.name" class="co-payopt" :class="{ 'is-selected': selectedGateway === gateway.name }">
                  <label class="co-payopt-head">
                    <input v-model="selectedGateway" type="radio" class="form-check-input" name="payment_gateway" :value="gateway.name" />
                    <span class="flex-grow-1 min-w-0">
                      <span class="d-block fw-semibold text-color-dark">{{ gatewayTitle(gateway.name) }}</span>
                      <span class="co-note">{{ gatewayNote(gateway.name) }}</span>
                    </span>
                    <img :src="`${baseUrl}/images/logo/${gateway.name}.png`" alt="" width="100" height="24" @error="$event.target.remove()" />
                  </label>

                  <!-- Card fields (Stripe iframes), inside the Card option once the payment is set up -->
                  <div v-if="selectedGateway === gateway.name && isStripe(gateway.name) && showCardForm" class="co-payopt-body">
                    <div class="d-flex align-items-center justify-content-between mb-1">
                      <label id="card-number-label" for="card-number" class="form-label fw-semibold mb-0" @click="card.focus('number')">{{ __('message.card_number') }}</label>
                      <span class="d-flex gap-1">
                        <img :src="`${baseUrl}/images/logo/cards/visa.svg`" alt="Visa" height="20" width="30">
                        <img :src="`${baseUrl}/images/logo/cards/mastercard.svg`" alt="Mastercard" height="20" width="30">
                        <img :src="`${baseUrl}/images/logo/cards/amex.svg`" alt="American Express" height="20" width="30">
                      </span>
                    </div>
                    <div id="card-number" class="form-control h-auto py-3" :class="{ 'is-invalid': cardErrors.number }"></div>
                    <div class="invalid-feedback d-block" aria-live="polite">{{ cardErrors.number }}</div>
                    <div class="row g-3 mt-0">
                      <div class="col-6">
                        <label id="card-expiry-label" for="card-expiry" class="form-label fw-semibold mb-1" @click="card.focus('expiry')">{{ __('message.expiry_date') }}</label>
                        <div id="card-expiry" class="form-control h-auto py-3" :class="{ 'is-invalid': cardErrors.expiry }"></div>
                        <div class="invalid-feedback d-block" aria-live="polite">{{ cardErrors.expiry }}</div>
                      </div>
                      <div class="col-6">
                        <label id="card-cvc-label" for="card-cvc" class="form-label fw-semibold mb-1" @click="card.focus('cvc')">{{ __('message.cvc') }}</label>
                        <div id="card-cvc" class="form-control h-auto py-3" :class="{ 'is-invalid': cardErrors.cvc }"></div>
                        <div class="invalid-feedback d-block" aria-live="polite">{{ cardErrors.cvc }}</div>
                      </div>
                    </div>
                  </div>
                </div>
                <p v-if="selectedFee" class="co-note mt-3 mb-0" role="status">
                  <i class="fas fa-info-circle me-1" aria-hidden="true"></i>{{ mode === 'invoice' ? __('message.co_fee_included', { fee: selectedFee }) : __('message.co_fee_note', { fee: selectedFee }) }}
                </p>
              </fieldset>

              <AppAlert componentName="payment" class="mt-4 mb-0" />
              <button type="button" class="btn btn-primary btn-modern w-100 py-3 mt-3 co-pay-btn"
                      :disabled="!canProceed" :aria-describedby="needsGatewayChoice ? 'proceed-hint' : undefined" @click="proceed">
                <span v-if="placing || busy" class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>
                <i v-else class="fas fa-lock me-2" aria-hidden="true"></i>{{ payLabel }}
              </button>
              <p v-if="renews" class="co-note text-center mt-2 mb-0">{{ __('message.co_renews_note') }}</p>
              <p v-if="needsGatewayChoice" id="proceed-hint" class="co-note text-center mt-2 mb-0">{{ __('message.co_choose_payment_hint') }}</p>
              <p class="co-note text-center mt-3 mb-0">
                <i class="fas fa-shield-alt me-1" aria-hidden="true"></i>{{ isStripe(selectedGateway) ? __('message.co_card_note') : __('message.co_secure_payments') }}
              </p>
            </section>
          </div>

          <!-- Order summary -->
          <div class="col-lg-5 col-xl-4">
            <aside class="co-card co-summary cart-summary" aria-labelledby="sum-h">
              <div class="co-card-header">
                <h2 id="sum-h" class="co-title">{{ __('message.cart_totals') }}</h2>
                <RouterLink v-if="mode === 'cart'" to="/cart" class="co-link">{{ __('message.co_edit_cart') }}</RouterLink>
              </div>
              <div class="co-card-body">
                <!-- Each plan: its period (before and after the offer), then its add-ons -->
                <div v-for="item in summaryItems" :key="item.id" class="cart-sum-item">
                  <div class="fw-semibold text-color-dark text-break">{{ item.name }}<template v-if="item.quantity > 1"> × {{ item.quantity }}</template></div>
                  <div class="co-row">
                    <span>{{ item.line }}</span>
                    <span class="co-amt"><s v-if="item.was" class="cart-sum-was">{{ symbol }}{{ item.was }}</s>{{ symbol }}{{ item.amount }}</span>
                  </div>
                  <div v-for="(extra, i) in item.extras" :key="i" class="co-row">
                    <span>{{ extra.label }}</span>
                    <span v-if="extra.amount" class="co-amt">+{{ symbol }}{{ extra.amount }}</span>
                  </div>
                </div>

                <div aria-live="polite" :aria-busy="loading" :class="{ 'co-busy': loading }" class="co-sum-totals">
                  <!-- Cart mode -->
                  <template v-if="mode === 'cart'">
                    <div class="co-row">
                      <span>{{ __('message.subtotal') }} <span v-if="toNumber(cartStore.taxTotal) > 0 && cartStore.taxLabel" class="co-note">(ex. {{ cartStore.taxLabel }})</span></span>
                      <span class="co-amt">{{ symbol }}{{ cartStore.subtotalExTax }}</span>
                    </div>
                    <div v-if="toNumber(cartStore.couponDiscount) > 0" class="co-row is-discount align-items-center">
                      <span class="d-inline-flex align-items-center gap-1">
                        {{ __('message.coupon') }}: <strong>{{ cartStore.couponCode }}</strong>
                        <button type="button" class="btn btn-sm p-0 px-1 border-0 text-color-grey" :aria-label="`${__('message.remove')} ${cartStore.couponCode}`" @click="removeCoupon">
                          <i class="fas fa-times" aria-hidden="true"></i>
                        </button>
                      </span>
                      <span class="co-amt">−{{ symbol }}{{ cartStore.couponDiscount }}</span>
                    </div>
                    <div v-for="tax in cartStore.taxes" :key="tax.label" class="co-row">
                      <span>{{ tax.rate ? `${tax.label} ${tax.rate}%` : tax.label }}</span>
                      <span class="co-amt">{{ symbol }}{{ tax.amount }}</span>
                    </div>
                    <div v-if="toNumber(cartCreditPreview) > 0" class="co-row is-discount">
                      <span>{{ __('message.co_credit_balance') }}</span>
                      <span class="co-amt">−{{ symbol }}{{ cartCreditPreview }}</span>
                    </div>
                    <div class="co-row is-total">
                      <span>{{ __('message.total') }}</span>
                      <span class="co-amt">{{ symbol }}{{ cartTotalPreview }}</span>
                    </div>
                  </template>

                  <!-- Invoice mode: totals are final -->
                  <template v-else>
                    <div v-if="invSummary.subtotal_ex_tax !== undefined" class="co-row">
                      <span>{{ __('message.subtotal') }} <span v-if="toNumber(invSummary.tax_total) > 0 && invSummary.tax_label" class="co-note">(ex. {{ invSummary.tax_label }})</span></span>
                      <span class="co-amt">{{ symbol }}{{ invSummary.subtotal_ex_tax }}</span>
                    </div>
                    <div v-if="toNumber(invSummary.discount) > 0" class="co-row is-discount">
                      <span>{{ invSummary.coupon_code ? __('message.coupon') + ':' : __('message.discount') }} <strong v-if="invSummary.coupon_code">{{ invSummary.coupon_code }}</strong></span>
                      <span class="co-amt">−{{ symbol }}{{ invSummary.discount }}</span>
                    </div>
                    <div v-for="(tax, i) in (invSummary.taxes || [])" :key="i" class="co-row">
                      <span>{{ tax.rate ? `${tax.label} ${tax.rate}%` : tax.label }}</span>
                      <span class="co-amt">{{ symbol }}{{ tax.amount }}</span>
                    </div>
                    <div v-if="invPaidNumber > 0" class="co-row is-discount">
                      <span>{{ __('message.co_already_paid') }}</span>
                      <span class="co-amt">−{{ symbol }}{{ invPaid }}</span>
                    </div>
                    <div v-if="invCreditAppliedNumber > 0" class="co-row is-discount">
                      <span>{{ __('message.co_credit_balance') }}</span>
                      <span class="co-amt">−{{ symbol }}{{ invCreditApplied }}</span>
                    </div>
                    <div v-if="toNumber(feeAmount) > 0" class="co-row">
                      <span>{{ __('message.processing_fee') }}<template v-if="feePercent"> ({{ feePercent }}%)</template></span>
                      <span class="co-amt">{{ symbol }}{{ feeAmount }}</span>
                    </div>
                    <div class="co-row is-total">
                      <span>{{ __('message.co_total_payable') }}</span>
                      <span class="co-amt">{{ symbol }}{{ payable }}</span>
                    </div>
                  </template>
                </div>

                <!-- Credit balance: all or nothing -->
                <ClientCheckbox v-if="availableCreditNumber > 0 && toNumber(grandTotal) > 0" class="co-credit mt-3" name="use_credit"
                                :modelValue="useCredit" :disabled="loading || busy" @update:modelValue="v => { useCredit = v; onToggleCredit() }">
                  {{ __('message.co_use_credit') }} <span class="co-note d-block">{{ __('message.co_available', { amount: symbol + availableCredit }) }}</span>
                </ClientCheckbox>

                <!-- Coupon (cart only): a link that opens the field; once applied it's a summary row -->
                <div v-if="mode === 'cart' && !cartStore.couponCode && toNumber(cartStore.subtotal) > 0" class="mt-3">
                  <button v-if="!couponOpen" type="button" class="co-link" :aria-expanded="false" aria-controls="coupon-box" @click="openCoupon">
                    {{ __('message.co_have_coupon') }}
                  </button>
                  <div v-else id="coupon-box">
                    <ClientField ref="couponEl" class="co-coupon" name="coupon_code" :label="__('message.coupon_code')" autocomplete="off" :spellcheck="false"
                                 :placeholder="__('message.co_enter_code')" :disabled="couponBusy" :error="couponError"
                                 v-model="couponInput" @update:modelValue="couponError = ''" @keyup.enter="applyCode">
                      <template #append>
                        <button type="button" class="co-coupon-btn" :disabled="!couponInput || couponBusy" @click="applyCode">
                          <span v-if="couponBusy" class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>
                          {{ couponBusy ? __('message.co_applying') : __('message.apply') }}
                        </button>
                      </template>
                    </ClientField>
                  </div>
                </div>

                <p v-if="mode === 'cart' && cartStore.savings" class="cart-saving"><i class="fas fa-tag" aria-hidden="true"></i>{{ __('message.cart_you_save', { amount: symbol + cartStore.savings }) }}</p>
                <p v-if="mode === 'invoice'" class="co-note mt-3 mb-0"><i class="fas fa-lock me-1" aria-hidden="true"></i>{{ __('message.co_invoice_final') }}</p>
              </div>
            </aside>
          </div>
        </div>
      </div>
    </div>

  </div>
</template>

<script setup>
import { ref, computed, watch, nextTick } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useCartStore } from '@/core/stores/cart'
import { useAlertStore } from '@/core/stores/alert'
import http, { parseErrorMessage } from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import { useInvoicePayment } from '@/core/composables/useInvoicePayment'
import ClientField from '@/themes/porto/components/forms/ClientField.vue'
import ClientCheckbox from '@/themes/porto/components/forms/ClientCheckbox.vue'

const baseUrl = useBaseUrl()

const route = useRoute()
const router = useRouter()
const cartStore = useCartStore()
const alertStore = useAlertStore()

// Two modes:
//  - cart    : checkout the current cart ("Continue to payment" creates the invoice, then pays it here)
//  - invoice : pay an existing invoice, /checkout?invoice=ID (also the Pay action on the invoices list)
// Reactive, not a snapshot: the SPA reuses this page from one invoice straight to another.
const invoiceId = computed(() => route.query.invoice ?? null)
const mode = computed(() => (invoiceId.value ? 'invoice' : 'cart'))

const couponInput = ref('')
const couponBusy = ref(false)
const couponError = ref('')
const couponOpen = ref(false)
const couponEl = ref(null)
// Carried in the URL from the cart step into the invoice step
const selectedGateway = ref(route.query.gateway ?? null)
const placing = ref(false)
// Credit is a single yes/no choice: when on, the full available balance applies.
const useCredit = ref(route.query.use_credit === '1')
// Cart mode (new purchase) only — asked via a modal right before submitting.

// Invoice-mode state (populated from pay-init).
const invoiceLoading = ref(false)
const invoice = ref({})
const invItems = ref([])
const invSummary = ref({})
const invGateways = ref([])
const invAmount = ref(0)
const invPaid = ref(0)
// What the server actually used/has on file — invAmount already has credit_applied netted out.
const invCreditApplied = ref(0)
const invAvailableCredit = ref(0)
const invSymbol = ref('')
const invError = ref('')

// Money fields come formatted for display ("3,000.00"): strip separators to compare.
function toNumber(v) {
  return parseFloat(String(v).replace(/,/g, '')) || 0
}

const invPaidNumber = computed(() => toNumber(invPaid.value))
const invCreditAppliedNumber = computed(() => toNumber(invCreditApplied.value))

const loading = computed(() => (mode.value === 'invoice' ? invoiceLoading.value : cartStore.loading))
const symbol = computed(() => (mode.value === 'invoice' ? invSymbol.value : cartStore.currencySymbol))
const gateways = computed(() => (mode.value === 'invoice' ? invGateways.value : cartStore.gateways))
// Invoice mode: the amount due (net of auto-applied credit); cart mode: the cart's grand total.
const grandTotal = computed(() => (mode.value === 'invoice' ? invAmount.value : cartStore.grandTotal))
const availableCredit = computed(() => (mode.value === 'invoice' ? invAvailableCredit.value : cartStore.availableCredit))
const availableCreditNumber = computed(() => toNumber(availableCredit.value))
// Cart mode has no invoice yet: a display-only preview, formatted by the server; the real amount
// is computed once the invoice exists.
const cartCreditPreview = computed(() => (useCredit.value ? cartStore.cart?.credit_preview ?? 0 : 0))
const cartTotalPreview = computed(() => (useCredit.value
  ? cartStore.cart?.grand_total_after_credit ?? cartStore.grandTotal
  : cartStore.grandTotal))
// A gateway is needed only when something is left to charge (credit or a free plan can cover it).
const requiresGateway = computed(() =>
  toNumber(mode.value === 'invoice' ? invAmount.value : cartTotalPreview.value) > 0
)

// The chosen gateway's fee and payable total (invoice mode, from pay-init, net of credit).
const selectedGatewayData = computed(() =>
  invGateways.value.find(g => (g.name || '').toLowerCase() === (selectedGateway.value || '').toLowerCase()) ?? null
)
const feeAmount = computed(() => selectedGatewayData.value?.fee_amount ?? 0)
const feePercent = computed(() => selectedGatewayData.value?.processing_fee ?? 0)
const payable = computed(() => selectedGatewayData.value?.payable ?? invAmount.value)

// The summary's lines, one shape for both modes: name, period line (struck price), add-ons.
const summaryItems = computed(() => {
  if (mode.value === 'invoice') {
    return invItems.value.map(it => ({
      id: it.id,
      name: it.product_name,
      quantity: it.quantity,
      line: __('message.cart_base_plan'),
      amount: it.subtotal,
      was: null,
      extras: (it.extras ?? []).map(e => ({ label: e.quantity > 1 ? `${e.label} × ${e.quantity}` : e.label, amount: null })),
    }))
  }
  return cartStore.items.map(it => {
    const addons = (it.extras ?? []).filter(e => e.quantity > 0).length
    return {
      id: it.id,
      name: it.name,
      quantity: it.quantity,
      line: it.period ? __('message.cart_period_line', { term: it.period }) : __('message.cart_base_plan'),
      amount: it.plan_total,
      was: it.plan_original_total,
      extras: addons ? [{ label: addons === 1 ? __('message.cart_plan_with_addon') : __('message.cart_plan_with_addons', { count: addons }), amount: it.extras_total }] : [],
    }
  })
})

// Invoice status pill (invoice mode).
const statusBadge = computed(() => ({
  success: { label: __('message.paid'), cls: 'text-bg-success' },
  'partially paid': { label: __('message.partially_paid'), cls: 'text-bg-warning' },
}[invoice.value.status] ?? { label: __('message.unpaid'), cls: 'text-bg-warning' }))

// Each method's name and one line under it.
const isStripe = name => (name ?? '').toLowerCase() === 'stripe'
const GATEWAYS = {
  stripe: { title: 'message.co_card', note: 'message.co_gateway_stripe' },
  razorpay: { title: 'message.co_razorpay', note: 'message.co_gateway_razorpay' },
}
const gatewayTitle = name => (GATEWAYS[name.toLowerCase()] ? __(GATEWAYS[name.toLowerCase()].title) : name)
const gatewayNote = name => (GATEWAYS[name.toLowerCase()] ? __(GATEWAYS[name.toLowerCase()].note) : '')

// Processing fee % of the picked gateway (0 = none).
const selectedFee = computed(() => gateways.value.find(g => g.name === selectedGateway.value)?.processing_fee || 0)

// Paying the invoice: card fields inline, Razorpay's window, or credit alone
const {
  busy, showCardForm, card, cardErrors, continuePay, closeCardForm, payStripe, reset: resetPayment,
} = useInvoicePayment({ invoiceId, useCredit, gateway: selectedGateway, amountDue: invAmount, reload: loadInvoice })

const needsGatewayChoice = computed(() => requiresGateway.value && !selectedGateway.value)
const canProceed = computed(() => !placing.value && !busy.value && !loading.value && !couponBusy.value && !needsGatewayChoice.value)

// What the button does next, in its words
const payLabel = computed(() => {
  if (placing.value || busy.value) return __('message.please_wait')
  if (mode.value === 'cart') return requiresGateway.value ? __('message.co_continue_to_payment') : __('message.place_order')
  return requiresGateway.value ? __('message.co_pay_amount', { amount: symbol.value + payable.value }) : __('message.pay_now')
})

const isEmpty = computed(() =>
  mode.value === 'invoice' ? !invoice.value.id : cartStore.items.length === 0
)

// Removing the last item swaps the page for the short "empty" message — bring it into view.
watch(isEmpty, (empty) => { if (empty) window.scrollTo({ top: 0 }) })

// Another method picked while the card fields are open: they belong to the Card option, close them
watch(selectedGateway, () => { if (showCardForm.value) closeCardForm() })

// Re-run whenever the invoice id changes — from the cart into its new invoice, from one invoice
// straight to another, or from an invoice back to plain cart checkout.
// A new cart order renews automatically when its payment method can (cancel any time from the order)
const renews = computed(() => mode.value === 'cart' && cartStore.autoRenewGateways.includes(selectedGateway.value))

const ownPath = route.path
watch(invoiceId, async (id) => {
  // Navigating away also clears ?invoice (before unmount) — don't reload the cart for that.
  if (route.path !== ownPath) return
  selectedGateway.value = route.query.gateway ?? null
  useCredit.value = route.query.use_credit === '1'
  resetPayment()
  if (!id) {
    cartStore.fetchCheckout()
    return
  }
  await loadInvoice()
  // Arrived from "Continue to payment" (or the old pay page's link): start paying at once,
  // and take ?pay off so a reload doesn't start it again
  if (route.query.pay === '1' && invoice.value.id) {
    const { pay, ...query } = route.query
    router.replace({ query })
    continuePay()
  }
}, { immediate: true })

async function loadInvoice() {
  invoiceLoading.value = true
  invError.value = ''
  try {
    const { data } = await http.get(`/invoice/${invoiceId.value}/pay-init`, {
      params: { use_credit: useCredit.value ? 1 : 0 },
    })
    invoice.value = data.data.invoice
    invItems.value = data.data.items
    invSummary.value = data.data.summary ?? {}
    invAmount.value = data.data.amount
    invPaid.value = data.data.paid
    invCreditApplied.value = data.data.credit_applied
    invAvailableCredit.value = data.data.available_credit
    invSymbol.value = data.data.currency_symbol
    invGateways.value = data.data.gateways
  } catch (e) {
    invError.value = parseErrorMessage(e)
  } finally {
    invoiceLoading.value = false
  }
}

// Credit changes the amount due of an invoice (re-read it, and set up the card again);
// for a cart it's carried into the invoice.
function onToggleCredit() {
  if (mode.value !== 'invoice') return
  closeCardForm()
  loadInvoice()
}

// Default to the first available gateway once they load (either mode).
watch(gateways, (gws) => {
  if (gws.length && !selectedGateway.value) selectedGateway.value = gws[0].name
}, { immediate: true })

async function openCoupon() {
  couponOpen.value = true
  await nextTick()
  couponEl.value?.$el.querySelector('input')?.focus()
}

// Errors show under the coupon field, not as a page alert.
async function applyCode() {
  if (!couponInput.value || couponBusy.value) return
  couponBusy.value = true
  couponError.value = ''
  try {
    await cartStore.applyCoupon(couponInput.value.trim())
    couponInput.value = ''
    couponOpen.value = false
    await cartStore.fetchCheckout()
  } catch {
    couponError.value = cartStore.error
  } finally {
    couponBusy.value = false
  }
}

async function removeCoupon() {
  await cartStore.removeCoupon()
  await cartStore.fetchCheckout()
}

// The one button:
//  - cart    : create (or reuse) the invoice, then this page switches to it and starts paying
//  - invoice : card fields open → pay with them; otherwise set the payment up (card fields /
//              Razorpay's window / credit)
function proceed() {
  if ((requiresGateway.value && !selectedGateway.value) || placing.value || busy.value) return
  if (mode.value === 'invoice') {
    if (showCardForm.value) payStripe()
    else continuePay()
    return
  }
  submitOrder()
}

async function submitOrder() {
  placing.value = true
  alertStore.unsetAlert()
  try {
    const { data } = await http.post(`/my-cart/place-order`, {
      // Only used for the auto-renew check there — a free / credit-covered cart may have none
      gateway: selectedGateway.value || null,
      // Renewal is on whenever the method can renew; the line under the button says so
      auto_renew_opt_in: renews.value,
    })
    await router.replace({ path: '/checkout', query: { invoice: data.data.invoice_id, gateway: selectedGateway.value, use_credit: useCredit.value ? '1' : '0', pay: '1' } })
  } catch (e) {
    alertStore.setAlert({ message: parseErrorMessage(e), type: 'danger', component_name: 'payment', duration: 600000 })
  } finally {
    placing.value = false
  }
}
</script>

<style scoped>
.min-w-0 { min-width: 0; }
</style>
