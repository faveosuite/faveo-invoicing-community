<template>
  <!-- One page, like the cart: 1 Billing details, 2 Payment (the chosen method opens below it: card fields
       inline, Razorpay's own window), and the order summary on the side. A cart becomes an invoice on
       "Continue to payment", then this same page pays it (?invoice=ID). -->
  <div class="pb-6">
    <!-- Loading -->
<Skeleton v-if="loading && !summaryItems.length" class="grid items-start gap-5 lg:grid-cols-3">
      <div class="flex flex-col gap-4 lg:col-span-2"><Skeleton v-for="n in 2" :key="n" card title :lines="2" /></div>
      <Skeleton card title :lines="4" />
    </Skeleton>

    <!-- Not loaded: say so, never a total of 0 with a button to pay it -->
    <StatusCard v-else-if="mode === 'cart' && cartLoadError" icon="fas fa-shopping-cart" :text="cartLoadError"
                to="/cart" :linkLabel="__('message.co_back_to_cart')" alt alert />
    <!-- Paid through a signed payment link: the payer has no account pages to go to -->
    <div v-else-if="guestPaid" data-test="guest-paid" class="client-panel-card flex flex-col items-center px-6 py-12 text-center" role="status">
      <mat-icon icon="fas fa-check-circle" class="text-[40px] text-state-ok" />
      <h2 class="m-0 mt-4 text-[18px] leading-6 font-semibold text-ink-1">{{ __('message.co_pay_invoice', { number: invoice.number }) }}</h2>
      <p class="m-0 mt-2 text-sm text-ink-3">{{ __('message.invoice_paid_thank_you') }}</p>
    </div>
    <p v-else-if="guest && (isEmpty || invError)" class="client-panel-card m-0 px-6 py-12 text-center text-sm text-ink-2" role="alert">{{ invError || __('message.err_msg') }}</p>
    <!-- Empty / not found -->
    <StatusCard v-else-if="mode === 'invoice' && (isEmpty || invError)" icon="fas fa-file-invoice" :text="invError || __('message.err_msg')"
                to="/my-invoices" :linkLabel="__('message.back_to_invoices')" alt />
    <StatusCard v-else-if="isEmpty" icon="fas fa-shopping-cart" :title="__('message.cart_empty_title')" :text="__('message.cart_empty_hint')"
                to="/store" :linkLabel="__('message.browse_products')" />

    <!-- Checkout -->
    <template v-else>
      <BackLink v-if="!guest" :to="mode === 'invoice' ? '/my-invoices' : '/cart'" :label="mode === 'invoice' ? __('message.back_to_invoices') : __('message.co_back_to_cart')" />
      <div class="grid items-start gap-5 lg:grid-cols-3">
        <div class="flex min-w-0 flex-col gap-5 lg:col-span-2">
          <!-- 1. Billing details: who the invoice is made out to (tax follows this address) -->
          <section v-if="mode === 'cart' && cartStore.billing" class="client-panel-card" aria-labelledby="bill-h">
            <div :class="stepHead">
              <h2 id="bill-h" :class="stepTitle"><span :class="stepNum" aria-hidden="true">1</span>{{ __('message.co_billing_details') }}</h2>
              <RouterLink to="/my-profile" :class="link">{{ __('message.edit') }}<span class="sr-only"> {{ __('message.co_billing_details') }}</span></RouterLink>
            </div>
            <!-- Label : value rows; the address on one line, as it prints on the invoice -->
            <dl class="m-0 grid grid-cols-[minmax(0,8rem)_1fr] gap-x-4 gap-y-2 text-[13px]">
              <template v-for="row in billingRows" :key="row.label">
                <dt class="text-ink-3">{{ row.label }}</dt>
                <dd class="m-0 min-w-0 break-words text-ink-1">{{ row.value }}</dd>
              </template>
            </dl>
            <output v-if="!cartStore.billing.address.length" class="m-0 mt-3 flex items-start gap-2 text-xs text-ink-3">
              <mat-icon icon="fas fa-info-circle" class="mt-0.5 shrink-0" />{{ __('message.co_billing_missing') }}
            </output>
          </section>

          <!-- 2. Payment -->
          <section class="client-panel-card" aria-labelledby="pay-h">
            <div :class="stepHead">
              <h2 id="pay-h" :class="stepTitle"><span v-if="mode === 'cart' && cartStore.billing" :class="stepNum" aria-hidden="true">2</span>{{ mode === 'invoice' ? __('message.co_pay_invoice', { number: invoice.number }) : __('message.co_payment_method') }}</h2>
              <span v-if="mode === 'invoice'" data-invoice-status class="shrink-0 rounded-full px-2.5 py-0.5 text-[12px] font-semibold" :class="statusBadge.cls">{{ statusBadge.label }}</span>
            </div>

            <p v-if="guest && invoice.date" data-test="guest-invoice" class="m-0 mb-4 text-[13px] text-ink-3">{{ __('message.invoice_dated', { date: formatDate(invoice.date) }) }}</p>

            <!-- Nothing left to charge (free / trial / credit covers it): no method to pick -->
            <p v-if="!requiresGateway" class="m-0 text-[13px] text-ink-3">{{ __('message.co_nothing_to_pay') }}</p>
            <fieldset v-else :disabled="busy || placing || underReview" class="m-0 min-w-0 border-0 p-0">
              <legend class="sr-only">{{ __('message.co_choose_payment') }}</legend>
              <p v-if="!gateways.length" class="m-0 text-[13px] text-ink-3">{{ __('message.no_payment_gateway') }}</p>
              <div class="flex flex-col gap-3">
                <RadioCard v-for="gateway in gateways" :key="gateway.name" v-model="selectedGateway" name="payment_gateway" :value="gateway.name">
                    <span class="min-w-0 flex-1">
                      <span class="block text-sm font-semibold text-ink-1">{{ gatewayTitle(gateway.name) }}</span>
                      <span class="text-xs text-ink-3">{{ gatewayNote(gateway.name) }}</span>
                    </span>
                    <img :src="`${baseUrl}/images/logo/${gateway.name}.png`" alt="" width="100" height="24" class="h-6 w-auto max-w-[100px] shrink-0 object-contain" @error="$event.target.remove()" />

                  <!-- Card fields (Stripe iframes), inside the Card option once the payment is set up -->
                  <template #below><div v-if="selectedGateway === gateway.name && isStripe(gateway.name) && showCardForm" class="grid grid-cols-2 gap-x-3 gap-y-1 border-0 border-t border-solid border-rule-soft p-4">
                    <div v-for="f in CARD_FIELDS" :key="f.key" :class="f.key === 'number' ? 'col-span-2' : 'col-span-1'">
                      <div class="mb-1 flex items-center justify-between gap-2">
                        <!-- Stripe's fields are iframes: the label focuses the field itself -->
                        <label :id="`card-${f.key}-label`" :for="`card-${f.key}`" class="client-auth-label !mb-0" @click="card.focus(f.key)">{{ __(f.label) }}</label>
                        <span v-if="f.key === 'number'" class="flex gap-1">
                          <img v-for="brand in CARD_BRANDS" :key="brand.file" :src="`${baseUrl}/images/logo/cards/${brand.file}.svg`" :alt="brand.name" height="20" width="30">
                        </span>
                      </div>
                      <div :id="`card-${f.key}`" class="rounded-[4px] border border-solid bg-white px-3 py-3"
                           :class="cardErrors[f.key] ? 'border-state-bad' : 'border-portal-input'"></div>
                      <div class="min-h-5 text-xs text-state-bad-ink" aria-live="polite">{{ cardErrors[f.key] }}</div>
                    </div>
                  </div></template>
                </RadioCard>
              </div>
              <output v-if="selectedFee" class="m-0 mt-3 flex items-start gap-2 text-xs text-ink-3">
                <mat-icon icon="fas fa-info-circle" class="mt-0.5 shrink-0" />{{ mode === 'invoice' ? __('message.co_fee_included', { fee: selectedFee }) : __('message.co_fee_note', { fee: selectedFee }) }}
              </output>
            </fieldset>

            <div class="mt-4"><alert componentName="payment" /></div>
            <!-- What renews and when, before paying -->
            <div v-if="renewLines" data-renews-note class="mt-3 flex items-start gap-2.5 rounded-lg border border-solid border-rule-soft bg-white px-3.5 py-3 text-[13px] text-ink-2">
              <mat-icon icon="fas fa-info-circle" class="mt-0.5 shrink-0 text-ink-3" />
              <div>
                <p v-for="r in renewLines" :key="r.product + r.date" class="m-0">{{ __('message.co_auto_renews_on', { product: r.product, date: formatDate(r.date) }) }}</p>
                <p class="m-0 mt-1 text-ink-3">{{ __('message.co_auto_renew_off_any_time') }}</p>
              </div>
            </div>
            <button type="button" data-pay class="client-btn mt-3 !h-12 w-full !text-[16px]"
                    :disabled="!canProceed" :aria-describedby="needsGatewayChoice ? 'proceed-hint' : undefined" @click="proceed">
              <mat-icon :icon="placing || busy ? 'fas fa-circle-notch fa-spin' : 'fas fa-lock'" />{{ payLabel }}
            </button>
            <p v-if="needsGatewayChoice" id="proceed-hint" :class="[note, 'mt-2']">{{ __('message.co_choose_payment_hint') }}</p>
          </section>
        </div>

        <!-- Order summary -->
        <OrderSummary :items="summaryItems" :symbol="symbol" :busy="loading"
                      :savings="mode === 'cart' ? cartStore.savings : null">
          <template v-if="mode === 'cart'" #action>
            <RouterLink to="/cart" :class="link">{{ __('message.co_edit_cart') }}</RouterLink>
          </template>

          <div aria-live="polite">
            <!-- Cart mode -->
            <template v-if="mode === 'cart'">
              <SummaryRow :amount="symbol + cartStore.subtotalExTax">
                {{ __('message.subtotal') }} <span v-if="toNumber(cartStore.taxTotal) > 0 && cartStore.taxLabel" class="text-xs text-ink-3">(ex. {{ cartStore.taxLabel }})</span>
              </SummaryRow>
              <SummaryRow v-if="toNumber(cartStore.couponDiscount) > 0" kind="discount" :amount="`−${symbol}${cartStore.couponDiscount}`">
                <span class="inline-flex items-center gap-1">
                  {{ __('message.coupon') }}: <strong>{{ cartStore.couponCode }}</strong>
                  <button type="button" data-remove-coupon class="flex size-5 cursor-pointer items-center justify-center rounded border-0 bg-transparent p-0 text-ink-3 hover:text-state-bad"
                          :aria-label="`${__('message.remove')} ${cartStore.couponCode}`" @click="removeCoupon">
                    <mat-icon icon="fas fa-times" />
                  </button>
                </span>
              </SummaryRow>
              <SummaryRow v-for="tax in cartStore.taxes" :key="tax.label" :amount="symbol + tax.amount">{{ taxLabel(tax) }}</SummaryRow>
              <SummaryRow v-if="toNumber(cartCreditPreview) > 0" kind="discount" :amount="`−${symbol}${cartCreditPreview}`">{{ __('message.co_credit_balance') }}</SummaryRow>
              <SummaryRow kind="total" :amount="symbol + cartTotalPreview">{{ __('message.total') }}</SummaryRow>
            </template>

            <!-- Invoice mode: totals are final -->
            <template v-else>
              <SummaryRow v-if="invSummary.subtotal_ex_tax !== undefined" :amount="symbol + invSummary.subtotal_ex_tax">
                {{ __('message.subtotal') }} <span v-if="toNumber(invSummary.tax_total) > 0 && invSummary.tax_label" class="text-xs text-ink-3">(ex. {{ invSummary.tax_label }})</span>
              </SummaryRow>
              <SummaryRow v-if="toNumber(invSummary.discount) > 0" kind="discount" :amount="`−${symbol}${invSummary.discount}`">
                {{ invSummary.coupon_code ? __('message.coupon') + ':' : __('message.discount') }} <strong v-if="invSummary.coupon_code">{{ invSummary.coupon_code }}</strong>
              </SummaryRow>
              <SummaryRow v-for="(tax, i) in (invSummary.taxes || [])" :key="i" :amount="symbol + tax.amount">{{ taxLabel(tax) }}</SummaryRow>
              <SummaryRow v-if="invPaidNumber > 0" kind="discount" :amount="`−${symbol}${invPaid}`">{{ __('message.co_already_paid') }}</SummaryRow>
              <SummaryRow v-if="invCreditAppliedNumber > 0" kind="discount" :amount="`−${symbol}${invCreditApplied}`">{{ __('message.co_credit_balance') }}</SummaryRow>
              <SummaryRow v-if="toNumber(feeAmount) > 0" :amount="symbol + feeAmount">
                {{ __('message.processing_fee') }}<template v-if="feePercent"> ({{ feePercent }}%)</template>
              </SummaryRow>
              <SummaryRow kind="total" :amount="symbol + payable">{{ __('message.co_total_payable') }}</SummaryRow>
            </template>
          </div>

          <!-- Credit balance: all or nothing -->
          <ClientCheckbox v-if="availableCreditNumber > 0 && toNumber(grandTotal) > 0" class="!mb-0 mt-3" name="use_credit"
                          :modelValue="useCredit" :disabled="loading || busy || underReview" @update:modelValue="v => { useCredit = v; onToggleCredit() }">
            {{ __('message.co_use_credit') }} <span class="block text-xs text-ink-3">{{ __('message.co_available', { amount: symbol + availableCredit }) }}</span>
          </ClientCheckbox>

          <!-- Coupon (cart only): the link stays and toggles the field below it; once applied it's a summary row -->
          <div v-if="mode === 'cart' && !cartStore.couponCode && toNumber(cartStore.subtotal) > 0" class="mt-3 border-0 border-t border-solid border-rule-soft pt-3">
            <button type="button" class="flex w-full cursor-pointer items-center gap-2 border-0 bg-transparent p-0 text-start text-[13px] font-medium text-portal-header"
                    :aria-expanded="couponOpen ? 'true' : 'false'" aria-controls="coupon-box" @click="toggleCoupon">
              <mat-icon icon="fas fa-tag" />
              <span class="flex-1">{{ __('message.co_have_coupon') }}</span>
            </button>
            <div v-if="couponOpen" id="coupon-box" class="mt-3">
              <ClientField ref="couponEl" class="!mb-0" name="coupon_code" :ariaLabel="__('message.coupon_code')" autocomplete="off" :spellcheck="false"
                           :placeholder="__('message.co_enter_code')" :disabled="couponBusy" :error="couponError"
                           v-model="couponInput" @update:modelValue="couponError = ''" @keyup.enter="applyCode">
                <template #append>
                  <button type="button" class="client-btn ms-2 !h-auto shrink-0 !px-4" :disabled="!couponInput || couponBusy" @click="applyCode">
                    <mat-icon v-if="couponBusy" icon="fas fa-circle-notch fa-spin" />
                    {{ couponBusy ? __('message.co_applying') : __('message.apply') }}
                  </button>
                </template>
              </ClientField>
            </div>
          </div>

          <template v-if="mode === 'invoice'" #footer>
            <p class="m-0 mt-3 flex items-center gap-1.5 text-xs text-ink-3"><mat-icon icon="fas fa-lock" />{{ __('message.co_invoice_final') }}</p>
          </template>
        </OrderSummary>
      </div>
    </template>
  </div>
</template>

<script setup>
import RadioCard from '@/themes/client/components/form/RadioCard.vue'
import Skeleton from '@/pages/client/components/Skeleton.vue'
import { ref, computed, watch, nextTick } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useCartStore } from '@/core/stores/cart'
import { useAlertStore } from '@/core/stores/alert'
import http, { parseErrorMessage } from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import { useInvoicePayment } from '@/core/composables/useInvoicePayment'
import { useDateTime } from '@/core/composables/useDateTime'
import ClientField from '@/themes/client/components/form/ClientField.vue'
import ClientCheckbox from '@/themes/client/components/form/ClientCheckbox.vue'
import BackLink from '../cart/components/BackLink.vue'
import OrderSummary from '../cart/components/OrderSummary.vue'
import StatusCard from '../cart/components/StatusCard.vue'
import SummaryRow from '../cart/components/SummaryRow.vue'
import { cartSummaryLine } from '../cart/components/useCartLine'

