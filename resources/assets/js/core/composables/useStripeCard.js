import { reactive } from 'vue'
import { __ } from '@/plugins/i18n'

/** Inject a <script> once; resolves straight away if it is already on the page. */
export function loadScript(src) {
    return new Promise((resolve, reject) => {
        if (document.querySelector(`script[src="${src}"]`)) return resolve()
        const s = document.createElement('script')
        s.src = src
        s.onload = resolve
        s.onerror = () => reject(new Error('Failed to load ' + src))
        document.head.appendChild(s)
    })
}

const STYLE = {
    base: { fontSize: '15px', color: '#32325d', fontFamily: 'inherit', '::placeholder': { color: '#aab7c4' } },
    invalid: { color: '#dc3545' },
}

const REQUIRED = { number: 'message.card_number_required', expiry: 'message.expiry_required', cvc: 'message.cvc_required' }

/**
 * Stripe split card fields (number / expiry / cvc). Card data goes straight to
 * Stripe via confirmCardPayment — never our server.
 *
 * load(key) → mount(prefix) mounts into #<prefix>-number/-expiry/-cvc,
 * validate() → first incomplete field key (or undefined), confirm(secret),
 * confirmSetup(secret, billing) to save the card without charging it.
 */
export function useStripeCard() {
    const errors = reactive({ number: '', expiry: '', cvc: '' })
    const complete = reactive({ number: false, expiry: false, cvc: false })
    let stripe = null
    let fields = {}

    async function load(publishableKey) {
        await loadScript('https://js.stripe.com/v3/')
        stripe = globalThis.Stripe(publishableKey)
        Object.assign(errors, { number: '', expiry: '', cvc: '' })
        Object.assign(complete, { number: false, expiry: false, cvc: false })
    }

    function bindField(element, key) {
        element.on('change', (e) => {
            errors[key] = e.error ? e.error.message : ''
            complete[key] = e.complete
        })
    }

    function mount(prefix = 'card') {
        const elements = stripe.elements()
        fields = {
            number: elements.create('cardNumber', { showIcon: true, style: STYLE }),
            expiry: elements.create('cardExpiry', { style: STYLE }),
            cvc: elements.create('cardCvc', { style: STYLE }),
        }
        for (const key of Object.keys(fields)) {
            fields[key].mount(`#${prefix}-${key}`)
            bindField(fields[key], key)
        }
    }

    // Stripe fields are iframes, so a <label for> can't target them — focus the element instead.
    const focus = key => fields[key]?.focus()

    // Flags untouched empty fields; returns the first incomplete one.
    function validate() {
        for (const key of Object.keys(REQUIRED)) {
            if (!complete[key]) errors[key] = errors[key] || __(REQUIRED[key])
        }
        return Object.keys(REQUIRED).find(k => !complete[k])
    }

    // Stripe handles 3D Secure here.
    const confirm = clientSecret => stripe.confirmCardPayment(clientSecret, { payment_method: { card: fields.number } })

    // Saves the card for later charges (a SetupIntent): no money taken now.
    const confirmSetup = (clientSecret, billingDetails = {}) =>
        stripe.confirmCardSetup(clientSecret, { payment_method: { card: fields.number, billing_details: billingDetails } })

    function clear() {
        stripe = null
        fields = {}
    }

    return { errors, complete, load, mount, bindField, focus, validate, confirm, confirmSetup, clear }
}
