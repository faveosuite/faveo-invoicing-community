<template>
  <div class="mx-auto w-full max-w-[980px]">

    <!-- Nothing renders until config resolves, so neither the form nor the
         disabled message flashes before the real state is known. -->
    <Skeleton v-if="loading" card title :lines="5" />

    <section v-else-if="!paymentsEnabled" class="client-panel-card flex flex-col items-center px-5! py-12! text-center">
      <mat-icon icon="fas fa-lock" class="mb-3 text-[28px] text-ink-4" />
      <h2 class="m-0 mb-2 text-[17px] font-semibold text-ink-1">{{ __('message.op_payments_disabled_title') }}</h2>
      <p class="m-0 text-[14px] text-ink-3">{{ __('message.op_payments_disabled_body') }}</p>
    </section>

    <template v-else>
      <StepProgress :steps="progressSteps" class="mb-6 max-w-[22rem]" />

      <alert componentName="open-payment-form" />
      <alert componentName="open-payment-review" />

      <!-- Steps: form (details + payment), then summary (review), then result. One
           transition wraps all three so out-in plays them one after another. -->
      <Transition mode="out-in" @after-enter="onStepShown"
                  enter-active-class="transition duration-[250ms] ease-out motion-reduce:transition-none"
                  leave-active-class="transition duration-[250ms] ease-in motion-reduce:transition-none"
                  enter-from-class="opacity-0 translate-x-5 rtl:-translate-x-5"
                  leave-to-class="opacity-0 -translate-x-5 rtl:translate-x-5">

        <section v-if="step === 'form'" key="form" class="client-panel-card overflow-hidden p-0!">
          <header class="border-0 border-b border-solid border-rule-soft px-5 py-4">
            <h2 class="client-card-title outline-none" tabindex="-1">{{ __('message.op_payment_details') }}</h2>
            <p class="m-0 mt-0.5 text-[13px] text-ink-3">{{ __('message.op_pay_for', { app: appTitle }) }}</p>
          </header>

          <form class="grid md:grid-cols-[7fr_5fr]" novalidate @submit.prevent="submitForm">

            <!-- Payer + address -->
            <div class="min-w-0 border-0 border-b border-solid border-rule-soft p-5 md:border-e md:border-b-0">
              <h3 :class="sectionLabel">{{ __('message.op_personal_info') }}</h3>

              <ClientField name="name" :label="__('message.full_name')" placeholder="John Doe…" autocomplete="name"
                           v-model="form.name" :error="errors.name" :required="true"
                           @update:modelValue="setFieldError('name', undefined)" />

              <div class="grid gap-x-4 md:grid-cols-2">
                <ClientField name="email" type="email" :label="__('message.email')" placeholder="john@example.com…" autocomplete="email" :spellcheck="false"
                             v-model="form.email" :error="errors.email" :required="true"
                             @update:modelValue="setFieldError('email', undefined)" />
                <phone-with-country-code name="mobile" labelName="mobile" :required="true"
                                         :value="form.mobile" :countryCode="form.mobile_code" :countryIso="form.mobile_iso"
                                         :onChange="(val) => { form.mobile = val; setFieldError('mobile', undefined) }"
                                         @countCode="dialCode => (form.mobile_code = dialCode)"
                                         @countIso="iso => (form.mobile_iso = iso)" />
              </div>

              <ClientField name="company" :label="__('message.company')" placeholder="Acme Inc" autocomplete="organization"
                           v-model="form.company" :error="errors.company" :required="true"
                           @update:modelValue="setFieldError('company', undefined)" />

              <h3 :class="[sectionLabel, 'mt-2']">{{ __('message.billing_address') }}</h3>

              <ClientField name="address" :label="__('message.op_street_address')" placeholder="123 Main Street" autocomplete="street-address"
                           v-model="form.address" :error="errors.address" :required="true"
                           @update:modelValue="setFieldError('address', undefined)" />

              <div class="grid gap-x-4 md:grid-cols-2">
                <ClientField name="city" :label="__('message.city')" placeholder="New York" autocomplete="address-level2"
                             v-model="form.city" :error="errors.city" :required="true"
                             @update:modelValue="setFieldError('city', undefined)" />
                <dynamic-select name="country" :label="__('message.country')" panel="client" :required="true"
                                :apiEndpoint="`${baseUrl}/dependency/countries`" data_key="countries"
                                :value="selectedCountryObj" :onChange="onCountryChange" />
                <dynamic-select name="state" :label="__('message.state')" panel="client" :required="true"
                                :apiEndpoint="selectedCountryObj ? `${baseUrl}/dependency/states` : null" data_key="states"
                                :apiParameters="selectedCountryObj ? { country: selectedCountryObj.code } : {}"
                                :value="selectedStateObj" :onChange="onStateChange"
                                :disabled="!selectedCountryObj" />
                <ClientField name="zip" :label="__('message.op_zip_code')" placeholder="10001" autocomplete="postal-code"
                             v-model="form.zip" :error="errors.zip" :required="true"
                             @update:modelValue="setFieldError('zip', undefined)" />
              </div>
            </div>

            <!-- Payment -->
            <div class="flex min-w-0 flex-col bg-page p-5">
              <h3 :class="sectionLabel">{{ __('message.op_payment_info') }}</h3>

              <ClientField name="amount" type="text" inputmode="decimal" autocomplete="off" :label="__('message.amount')" placeholder="0.00…"
                           v-model="form.amount" :error="errors.amount" :required="true"
                           @update:modelValue="setFieldError('amount', undefined)" />

              <dynamic-select name="currency" :label="__('message.currency')" panel="client"
                              :elements="currencyOptions" :value="selectedCurrency" :onChange="onCurrencyChange"
                              :clearable="false" :searchable="false" />

              <ClientField name="description" type="textarea" :label="__('message.op_description_optional')"
                           :placeholder="__('message.op_what_payment_for')"
                           v-model="form.description" :rows="2" maxlength="255" />

              <fieldset class="m-0 mb-4 border-0 p-0">
                <legend class="client-auth-label">{{ __('message.op_payment_gateway') }}</legend>
                <!-- the same option cards as checkout -->
                <div class="flex flex-col gap-3">
                  <RadioCard v-for="gw in enabledGateways" :key="gw.name" v-model="form.gateway" name="payment_gateway" :value="gw.name">
                    <span class="min-w-0 flex-1">
                      <img :src="`${baseUrl}/images/logo/${gw.name}.png`" :alt="gw.name" width="92" height="22" class="block h-[22px] w-auto max-w-full"
                           @error="onLogoError($event, gw.name)" />
                      <span v-if="form.gateway === gw.name && gw.processing_fee" class="mt-1.5 block text-[13px] text-ink-3">
                        {{ __('message.processing_fee_note', { fee: gw.processing_fee }) }}
                      </span>
                    </span>
                  </RadioCard>
                </div>
              </fieldset>

              <button type="submit" class="client-auth-btn mt-auto">
                {{ __('message.op_continue_to_review') }} <mat-icon icon="fas fa-arrow-right icon-flip" />
              </button>
            </div>
          </form>
        </section>

        <ReviewStep v-else-if="step === 'summary'" key="summary"
                    :form="form" :countryName="selectedCountryObj?.name || form.country"
                    :currencyName="selectedCurrency?.name ?? form.currency"
                    :calculation="calculation" :calcLoading="calcLoading" :symbol="selectedCurrencySymbol">
          <RecaptchaField ref="captchaRef" action="open_payment" class="mb-3" />
          <div v-if="showPayBtn || showBackBtn" class="flex gap-2">
            <button v-if="showBackBtn" type="button" class="client-btn-alt h-[42px]! shrink-0 px-4!" :aria-label="__('message.back')" :disabled="paying" @click="backToForm">
              <mat-icon icon="fas fa-arrow-left icon-flip" />
            </button>
            <button v-if="showPayBtn" type="button" class="client-auth-btn" :disabled="paying" @click="payNow">
              <template v-if="paying"><mat-icon icon="fas fa-circle-notch fa-spin" />{{ __('message.op_processing') }}</template>
              <template v-else><mat-icon icon="fas fa-lock" />{{ __('message.op_pay') }} {{ selectedCurrencySymbol }}{{ calculation.total }}</template>
            </button>
          </div>
        </ReviewStep>

        <PaymentResult v-else-if="step === 'result'" key="result" :result="result" :symbol="resultCurrencySymbol" @reset="reset" />
      </Transition>
    </template>

    <StripeCardModal :show="showStripeModal" :loading="stripeLoading" :submitting="stripeSubmitting"
                     :errors="cardErrors" :total="`${selectedCurrencySymbol}${order?.amount ?? ''}`"
                     @close="onStripeModalClose" @pay="payStripe" @focus="focusCard" />
  </div>
