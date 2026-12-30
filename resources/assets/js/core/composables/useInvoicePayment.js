import { ref, nextTick } from 'vue'
import { useRouter } from 'vue-router'
import { useAlertStore } from '@/core/stores/alert'
import { useLoaderStore } from '@/core/stores/loader'
import { useCartStore } from '@/core/stores/cart'
import http, { parseErrorMessage } from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { useStripeCard, loadScript } from '@/core/composables/useStripeCard'

/**
 * Paying one invoice with the chosen gateway, on the checkout page.
 *  - credit covers it: applied directly, no gateway
 *  - Stripe: a PaymentIntent, then our card fields (Stripe iframes: card data never touches our
 *    server) shown inline under the Card option; confirmed straight to Stripe, then verified here
 *  - Razorpay: its own secure window
 * Every confirm is idempotent server-side, so a retried or double-submitted payment is safe.
 *
 * guest (optional ref): { params, onPaid } when paying through a signed payment link, without logging in:
 * its own endpoints, the signed link sent with every call, and no cart or success page afterwards.
 *
 * opts: invoiceId / useCredit / gateway / amountDue (refs or computeds) and reload() (re-reads pay-init).
 */
export function useInvoicePayment({ invoiceId, useCredit, gateway, amountDue, reload, guest = null }) {
  const router = useRouter()
  const alertStore = useAlertStore()
  const loaderStore = useLoaderStore()
  const cartStore = useCartStore()

  const busy = ref(false)
  // The card fields are showing (a PaymentIntent is waiting for them)
  const showCardForm = ref(false)
  const card = useStripeCard()
  // Paid, but the server holds it for a person to check: paying again would charge twice
  const underReview = ref(false)

  let clientSecret = null
  let paymentIntentId = null

  const apiBase = () => `${guest?.value ? '/pay' : ''}/invoice/${invoiceId.value}`
  const linkParams = () => guest?.value?.params ?? {}

  const toNumber = v => Number.parseFloat(String(v).replaceAll(',', '')) || 0
  // Shown in the Payment card, above the button; stays until the next try (a failed payment shouldn't vanish)
  const fail = message => alertStore.setAlert({ message, type: 'danger', component_name: 'payment', duration: 600000 })

  // The server didn't accept the payment: say why, in its words
  function confirmFailed(body, message) {
    if (body?.data?.under_review === true) {
      underReview.value = true
      showCardForm.value = false
    }
    fail(message)
    busy.value = false
  }

  function reset() {
    underReview.value = false
    clientSecret = null
    paymentIntentId = null
    showCardForm.value = false
    busy.value = false
  }

  async function continuePay() {
    if (busy.value || underReview.value) return
    busy.value = true
    alertStore.unsetAlert()
    try {
      // Credit alone covers it (the server already nets it out of the amount due)
      if (toNumber(amountDue.value) <= 0) {
        const { data } = await http.post(`${apiBase()}/apply-credit`)
        if (data.data?.paid_in_full) { onPaid(); return }
        await reload()
        return
      }

      if (!gateway.value) return
      if (gateway.value.toLowerCase() === 'razorpay') {
        const { data } = await http.post(`${apiBase()}/razorpay/order`, { ...linkParams(), use_credit: useCredit.value })
        await payRazorpay(data.data.razorpay)
      } else {
        await openStripeCard()
      }
    } catch (e) {
      fail(parseErrorMessage(e))
    } finally {
      busy.value = false
    }
  }

  // Create a PaymentIntent for the invoice, then mount our card fields under the Card option.
  async function openStripeCard() {
    const { data } = await http.post(`${apiBase()}/stripe/session`, { ...linkParams(), use_credit: useCredit.value })
    clientSecret = data.data.client_secret
    paymentIntentId = data.data.payment_intent_id

    // An earlier (idempotent) attempt already completed this intent: no card form, just verify + fulfil
    if (data.data.status === 'succeeded') {
      await finalizeStripe()
      return
    }

    await card.load(data.data.publishable_key)
    showCardForm.value = true
    await nextTick()
    card.mount('card')
    card.focus('number')
  }

  function closeCardForm() {
    showCardForm.value = false
    busy.value = false
    alertStore.unsetAlert()
  }

  async function payStripe() {
    if (busy.value || underReview.value) return

    // Shows the errors of untouched empty fields too
    const firstInvalid = card.validate()
    if (firstInvalid) { card.focus(firstInvalid); return }

    busy.value = true
    alertStore.unsetAlert()
    try {
      // Stripe handles 3D Secure here
      const { paymentIntent, error: confirmError } = await card.confirm(clientSecret)

      if (confirmError) {
        const status = confirmError.payment_intent?.status
        // Already completed by an earlier attempt: not an error, verify + fulfil (idempotent)
        if (status === 'succeeded' || status === 'processing') {
          await finalizeStripe()
          return
        }
        // Stripe cancelled this payment (it does after 10 failed attempts): it can't be paid any more.
        // Drop it, so pressing Pay starts a fresh one.
        if (status === 'canceled') {
          reset()
          fail(__('message.co_payment_restart'))
          return
        }
        fail(confirmError.message)
        busy.value = false
        return
      }

      if (paymentIntent?.status === 'succeeded') {
        await finalizeStripe()
      } else {
        fail(__('message.err_msg'))
        busy.value = false
      }
    } catch (e) {
      fail(parseErrorMessage(e))
      busy.value = false
    }
  }

  // Verify the PaymentIntent and fulfil the invoice server-side (idempotent)
  async function finalizeStripe() {
    loaderStore.startLoader('pay-verify')
    try {
      const { data } = await http.post(`${apiBase()}/stripe/confirm`, { ...linkParams(), payment_intent: paymentIntentId })
      if (data?.success) {
        showCardForm.value = false
        onPaid()
      } else {
        confirmFailed(data, data?.message ?? __('message.err_msg'))
      }
    } catch (e) {
      confirmFailed(e.response?.data, parseErrorMessage(e))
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
        const { data } = await http.post(`${apiBase()}/razorpay/confirm`, {
          ...linkParams(),
          razorpay_payment_id: response.razorpay_payment_id,
          razorpay_order_id: response.razorpay_order_id,
          razorpay_signature: response.razorpay_signature,
        })
        if (data?.success) onPaid()
        else confirmFailed(data, data?.message ?? __('message.err_msg'))
      } catch (e) {
        confirmFailed(e.response?.data, parseErrorMessage(e))
      } finally {
        loaderStore.stopLoader('pay-verify')
      }
    }
    options.modal = { ondismiss: () => { busy.value = false } }
    const rzp = new globalThis.Razorpay(options)
    rzp.open()
  }

  function onPaid() {
    if (guest?.value) { guest.value.onPaid(); return }
    // The server emptied the cart on payment; reload it so the navbar count is right
    cartStore.fetchCart()
    router.push({ path: '/payment-success', query: { invoice: invoiceId.value } })
  }

  return {
    busy, underReview, showCardForm, card, cardErrors: card.errors,
    continuePay, openStripeCard, closeCardForm, payStripe, finalizeStripe, payRazorpay, onPaid, reset, loadScript,
  }
}
