jest.mock('@/plugins/i18n', () => ({
    __: (key) => key,
}))

import { useStripeCard, loadScript } from '@/core/composables/useStripeCard.js'

function stripeMock() {
    const fields = {}
    const elements = {
        create: jest.fn((type) => (fields[type] = { mount: jest.fn(), on: jest.fn(), focus: jest.fn() })),
    }
    return { fields, elements: jest.fn(() => elements), confirmCardPayment: jest.fn(() => Promise.resolve({})) }
}

describe('useStripeCard', () => {
    let stripe

    beforeEach(() => {
        stripe = stripeMock()
        globalThis.Stripe = jest.fn(() => stripe)
        const s = document.createElement('script')
        s.src = 'https://js.stripe.com/v3/'
        document.head.appendChild(s)
    })

    afterEach(() => {
        delete globalThis.Stripe
        document.head.innerHTML = ''
    })

    it('loadScript resolves straight away when the script is already on the page', async () => {
        await expect(loadScript('https://js.stripe.com/v3/')).resolves.toBeUndefined()
    })

    it('load resets state and mount places the three fields under the prefix', async () => {
        const card = useStripeCard()
        card.errors.number = 'old'
        card.complete.cvc = true
        await card.load('pk_test')

        expect(globalThis.Stripe).toHaveBeenCalledWith('pk_test')
        expect(card.errors.number).toBe('')
        expect(card.complete.cvc).toBe(false)

        card.mount('renewal-card')
        expect(stripe.fields.cardNumber.mount).toHaveBeenCalledWith('#renewal-card-number')
        expect(stripe.fields.cardExpiry.mount).toHaveBeenCalledWith('#renewal-card-expiry')
        expect(stripe.fields.cardCvc.mount).toHaveBeenCalledWith('#renewal-card-cvc')

        const [, onChange] = stripe.fields.cardExpiry.on.mock.calls[0]
        onChange({ error: { message: 'Bad date' }, complete: false })
        expect(card.errors.expiry).toBe('Bad date')
        onChange({ error: null, complete: true })
        expect(card.errors.expiry).toBe('')
        expect(card.complete.expiry).toBe(true)

        card.focus('cvc')
        expect(stripe.fields.cardCvc.focus).toHaveBeenCalled()

        await card.confirm('cs_1')
        expect(stripe.confirmCardPayment).toHaveBeenCalledWith('cs_1', { payment_method: { card: stripe.fields.cardNumber } })
    })

    it('validate flags incomplete fields, keeps Stripe messages, returns the first incomplete key', () => {
        const card = useStripeCard()
        card.complete.number = true
        card.errors.cvc = 'Stripe says no'

        expect(card.validate()).toBe('expiry')
        expect(card.errors.number).toBe('')
        expect(card.errors.expiry).toBe('message.expiry_required')
        expect(card.errors.cvc).toBe('Stripe says no')

        Object.assign(card.complete, { expiry: true, cvc: true })
        expect(card.validate()).toBeUndefined()
    })
})