</template>

<script setup>
import RadioCard from '@/themes/client/components/form/RadioCard.vue'
import Skeleton from '@/pages/client/components/Skeleton.vue'
import { ref, reactive, computed, onMounted, onBeforeUnmount, nextTick, watch } from 'vue'
import { scrollToFirstError } from '@/helpers/formUtils.js'
import { useRoute, useRouter } from 'vue-router'
import { useForm } from 'vee-validate'
import { validateForm } from '@/helpers/formUtils.js'
import http from '@/plugins/axios'
import { useAlertStore } from '@/core/stores/alert'
import { RecaptchaField } from '@recaptcha'
import { openPaymentSchema } from '@/validations/client/openPaymentSchema'
import { __ } from '@/plugins/i18n'
import { useLoaderStore } from '@/core/stores/loader'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import { useStripeCard, loadScript } from '@/core/composables/useStripeCard'
import { store } from '@/themes/client/store.js'
import StepProgress from '@/themes/client/components/ui/StepProgress.vue'
import ReviewStep from './components/ReviewStep.vue'
import PaymentResult from './components/PaymentResult.vue'
import StripeCardModal from './components/StripeCardModal.vue'

const baseUrl = useBaseUrl()
const API     = `/pay`

const steps = computed(() => [
  { key: 'form',    label: __('message.op_step_details'), icon: 'fas fa-user'         },
  { key: 'summary', label: __('message.op_step_review'),  icon: 'fas fa-clipboard-list'},
  { key: 'result',  label: __('message.op_step_done'),    icon: 'fas fa-check'      },
])

