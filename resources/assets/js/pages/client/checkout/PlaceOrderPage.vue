<template>
  <div class="main shop pb-4">
    <div class="container pt-4">
      <!-- Loading -->
      <div v-if="loading" class="row justify-content-center py-3"><loader /></div>

      <!-- Not found -->
      <div v-else-if="!invoice.id" class="text-center py-6">
        <i class="fas fa-file-invoice fa-3x text-color-grey-lighten mb-3 d-block" aria-hidden="true"></i>
        <p class="text-color-grey mb-0">{{ error || __('message.err_msg') }}</p>
      </div>

      <!-- Guest payment link: invoice already paid (now or before) -->
      <div v-else-if="guestPaid" class="text-center py-6" data-test="guest-paid">
        <i class="fas fa-check-circle fa-3x text-success mb-3 d-block" aria-hidden="true"></i>
        <p class="text-color-dark text-4 mb-1">{{ __('message.invoice_paid_thank_you') }}</p>
        <p class="text-color-grey mb-0">{{ invoice.number }}</p>
      </div>

      <div v-else class="row pb-4 mb-5">

        <!-- Items -->
        <div class="col-lg-7 mb-4 mb-lg-0">
          <!-- Guest link: say which invoice is being paid -->
          <p v-if="guest" class="text-color-dark text-4 font-weight-semi-bold mb-3" data-test="guest-invoice">
            {{ invoice.date ? __('message.invoice_dated', { number: invoice.number, date: formatInvoiceDate(invoice.date) }) : invoice.number }}
          </p>
          <div class="table-responsive">
            <table class="shop_table cart">
              <thead>
                <tr class="text-color-dark">
                  <th class="product-thumbnail" style="width:15%">&nbsp;</th>
                  <th class="product-name text-uppercase" style="width:35%">{{ __('message.product') }}</th>
                  <th class="product-quantity text-uppercase" style="width:15%">{{ __('message.quantity') }}</th>
                  <th class="product-quantity text-uppercase" style="width:20%">{{ __('message.agents') }}</th>
                  <th class="product-subtotal text-uppercase text-end" style="width:15%">{{ __('message.total') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="it in items" :key="it.id" class="cart_table_item">
                  <td class="product-thumbnail">
                    <span class="product-thumbnail-image d-inline-block">
                      <img v-if="it.image" :src="it.image" alt="" width="90" height="90" class="img-fluid" />
                      <span v-else class="d-inline-flex align-items-center justify-content-center bg-light product-placeholder">
                        <i class="fas fa-box text-color-grey fa-2x" aria-hidden="true"></i>
                      </span>
                    </span>
                  </td>
                  <td class="product-name"><span class="font-weight-semi-bold text-color-dark">{{ it.product_name }}</span></td>
                  <td class="product-quantity"><span class="text-color-dark">{{ it.quantity }}</span></td>
                  <td class="product-quantity"><span class="text-color-grey">{{ it.agents ? it.agents : __('message.unlimited_agents') }}</span></td>
                  <td class="product-subtotal text-end">
                    <span class="amount text-color-dark font-weight-bold text-4">{{ symbol }}{{ it.subtotal }}</span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Order summary + payment -->
        <div class="col-lg-5 position-relative">
          <div class="card border-width-3 border-radius-0">
            <div class="card-body">
              <h4 class="font-weight-bold text-uppercase text-4 mb-0 pb-3 border-bottom">{{ __('message.your_order') }}</h4>

              <div v-if="summary.subtotal_ex_tax !== undefined" class="d-flex justify-content-between py-3 border-bottom">
                <strong class="text-color-dark">
                  {{ __('message.sub_total') }}
                  <small v-if="toNumber(summary.tax_total) > 0 && summary.tax_label" class="text-color-grey fw-normal">(ex. {{ summary.tax_label }})</small>
                </strong>
                <span class="amount font-weight-medium">{{ symbol }}{{ summary.subtotal_ex_tax }}</span>
              </div>

              <div v-for="(t, i) in (summary.taxes || [])" :key="i" class="d-flex justify-content-between py-3 border-bottom">
                <strong class="text-color-dark">{{ t.label }}<span v-if="t.rate" class="text-color-grey fw-normal"> ({{ t.rate }}%)</span></strong>
                <span class="amount font-weight-medium">{{ symbol }}{{ t.amount }}</span>
              </div>

              <div v-if="toNumber(summary.discount) > 0" class="d-flex justify-content-between py-3 border-bottom">
                <strong class="text-color-dark">{{ summary.coupon_code ? __('message.coupon') : __('message.discount') }}<span v-if="summary.coupon_code" class="text-color-grey fw-normal"> : {{ summary.coupon_code }}</span></strong>
                <span class="amount text-success">−{{ symbol }}{{ summary.discount }}</span>
              </div>

              <div v-if="paidAmountNumber > 0" class="d-flex justify-content-between py-3 border-bottom">
                <strong class="text-color-dark">{{ __('message.credit_applied') }}</strong>
                <span class="amount text-success">−{{ symbol }}{{ paidAmount }}</span>
              </div>

              <div v-if="creditAppliedNumber > 0" class="d-flex justify-content-between py-3 border-bottom">
                <strong class="text-color-dark">{{ __('message.credit_to_apply') }}</strong>
                <span class="amount text-success">−{{ symbol }}{{ creditApplied }}</span>
              </div>

              <div v-if="toNumber(feeAmount) > 0" class="d-flex justify-content-between py-3 border-bottom">
                <strong class="text-color-dark">{{ __('message.processing_fee') }}<span v-if="feePercent" class="text-color-grey fw-normal"> ({{ feePercent }}%)</span></strong>
                <span class="amount font-weight-medium">{{ symbol }}{{ feeAmount }}</span>
              </div>

              <div class="d-flex justify-content-between py-3 border-bottom">
                <strong class="text-color-dark text-4">{{ __('message.total') }}</strong>
                <strong class="text-color-dark text-4">{{ symbol }}{{ payable }}</strong>
              </div>

              <!-- Guest link: there is no checkout step before this page, so the gateway is chosen here -->
              <div v-if="guest && amountDueNumber > 0 && gateways.length > 1" class="pt-3 border-bottom" data-test="guest-gateways">
                <strong class="d-block text-color-dark text-uppercase mb-3">{{ __('message.payment_methods') }}</strong>
                <div v-for="gateway in gateways" :key="gateway.name" class="mb-3">
                  <label class="d-flex align-items-center mb-0 clickable" :for="`gw_${gateway.name}`">
                    <input :id="`gw_${gateway.name}`" v-model="selectedGateway" type="radio"
                           class="me-2" name="payment_gateway" :value="gateway.name" />
                    <img :src="`${baseUrl}/images/logo/${gateway.name}.png`" :alt="gateway.name" height="22"
                         @error="onLogoError($event, gateway.name)" />
                  </label>
                  <p v-if="selectedGateway === gateway.name && gateway.processing_fee"
                     class="text-color-grey text-2 mt-2 mb-0 ms-4">
                    {{ __('message.processing_fee_note', { fee: gateway.processing_fee }) }}
                  </p>
                </div>
              </div>

              <div class="py-3">
                <button type="button"
                        class="btn btn-dark btn-modern w-100 text-uppercase border-radius-0 text-3 py-3"
                        :disabled="busy || (amountDueNumber > 0 && !selectedGateway)"
                        @click="continuePay">
                  {{ busy ? __('message.please_wait') : __('message.pay_now') }}
                  <i v-if="!busy" class="fas fa-arrow-right ms-2" aria-hidden="true"></i>
                </button>
              </div>
            </div>
          </div>
        </div>

      </div>
    </div>
  </div>

  <!-- Stripe card modal (custom card fields) -->
  <AppModal
    :showModal="showStripeModal"
    :onClose="onStripeModalClose"
    :showCloseBtn="false"
    :showControls="false"
    classname="modal-md"
  >
    <template #title>
      <div class="d-flex align-items-center justify-content-between w-100 me-3">
        <h5 class="modal-title fw-bold">{{ __('message.enter_card_details') }}</h5>
        <div class="d-flex gap-1">
          <img :src="`${baseUrl}/images/logo/cards/visa.svg`" alt="Visa" height="20" width="30">
          <img :src="`${baseUrl}/images/logo/cards/mastercard.svg`" alt="Mastercard" height="20" width="30">
          <img :src="`${baseUrl}/images/logo/cards/amex.svg`" alt="American Express" height="20" width="30">
        </div>
      </div>
    </template>

    <template #fields>
      <div class="px-2 pb-3">
        <AppAlert componentName="stripe-modal" />

        <!-- Card Number -->
        <div class="mb-4">
          <label id="card-number-label" for="card-number" class="form-label mb-1" @click="focusCard('number')">{{ __('message.card_number') }}</label>
          <div id="card-number" class="form-control h-auto py-3" :class="{ 'is-invalid': cardErrors.number }"></div>
          <div class="invalid-feedback d-block" aria-live="polite">{{ cardErrors.number }}</div>
        </div>

        <!-- Expiry + CVC -->
        <div class="row g-3 mb-4">
          <div class="col-6">
            <label id="card-expiry-label" for="card-expiry" class="form-label mb-1" @click="focusCard('expiry')">{{ __('message.expiry_date') }}</label>
            <div id="card-expiry" class="form-control h-auto py-3" :class="{ 'is-invalid': cardErrors.expiry }"></div>
            <div class="invalid-feedback d-block" aria-live="polite">{{ cardErrors.expiry }}</div>
          </div>
          <div class="col-6">
            <label id="card-cvc-label" for="card-cvc" class="form-label mb-1" @click="focusCard('cvc')">{{ __('message.cvc') }}</label>
            <div id="card-cvc" class="form-control h-auto py-3" :class="{ 'is-invalid': cardErrors.cvc }"></div>
            <div class="invalid-feedback d-block" aria-live="polite">{{ cardErrors.cvc }}</div>
          </div>
        </div>

        <!-- Total row -->
        <div class="d-flex justify-content-between align-items-center border rounded px-2 py-2 mb-3">
          <span class="fw-bold text-color-dark">{{ __('message.total') }}</span>
          <span class="fw-bold text-color-dark">{{ symbol }}{{ payable }}</span>
        </div>

        <!-- Pay Now button -->
        <button class="btn btn-primary w-100 py-2 fw-bold text-uppercase"
                :disabled="busy" @click="payStripe">
          {{ busy ? __('message.please_wait') : __('message.pay_now') }}
        </button>

      </div>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, reactive, computed, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAlertStore } from '@/core/stores/alert'
import { useLoaderStore } from '@/core/stores/loader'
import { useCartStore } from '@/core/stores/cart'
import http, { parseErrorMessage } from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { useBaseUrl } from '@/core/composables/useBaseUrl'

// guest: { invoiceId, params: { link, expires, signature } } when the page is opened from a
// signed guest payment link (GuestInvoicePayPage). The invoice is then paid through the
// pay/invoice/{id}/* endpoints, without login and without the client's credit balance.
const props = defineProps({
  guest: { type: Object, default: null },
})

const route = useRoute()
const baseUrl = useBaseUrl()
const router = useRouter()
// Reactive (not a one-time snapshot) because the SPA reuses this component
// instance when navigating from one invoice's pay page straight to another's
// — without that, the page would keep showing the first invoice forever.
const invoiceId = computed(() => props.guest?.invoiceId ?? route.query.invoice)
const apiBase = computed(() => props.guest ? `/pay/invoice/${invoiceId.value}` : `/invoice/${invoiceId.value}`)
const guestParams = computed(() => props.guest?.params ?? {})
const guestPaid = ref(false)

const alertStore = useAlertStore()
const loaderStore = useLoaderStore()
const cartStore = useCartStore()

const loading = ref(true)
const busy = ref(false)
const error = ref('')
const showStripeModal = ref(false)

const invoice = ref({})
const items = ref([])
const summary = ref({})
const gateways = ref([])
const amountDue = ref(0)
const paidAmount = ref(0)
// Whether to use credit was already decided on the checkout page — this page
// only carries that choice through, it doesn't offer the toggle itself.
const useCredit = ref(!props.guest && route.query.use_credit === '1')
// credit_applied is what the server actually used, for display only.
const creditApplied = ref(0)
const symbol = ref('')
const selectedGateway = ref(route.query.gateway ?? null)

// Money fields from the backend are currency-formatted for display (e.g. "3,000.00")
// — strip thousands separators before treating them as numbers.
// Invoice date for the guest heading, in the visitor's locale ("1 Dec 2026"); raw text if unparsable.
function formatInvoiceDate(value) {
  const text = String(value ?? '')
  const parsed = new Date(/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(text) ? `${text.replace(' ', 'T')}Z` : text)
  return Number.isNaN(parsed.getTime())
    ? text
    : parsed.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric', timeZone: 'UTC' })
}

// Gateway logo missing: show its name instead.
function onLogoError(event, name) {
  const span = document.createElement('span')
  span.className = 'font-weight-bold text-color-dark'
  span.textContent = name
  event.target.replaceWith(span)
}

function toNumber(v) {
  return parseFloat(String(v).replace(/,/g, '')) || 0
}

const paidAmountNumber = computed(() => toNumber(paidAmount.value))
const creditAppliedNumber = computed(() => toNumber(creditApplied.value))
const amountDueNumber = computed(() => toNumber(amountDue.value))

// Processing fee + payable total for the chosen gateway (from payInit) — already
// computed server-side net of any auto-applied credit.
const selectedGatewayData = computed(() =>
  gateways.value.find(g => (g.name || '').toLowerCase() === (selectedGateway.value || '').toLowerCase()) ?? null
)
const feeAmount = computed(() => selectedGatewayData.value?.fee_amount ?? 0)
const feePercent = computed(() => selectedGatewayData.value?.processing_fee ?? 0)
const payable = computed(() => selectedGatewayData.value?.payable ?? amountDue.value)

const cardErrors = reactive({ number: '', expiry: '', cvc: '' })
const cardComplete = reactive({ number: false, expiry: false, cvc: false })

let stripe = null
let cardNumber = null
let cardFields = {}
let clientSecret = null
let paymentIntentId = null


function loadScript(src) {
  return new Promise((resolve, reject) => {
    if (document.querySelector(`script[src="${src}"]`)) return resolve()
    const s = document.createElement('script')
    s.src = src
    s.onload = resolve
    s.onerror = () => reject(new Error('Failed to load ' + src))
    document.head.appendChild(s)
  })
}

async function refreshPayInit() {
  const { data } = await http.get(`${apiBase.value}/pay-init`, {
    params: { ...guestParams.value, use_credit: useCredit.value ? 1 : 0 },
  })
  invoice.value = data.data.invoice
  items.value = data.data.items
  summary.value = data.data.summary ?? {}
  amountDue.value = data.data.amount
  paidAmount.value = data.data.paid
  creditApplied.value = data.data.credit_applied
  symbol.value = data.data.currency_symbol
  gateways.value = data.data.gateways
  if (!selectedGateway.value && gateways.value.length) selectedGateway.value = gateways.value[0].name
  if (props.guest && (String(invoice.value.status).toLowerCase() === 'success' || amountDueNumber.value <= 0)) guestPaid.value = true
}

// Re-run whenever the invoice id changes — including switching from one
// invoice's pay page straight to another's without a full page reload.
watch(invoiceId, async (id) => {
  selectedGateway.value = route.query.gateway ?? null
  useCredit.value = !props.guest && route.query.use_credit === '1'
  guestPaid.value = false
  clientSecret = null
  paymentIntentId = null
  if (!id) { loading.value = false; error.value = __('message.err_msg'); return }
  loading.value = true
  error.value = ''
  try {
    await refreshPayInit()
  } catch (e) {
    error.value = parseErrorMessage(e)
  } finally {
    loading.value = false
  }
}, { immediate: true })

async function continuePay() {
  if (busy.value) return
  busy.value = true
  alertStore.unsetAlert()
  try {
    // Credit alone covers it (server already reflects this in amountDue): pay
    // it off directly, no gateway involved at all.
    if (amountDueNumber.value <= 0 && !props.guest) {
      const { data } = await http.post(`${apiBase.value}/apply-credit`)
      if (data.data?.paid_in_full) { onPaid(); return }
      await refreshPayInit()
      return
    }

    if (!selectedGateway.value) return
    if (selectedGateway.value.toLowerCase() === 'razorpay') {
      const { data } = await http.post(`${apiBase.value}/razorpay/order`, { ...guestParams.value, use_credit: useCredit.value })
      await payRazorpay(data.data.razorpay)
    } else {
      await openStripeModal()
    }
  } catch (e) {
    alertStore.setAlert({ message: parseErrorMessage(e), type: 'danger', component_name: 'client-page' })
  } finally {
    busy.value = false
  }
}

function bindStripeField(element, key) {
  element.on('change', (e) => {
    cardErrors[key] = e.error ? e.error.message : ''
    cardComplete[key] = e.complete
  })
}

// Create a PaymentIntent for the invoice, then mount our own card fields. The
// card data is confirmed straight to Stripe (confirmCardPayment) — never our server.
async function openStripeModal() {
  const { data } = await http.post(`${apiBase.value}/stripe/session`, { ...guestParams.value, use_credit: useCredit.value })
  clientSecret = data.data.client_secret
  paymentIntentId = data.data.payment_intent_id

  // An earlier (idempotent) attempt may have already completed this intent —
  // don't show the card form again, just verify + fulfil server-side.
  if (data.data.status === 'succeeded') {
    await finalizeStripe()
    return
  }

  await loadScript('https://js.stripe.com/v3/')
  stripe = globalThis.Stripe(data.data.publishable_key)
  const elements = stripe.elements()

  // Reset state from any previous open
  Object.assign(cardErrors, { number: '', expiry: '', cvc: '' })
  Object.assign(cardComplete, { number: false, expiry: false, cvc: false })

  showStripeModal.value = true

  // Wait one tick for teleported DOM to render
  await new Promise(r => setTimeout(r, 100))

  const stripeStyle = {
    base: {
      fontSize: '15px',
      color: '#32325d',
      fontFamily: 'inherit',
      '::placeholder': { color: '#aab7c4' },
    },
    invalid: { color: '#dc3545' },
  }

  cardNumber = elements.create('cardNumber', { showIcon: true, style: stripeStyle })
  const cardExpiry = elements.create('cardExpiry', { style: stripeStyle })
  const cardCvc = elements.create('cardCvc', { style: stripeStyle })

  cardNumber.mount('#card-number')
  cardExpiry.mount('#card-expiry')
  cardCvc.mount('#card-cvc')

  cardFields = { number: cardNumber, expiry: cardExpiry, cvc: cardCvc }
  bindStripeField(cardNumber, 'number')
  bindStripeField(cardExpiry, 'expiry')
  bindStripeField(cardCvc, 'cvc')
}

// Stripe fields are iframes, so a <label for> can't target them — focus the element instead.
function focusCard(key) {
  cardFields[key]?.focus()
}

function onStripeModalClose() {
  showStripeModal.value = false
  busy.value = false
  alertStore.unsetAlert()
}

async function payStripe() {
  if (busy.value) return

  // Trigger validation on any untouched empty fields
  if (!cardComplete.number) cardErrors.number = cardErrors.number || __('message.card_number_required')
  if (!cardComplete.expiry) cardErrors.expiry = cardErrors.expiry || __('message.expiry_required')
  if (!cardComplete.cvc) cardErrors.cvc = cardErrors.cvc || __('message.cvc_required')
  const firstInvalid = ['number', 'expiry', 'cvc'].find(k => !cardComplete[k])
  if (firstInvalid) { focusCard(firstInvalid); return }

  busy.value = true
  alertStore.unsetAlert()
  try {
    // Confirm the card against the PaymentIntent. Stripe handles 3D Secure here.
    const { paymentIntent, error: confirmError } = await stripe.confirmCardPayment(clientSecret, {
      payment_method: { card: cardNumber },
    })

    if (confirmError) {
      // The intent was already completed by a previous attempt — don't show an
      // error, just verify + fulfil (the server confirm is idempotent).
      if (confirmError.code === 'payment_intent_unexpected_state' || confirmError.payment_intent?.status === 'succeeded') {
        await finalizeStripe()
        return
      }
      alertStore.setAlert({ message: confirmError.message, type: 'danger', component_name: 'stripe-modal' })
      busy.value = false
      return
    }

    if (paymentIntent && paymentIntent.status === 'succeeded') {
      await finalizeStripe()
    } else {
      alertStore.setAlert({ message: __('message.err_msg'), type: 'danger', component_name: 'stripe-modal' })
      busy.value = false
    }
  } catch (e) {
    alertStore.setAlert({ message: parseErrorMessage(e), type: 'danger', component_name: 'stripe-modal' })
    busy.value = false
  }
}

// Authoritatively verify the PaymentIntent + fulfil the invoice server-side.
// Idempotent: safe to call for an intent a prior attempt already completed.
async function finalizeStripe() {
  loaderStore.startLoader('pay-verify')
  try {
    const { data } = await http.post(`${apiBase.value}/stripe/confirm`, { ...guestParams.value, payment_intent: paymentIntentId })
    if (data?.success) {
      showStripeModal.value = false
      onPaid()
    } else {
      alertStore.setAlert({ message: data?.message ?? __('message.err_msg'), type: 'danger', component_name: 'stripe-modal' })
      busy.value = false
    }
  } catch (e) {
    alertStore.setAlert({ message: parseErrorMessage(e), type: 'danger', component_name: 'stripe-modal' })
    busy.value = false
  } finally {
    loaderStore.stopLoader('pay-verify')
  }
}

async function payRazorpay(config) {
  await loadScript('https://checkout.razorpay.com/v1/checkout.js')
  const options = { ...config }
  options.handler = async (response) => {
    loaderStore.startLoader('pay-verify')
    try {
      const { data } = await http.post(`${apiBase.value}/razorpay/confirm`, {
        ...guestParams.value,
        razorpay_payment_id: response.razorpay_payment_id,
        razorpay_order_id: response.razorpay_order_id,
        razorpay_signature: response.razorpay_signature,
      })
      if (data?.success) {
        onPaid()
      } else {
        alertStore.setAlert({ message: data?.message ?? __('message.err_msg'), type: 'danger', component_name: 'client-page' })
      }
    } catch (e) {
      alertStore.setAlert({ message: parseErrorMessage(e), type: 'danger', component_name: 'client-page' })
    } finally {
      loaderStore.stopLoader('pay-verify')
    }
  }
  options.modal = { ondismiss: () => { busy.value = false } }
  const rzp = new globalThis.Razorpay(options)
  rzp.open()
}

function onPaid() {
  if (props.guest) {
    guestPaid.value = true
    return
  }
  // The server emptied the cart on payment, but this is an in-page navigation — reload it
  // so the navbar count doesn't keep showing what was just bought until a refresh.
  cartStore.fetchCart()
  router.push({ path: '/payment-success', query: { invoice: invoiceId.value } })
}
</script>

<style scoped>
.product-placeholder { width: 90px; height: 90px; }
</style>