// guest: { invoiceId, params: { link, expires, signature } } when opened from a signed payment link
// (GuestInvoicePayPage). The link stands in for the login, and the client's credit is never offered.
const props = defineProps({ guest: { type: Object, default: null } })
const guestPaid = ref(false)

const baseUrl = useBaseUrl()

const route = useRoute()
const router = useRouter()
const cartStore = useCartStore()
const alertStore = useAlertStore()

// Two modes:
//  - cart    : checkout the current cart ("Continue to payment" creates the invoice, then pays it here)
//  - invoice : pay an existing invoice, /checkout?invoice=ID (also the Pay action on the invoices list)
// Reactive, not a snapshot: the SPA reuses this page from one invoice straight to another.
const invoiceId = computed(() => props.guest?.invoiceId ?? route.query.invoice ?? null)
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
const wantsCredit = () => !props.guest && route.query.use_credit === '1'
const useCredit = ref(wantsCredit())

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
// Paying this invoice turns auto-renewal on: { date } it renews (or null), from the server
const invAutoRenew = ref(null)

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
  return cartStore.items.map(cartSummaryLine)
})

// Invoice status pill (invoice mode).
const statusBadge = computed(() => ({
  success: { label: __('message.paid'), cls: 'bg-state-ok-bg text-state-ok-ink' },
  'partially paid': { label: __('message.partially_paid'), cls: 'bg-state-warn-bg text-state-warn-ink' },
}[invoice.value.status] ?? { label: __('message.unpaid'), cls: 'bg-state-warn-bg text-state-warn-ink' }))