const step        = ref('form')
const alertStore  = useAlertStore()
const loaderStore = useLoaderStore()
const { errors, setErrors, setFieldError } = useForm()
// The phone field shows its error from the theme store (the selects read this form's errors themselves)
watch(() => errors.value.mobile, msg => store.dispatch('setValidationError', msg ? { mobile: msg } : {}))
onBeforeUnmount(() => store.dispatch('unsetValidationError'))
const sectionLabel = 'm-0 mb-3 text-[12px] font-semibold tracking-wide text-ink-3 uppercase'
const stepIndex  = computed(() => steps.value.findIndex(s => s.key === step.value))

// The review step is a history entry, so browser Back returns to the form instead of
// leaving the page. The receipt replaces it (no going "back" into a paid review).
const route  = useRoute()
const router = useRouter()
if (route.query.step) router.replace({ query: { ...route.query, step: undefined } }) // a reload starts over
watch(step, (s) => {
  if ((route.query.step ?? 'form') === s) return
  const query = { ...route.query, step: s === 'form' ? undefined : s }
  s === 'summary' ? router.push({ query }) : router.replace({ query })
})
watch(() => route.query.step, (q) => { if (!q && step.value === 'summary') step.value = 'form' })

// New step on screen: put focus on its heading (the old button is gone)
// (or on the first field with an error, when the server sent the payer back to the form)
function onStepShown(el) {
  if (el.querySelector('[aria-invalid="true"], .field-danger')) return scrollToFirstError()
  const reduce = globalThis.matchMedia?.('(prefers-reduced-motion: reduce)').matches
  el.querySelector('h2')?.focus({ preventScroll: true })
  el.scrollIntoView?.({ behavior: reduce ? 'auto' : 'smooth', block: 'start' })
}
const progressSteps = computed(() => steps.value.map((s, i) => ({
  ...s,
  active: stepIndex.value === i,
  done:   stepIndex.value > i,
})))

const captchaRef = ref(null)
const paying     = ref(false)
const showPayBtn = ref(true)
const showBackBtn  = ref(true)
const order        = ref(null)
const result       = reactive({ success: false, message: '', transactionId: '', currency: '', amount: '', gateway: '', description: '' })
const showStripeModal  = ref(false)
const stripeLoading    = ref(false)
const stripeSubmitting = ref(false)
const card             = useStripeCard()
const { errors: cardErrors, focus: focusCard } = card
let   clientSecret     = null

const blankForm = () => ({
  name: '', email: '', mobile: '', mobile_code: '', mobile_iso: '', company: '',
  address: '', city: '', state: '', zip: '', country: '',
  amount: '', currency: '', gateway: '', description: '',
})

const form = reactive(blankForm())
// Keep in sync with the :error bindings in the form template.
const INLINE_ERROR_FIELDS = ['name', 'email', 'mobile', 'company', 'address', 'city', 'country', 'state', 'zip', 'amount']

// ── Currency ────────────────────────────────────────────────────────
const appTitle        = ref('')
const currencyOptions = ref([])
const enabledGateways = ref([])
const paymentsEnabled = ref(true)
const loading          = ref(true)
const selectedCurrency = computed(() => currencyOptions.value.find(c => c.code === form.currency) ?? null)
const selectedCurrencySymbol = computed(() => selectedCurrency.value?.symbol ?? '')
// Success page shows the paid order's currency as a symbol (e.g. "₹"), same as
// every other amount on this page — falls back to the code itself if the
// currency isn't in the active list for some reason, so it never renders blank.
const resultCurrencySymbol = computed(() => currencyOptions.value.find(c => c.code === result.currency)?.symbol ?? result.currency)
const onCurrencyChange = (val) => { form.currency = val?.code ?? '' }

const onLogoError = (event, name) => {
  const span = document.createElement('span')
  span.className = 'text-[14px] font-semibold text-ink-1'
  span.textContent = name
  event.target.replaceWith(span)
}

// ── Payment summary — server-calculated to avoid any rounding mismatch ──
const calculation = reactive({ base_amount: '0.00', processing_fee: '0.00', processing_fee_rate: 0, total: '0.00' })
const calcLoading  = ref(false)

const fetchCalculation = async () => {
  if (!form.amount || !form.gateway) return
  calcLoading.value = true
  try {
    const { data } = await http.get(`${API}/calculate`, { params: { amount: form.amount, gateway: form.gateway, currency: form.currency } })
    Object.assign(calculation, data.data)
  } catch {
    // fallback: keep zeros, user will see correct values after retry
  } finally {
    calcLoading.value = false
  }
}

// ── Countries / States ──────────────────────────────────────────────
const selectedCountryObj = ref(null)
const selectedStateObj = ref(null)

const onCountryChange = (val) => {
  selectedCountryObj.value = val
  selectedStateObj.value = null
  form.country = val?.code ?? ''   // ISO 3166-1 alpha-2 — required by Stripe
  form.state = ''
  setFieldError('country', undefined)
}

const onStateChange = (val) => {
  selectedStateObj.value = val
  form.state = val?.name ?? ''
  setFieldError('state', undefined)
}