// Billing details as label / value rows (the address on one line, as it prints on the invoice)
const billingRows = computed(() => {
  const b = cartStore.billing ?? {}
  return [
    { label: __('message.name'), value: b.name },
    { label: __('message.company'), value: b.company },
    { label: __('message.address'), value: (b.address ?? []).join(', ') },
    { label: __('message.email'), value: b.email },
    { label: __('message.gstin'), value: b.gstin },
  ].filter((row, i) => i === 0 || row.value)
})

const taxLabel = tax => (tax.rate ? `${tax.label} ${tax.rate}%` : tax.label)

// Stripe's three card fields: the payment code mounts into #card-number / #card-expiry / #card-cvc
const CARD_FIELDS = [
  { key: 'number', label: 'message.card_number' },
  { key: 'expiry', label: 'message.expiry_date' },
  { key: 'cvc', label: 'message.cvc' },
]
const CARD_BRANDS = [{ file: 'visa', name: 'Visa' }, { file: 'mastercard', name: 'Mastercard' }, { file: 'amex', name: 'American Express' }]

// Shared looks of the step cards
const stepHead = 'mb-4 flex items-center justify-between gap-3'
// no title margin of its own: stepHead spaces the row, and the Edit link centres on the title
const stepTitle = 'client-card-title !mb-0'
const stepNum = 'flex size-7 shrink-0 items-center justify-center rounded-full bg-portal-header text-[13px] font-bold text-portal-btn-fg'
const link = 'text-[13px] font-medium text-portal-header no-underline hover:underline'
const note = 'm-0 text-center text-xs text-ink-3'

// Each method's name and one line under it.
const isStripe = name => (name ?? '').toLowerCase() === 'stripe'
const { formatDate } = useDateTime()
const GATEWAYS = {
  stripe: { title: 'message.co_card', note: 'message.co_gateway_stripe' },
  razorpay: { title: 'message.co_razorpay', note: 'message.co_gateway_razorpay' },
}
const gatewayTitle = name => (GATEWAYS[name.toLowerCase()] ? __(GATEWAYS[name.toLowerCase()].title) : name)
const gatewayNote = name => (GATEWAYS[name.toLowerCase()] ? __(GATEWAYS[name.toLowerCase()].note) : '')

// Processing fee % of the picked gateway (0 = none).
const selectedFee = computed(() => gateways.value.find(g => g.name === selectedGateway.value)?.processing_fee || 0)

const guestPayment = computed(() => (props.guest ? { params: props.guest.params, onPaid: () => { guestPaid.value = true } } : null))
// Paying the invoice: card fields inline, Razorpay's window, or credit alone
const {
  busy, underReview, showCardForm, card, cardErrors, continuePay, closeCardForm, payStripe, reset: resetPayment,
} = useInvoicePayment({ invoiceId, useCredit, gateway: selectedGateway, amountDue: invAmount, reload: loadInvoice, guest: guestPayment })