const reset = () => {
  step.value = 'form'
  order.value = null
  showPayBtn.value = true
  showBackBtn.value = true
  showStripeModal.value = false
  card.clear()
  clientSecret   = null
  selectedCountryObj.value = null
  selectedStateObj.value = null
  // "Make Another Payment" starts a fresh payment, not a continuation — carrying
  // the previous payer's name/address/card-amount over is the actual bug being
  // fixed here, so wipe every field the payer typed/picked back to blank.
  Object.assign(form, blankForm())
  Object.assign(calculation, { base_amount: '0.00', processing_fee: '0.00', processing_fee_rate: 0, total: '0.00' })
  setErrors({})
  // Re-apply the same defaults a fresh page load gets, instead of leaving
  // currency/gateway blank and country undetected.
  if (currencyOptions.value.length) form.currency = currencyOptions.value[0].code
  if (enabledGateways.value.length) form.gateway  = enabledGateways.value[0].name
  autoDetectCountry()
  Object.assign(result, { success: false, message: '', transactionId: '', currency: '', amount: '', gateway: '', description: '' })
  alertStore.unsetAlert()
}

const backToForm = () => {
  step.value  = 'form'
  order.value = null
  setErrors({})
  alertStore.unsetAlert()
}

const showResult = (success, paidOrder, message = '') => {
  Object.assign(result, {
    success,
    message,
    transactionId: paidOrder?.transaction_id || paidOrder?.id || '',
    currency: paidOrder?.currency || '',
    amount: paidOrder?.amount || '',
    gateway: paidOrder?.gateway || '',
    description: paidOrder?.description || '',
  })
  step.value = 'result'
}

const submitForm = async () => {
  alertStore.unsetAlert()

  if (!await validateForm(openPaymentSchema, form, setErrors)) return

  setErrors({})
  step.value = 'summary'
  fetchCalculation()
}

const createOrder = async () => {
  const captchaPayload = await captchaRef.value?.getPayload() ?? {}
  // If reCAPTCHA is active but token is null, RecaptchaField already shows the
  // inline error — abort here so the payment flow doesn't continue
  if (captchaRef.value && !captchaRef.value.disabled && !captchaPayload['g-recaptcha-response']) {
    const err = new Error('captcha_failed')
    err.captchaFailed = true
    throw err
  }
  const mobile = form.mobile_code ? `+${form.mobile_code} ${form.mobile}`.trim() : form.mobile
  const { data } = await http.post(`${API}/create`, { ...form, mobile, ...captchaPayload })
  order.value = data.data.order
}

const payNow = async () => { // NOSONAR - client payment flow (money), kept as is
  alertStore.unsetAlert()

  // Create the order on first Pay attempt; reuse it on retry
    if (!order.value) {
      paying.value = true
      try {
        await createOrder()
        // If the server-confirmed total differs from the frontend estimate
        // (rate changed between config load and Pay click), alert the user.
        // order.amount/calculation.total are backend-formatted display strings
        // (comma grouping, e.g. "102,499,999.99") — plain parseFloat stops at
        // the first comma and silently returns garbage (parseFloat of that
        // string is 102, not ~102.5 million), which falsely fired this alert
        // on every order past four digits. Strip the grouping first.
        const parseAmount = (str) => parseFloat(String(str ?? '').replace(/,/g, ''))
        const confirmedTotal = parseAmount(order.value?.amount)
        const estimatedTotal = parseAmount(calculation.total)
        if (!Number.isNaN(confirmedTotal) && Math.abs(confirmedTotal - estimatedTotal) > 0.01) {
          alertStore.setAlert({
            message: __('message.op_total_updated_fee_change', { amount: `${selectedCurrencySymbol.value}${order.value.amount}` }),
            type: 'warning',
            component_name: 'open-payment-review',
          })
          paying.value = false
          return
        }
      } catch (err) {
        if (err.captchaFailed) {
          paying.value = false
          return
        }
        const res = err.response?.data
        if (res?.data?.show_v2_recaptcha) {
          captchaRef.value?.triggerFallback()
          alertStore.setAlert({ message: __('message.op_recaptcha_required'), type: 'warning', component_name: 'open-payment-review' })
          paying.value = false
          return
        }
        captchaRef.value?.reset()
        const fieldErrors = res?.errors ?? (res?.message && typeof res.message === 'object' ? res.message : null)
        if ((err.response?.status === 422 || err.response?.status === 412) && fieldErrors) {
          const map = Object.fromEntries(Object.entries(fieldErrors).map(([k, v]) => [k, Array.isArray(v) ? v[0] : v]))
          setErrors(map)
          step.value = 'form'
          // onStepShown scrolls to the first error once the form is back on screen
          // Fields without their own error slot (currency, gateway, description…) surface here.
          const unshown = Object.entries(map).filter(([k]) => !INLINE_ERROR_FIELDS.includes(k)).map(([, v]) => v)
          if (unshown.length) {
            alertStore.setAlert({ message: unshown.join(' '), type: 'warning', component_name: 'open-payment-form' })
          }
        } else if (err.response?.status === 429) {
          alertStore.setAlert({ message: __('message.op_too_many_attempts'), type: 'danger', component_name: 'open-payment-review' })
        } else {
          alertStore.setAlert({ message: res?.message || __('message.op_create_order_failed'), type: 'danger', component_name: 'open-payment-review' })
        }
        paying.value = false
        return
      }
      paying.value = false
    }

    if (form.gateway === 'Stripe') {
      await initStripe()
      return
    }

  paying.value = true
  try {
    const { data } = await http.post(`${API}/prepare`, { order_id: order.value.id })
    await initRazorpay(data.data)
  } catch (err) {
    alertStore.setAlert({ message: err.response?.data?.message || __('message.op_init_payment_failed'), type: 'danger', component_name: 'open-payment-review' })
    paying.value = false
  }
}