const needsGatewayChoice = computed(() => requiresGateway.value && !selectedGateway.value)
const canProceed = computed(() => !placing.value && !busy.value && !underReview.value && !loading.value && !couponBusy.value && !needsGatewayChoice.value)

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
watch(isEmpty, (empty) => { if (empty) document.getElementById('main-content')?.scrollTo?.({ top: 0 }) })

// The cart's totals come with the checkout request only: without them there is nothing to show or pay
const cartLoadError = computed(() => (cartStore.cart?.grand_total === undefined ? cartStore.error : null))

// Another method picked while the card fields are open: they belong to the Card option, close them
watch(selectedGateway, () => { if (showCardForm.value) closeCardForm() })

// Re-run whenever the invoice id changes — from the cart into its new invoice, from one invoice
// straight to another, or from an invoice back to plain cart checkout.
// A new cart order renews automatically when its payment method can (cancel any time from the order)
const renews = computed(() => mode.value === 'cart' && requiresGateway.value && cartStore.autoRenew.length > 0 && cartStore.autoRenewGateways.includes(selectedGateway.value))
// The lines of the renewal note, null when nothing will renew (credit alone saves no payment method)
const renewLines = computed(() => {
  if (mode.value === 'cart') return renews.value ? cartStore.autoRenew : null
  if (!invAutoRenew.value || !requiresGateway.value) return null
  const { date } = invAutoRenew.value
  return date ? [{ product: invItems.value[0]?.product_name ?? '', date }] : []
})