const initRazorpay = async (cfg) => {
  await loadScript('https://checkout.razorpay.com/v1/checkout.js')
  const rzp = new globalThis.Razorpay({ ...cfg, handler: verifyRazorpay })
  rzp.on('payment.failed', (e) => {
    alertStore.setAlert({ message: e.error.description, type: 'danger', component_name: 'open-payment-review' })
  })
  rzp.open()
  paying.value = false
}

const initStripe = async () => {
  paying.value = true
  alertStore.unsetAlert()
  try {
    const { data } = await http.post(`${API}/stripe/card-session`, { order_id: order.value.id })
    const cfg = data.data

    if (cfg.status === 'succeeded') {
      await verifyStripe(cfg.payment_intent_id)
      return
    }

    await card.load(cfg.publishable_key)
    clientSecret  = cfg.client_secret

    showStripeModal.value = true
    stripeLoading.value   = true
    await nextTick()

    // Hide spinner first so the card divs render in the DOM, then mount
    stripeLoading.value = false
    await nextTick()
    card.mount('card')
  } catch (err) {
    alertStore.setAlert({ message: err.response?.data?.message || __('message.op_init_payment_failed'), type: 'danger', component_name: 'open-payment-stripe' })
    showStripeModal.value = true
    stripeLoading.value = false
  } finally {
    paying.value = false
  }
}

const payStripe = async () => {
  if (stripeSubmitting.value) return

  const firstInvalid = card.validate()
  if (firstInvalid) { focusCard(firstInvalid); return }

  stripeSubmitting.value = true
  alertStore.unsetAlert()
  try {
    const { paymentIntent, error: confirmError } = await card.confirm(clientSecret)

    if (confirmError) {
      if (confirmError.code === 'payment_intent_unexpected_state' || confirmError.payment_intent?.status === 'succeeded') {
        await verifyStripe(confirmError.payment_intent.id)
        return
      }
      alertStore.setAlert({ message: confirmError.message, type: 'danger', component_name: 'open-payment-stripe' })
      return
    }

    if (paymentIntent?.status === 'succeeded') {
      showStripeModal.value = false
      await verifyStripe(paymentIntent.id)
    } else {
      alertStore.setAlert({ message: __('message.op_payment_not_completed'), type: 'danger', component_name: 'open-payment-stripe' })
    }
  } catch (err) {
    alertStore.setAlert({ message: err.response?.data?.message || __('message.op_payment_failed_generic'), type: 'danger', component_name: 'open-payment-stripe' })
  } finally {
    stripeSubmitting.value = false
  }
}

const onStripeModalClose = () => {
  showStripeModal.value  = false
  stripeLoading.value    = false
  stripeSubmitting.value = false
  alertStore.unsetAlert()
  card.clear()
  clientSecret   = null
  showPayBtn.value  = true
  showBackBtn.value = true
}