const ownPath = route.path
// "Continue to payment" was pressed on this page; a link alone never spends the credit balance
let pressedPay = false
watch(invoiceId, async (id) => {
  // Navigating away also clears ?invoice (before unmount) — don't reload the cart for that.
  if (route.path !== ownPath) return
  const pressed = pressedPay
  pressedPay = false
  selectedGateway.value = route.query.gateway ?? null
  useCredit.value = wantsCredit()
  guestPaid.value = false
  resetPayment()
  if (!id) {
    cartStore.fetchCheckout()
    return
  }
  await loadInvoice()
  // Arrived from "Continue to payment" (or the old pay page's link): start paying at once,
  // and take ?pay off so a reload doesn't start it again
  if (route.query.pay === '1' && invoice.value.id && !invError.value) {
    const query = { ...route.query }
    delete query.pay
    router.replace({ query })
    if (pressed || !useCredit.value) continuePay()
  }
}, { immediate: true })

async function loadInvoice() {
  invoiceLoading.value = true
  invError.value = ''
  try {
    const { data } = await http.get(`${props.guest ? '/pay' : ''}/invoice/${invoiceId.value}/pay-init`, {
      params: { ...props.guest?.params, use_credit: useCredit.value ? 1 : 0 },
    })
    invoice.value = data.data.invoice
    invItems.value = data.data.items
    invSummary.value = data.data.summary ?? {}
    invAmount.value = data.data.amount
    invPaid.value = data.data.paid
    invCreditApplied.value = data.data.credit_applied
    invAvailableCredit.value = data.data.available_credit ?? 0
    invSymbol.value = data.data.currency_symbol
    invGateways.value = data.data.gateways
    invAutoRenew.value = data.data.auto_renew ?? null
    if (props.guest && (invoice.value.status === 'success' || toNumber(invAmount.value) <= 0)) guestPaid.value = true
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

// The link opens the field and closes it again (closing drops a half-typed code and its error)
async function toggleCoupon() {
  couponOpen.value = !couponOpen.value
  if (!couponOpen.value) { couponInput.value = ''; couponError.value = ''; return }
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
    pressedPay = true
    await router.replace({ path: '/checkout', query: { invoice: data.data.invoice_id, gateway: selectedGateway.value, use_credit: useCredit.value ? '1' : '0', pay: '1' } })
  } catch (e) {
    alertStore.setAlert({ message: parseErrorMessage(e), type: 'danger', component_name: 'payment', duration: 600000 })
  } finally {
    placing.value = false
  }
}
</script>