const verifyRazorpay = async (response) => {
  loaderStore.startLoader('op-verify')
  try {
    const { data } = await http.post(`${API}/verify/razorpay`, {
      order_id: order.value.id,
      razorpay_payment_id: response.razorpay_payment_id,
      razorpay_order_id: response.razorpay_order_id,
      razorpay_signature: response.razorpay_signature,
    })
    if (data.success && data.data?.order) showResult(true, data.data.order)
    else showResult(false, null, data.message || __('message.op_payment_verification_failed'))
  } catch (err) {
    showResult(false, null, err.response?.data?.message || __('message.op_verification_failed'))
  } finally {
    loaderStore.stopLoader('op-verify')
  }
}

const verifyStripe = async (paymentIntentId) => {
  loaderStore.startLoader('op-verify')
  try {
    const { data } = await http.post(`${API}/verify/stripe`, {
      order_id: order.value.id,
      payment_intent_id: paymentIntentId,
    })
    if (data.success && data.data?.order) showResult(true, data.data.order)
    else showResult(false, null, data.message || __('message.op_payment_verification_failed'))
  } catch (err) {
    showResult(false, null, err.response?.data?.message || __('message.op_verification_failed'))
  } finally {
    loaderStore.stopLoader('op-verify')
  }
}

const autoDetectCountry = async () => {
  try {
    // Primary: backend detects from request IP (avoids CORS/rate-limit)
    const { data } = await http.get(`${API}/detect-country`)
    const country = data?.data?.country
    if (country) { onCountryChange(country); return }

    // Fallback: browser-side lookup for localhost/private IP environments
    const geo  = await fetch('https://ipapi.co/json').then(r => r.json())
    const code = geo?.country_code
    if (!code) return

    const res   = await http.get(`/dependency/countries`)
    const match = (res.data?.data?.countries ?? []).find(c => c.code === code)
    if (match) onCountryChange(match)
  } catch { /* best-effort */ }
}

onMounted(async () => {
  autoDetectCountry()

  // Load enabled gateways + active currencies from the backend
  try {
    const { data } = await http.get(`${API}/config`)
    const cfg = data.data
    appTitle.value        = cfg.app_title ?? ''
    currencyOptions.value = (cfg.currencies ?? []).map(c => ({ code: c.code, symbol: c.symbol, name: `${c.name} (${c.code})` }))
    enabledGateways.value = cfg.gateways ?? []
    paymentsEnabled.value = cfg.enabled !== false
    if (!form.currency && currencyOptions.value.length) form.currency = currencyOptions.value[0].code
    if (!form.gateway  && enabledGateways.value.length)  form.gateway  = enabledGateways.value[0].name
  } catch {
    currencyOptions.value = [{ code: 'USD', symbol: '$', name: 'United States dollar (USD)' }]
    enabledGateways.value = [{ name: 'Razorpay', processing_fee: 0 }, { name: 'Stripe', processing_fee: 0 }]
    form.currency = 'USD'
    form.gateway  = 'Razorpay'
  } finally {
    loading.value = false
  }

  const params  = new URLSearchParams(globalThis.location.search)
  const status  = params.get('status')
  const orderId = params.get('order_id')
  const message = params.get('message')

  if (status === 'success' && orderId) {
    try {
      const { data } = await http.get(`${API}/order/${orderId}`)
      showResult(true, data.data?.order ?? { id: orderId })
    } catch { showResult(true, { id: orderId }) }
    globalThis.history.replaceState({}, document.title, globalThis.location.pathname)
  } else if (status === 'failed' || status === 'error') {
    showResult(false, null, message || __('message.op_payment_failed_generic'))
    globalThis.history.replaceState({}, document.title, globalThis.location.pathname)
  } else if (status === 'pending') {
    showResult(false, null, message || __('message.op_payment_still_processing'))
    globalThis.history.replaceState({}, document.title, globalThis.location.pathname)
  }
})
</script>
