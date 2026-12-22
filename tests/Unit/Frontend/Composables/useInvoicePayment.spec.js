jest.mock('@/helpers/extraLogics', () => ({ lang: (key) => key, getIdFromUrl: jest.fn(() => 0) }))
const mockPush = jest.fn()
jest.mock('vue-router', () => ({ useRouter: () => ({ push: mockPush }) }))
// The Stripe card fields: a stand-in we drive per test
const mockCard = {
    errors: {}, load: jest.fn(), mount: jest.fn(), focus: jest.fn(), validate: jest.fn(), confirm: jest.fn(),
}
jest.mock('@/core/composables/useStripeCard', () => ({ useStripeCard: () => mockCard, loadScript: jest.fn(() => Promise.resolve()) }))

import { defineComponent, ref } from 'vue'
import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import MockAdapter from 'axios-mock-adapter'
import http from '@/plugins/axios.js'
import { useAlertStore } from '@/core/stores/alert'
import { useCartStore } from '@/core/stores/cart'
import { useInvoicePayment } from '@/core/composables/useInvoicePayment'

let axiosMock
const reload = jest.fn()

// Mounts the helper for invoice 42 with the given gateway and amount due
function setup({ gateway = 'stripe', amountDue = '99.00' } = {}) {
    let api
    mount(defineComponent({
        setup() {
            api = useInvoicePayment({ invoiceId: ref('42'), useCredit: ref(false), gateway: ref(gateway), amountDue: ref(amountDue), reload })
            return () => null
        },
    }), { global: { plugins: [createTestingPinia()] } })
    return api
}

const session = (status = 'requires_payment_method') =>
    axiosMock.onPost('/invoice/42/stripe/session').reply(200, { data: { client_secret: 'cs', payment_intent_id: 'pi_1', status, publishable_key: 'pk_test' } })

beforeEach(() => { axiosMock = new MockAdapter(http); jest.clearAllMocks() })
afterEach(() => { axiosMock.restore(); delete globalThis.Razorpay })

describe('useInvoicePayment', () => {
    it('pays with credit alone when nothing is left to charge, and moves to the success page', async () => {
        axiosMock.onPost('/invoice/42/apply-credit').reply(200, { data: { paid_in_full: true } })
        const pay = setup({ amountDue: '0.00' })
        await pay.continuePay()
        expect(useCartStore().fetchCart).toHaveBeenCalled() // the navbar count follows
        expect(mockPush).toHaveBeenCalledWith({ path: '/payment-success', query: { invoice: '42' } })
    })

    it('re-reads the invoice when credit did not cover it after all', async () => {
        axiosMock.onPost('/invoice/42/apply-credit').reply(200, { data: { paid_in_full: false } })
        await setup({ amountDue: '0.00' }).continuePay()
        expect(reload).toHaveBeenCalled()
        expect(mockPush).not.toHaveBeenCalled()
    })

    it('sets up a card payment and shows the card fields', async () => {
        session()
        const pay = setup()
        await pay.continuePay()
        expect(mockCard.load).toHaveBeenCalledWith('pk_test')
        expect(pay.showCardForm.value).toBe(true)
        expect(mockCard.mount).toHaveBeenCalledWith('card')
        expect(pay.busy.value).toBe(false)
    })

    it('skips the card fields for an intent an earlier try already completed, and verifies it', async () => {
        session('succeeded')
        axiosMock.onPost('/invoice/42/stripe/confirm').reply(200, { success: true })
        const pay = setup()
        await pay.continuePay()
        expect(pay.showCardForm.value).toBe(false)
        expect(JSON.parse(axiosMock.history.post.at(-1).data)).toEqual({ payment_intent: 'pi_1' })
        expect(mockPush).toHaveBeenCalled()
    })

    it('does not charge with incomplete card fields: focuses the first one instead', async () => {
        mockCard.validate.mockReturnValue('expiry')
        await setup().payStripe()
        expect(mockCard.confirm).not.toHaveBeenCalled()
        expect(mockCard.focus).toHaveBeenCalledWith('expiry')
    })

    it('pays with the card, then verifies and fulfils on the server', async () => {
        session()
        axiosMock.onPost('/invoice/42/stripe/confirm').reply(200, { success: true })
        mockCard.validate.mockReturnValue(undefined)
        mockCard.confirm.mockResolvedValue({ paymentIntent: { status: 'succeeded' } })
        const pay = setup()
        await pay.continuePay()
        await pay.payStripe()
        expect(mockCard.confirm).toHaveBeenCalledWith('cs')
        expect(axiosMock.history.post.some(r => r.url === '/invoice/42/stripe/confirm')).toBe(true)
        expect(mockPush).toHaveBeenCalledWith({ path: '/payment-success', query: { invoice: '42' } })
    })

    it('treats an already-completed intent as paid, not as a card error', async () => {
        session()
        axiosMock.onPost('/invoice/42/stripe/confirm').reply(200, { success: true })
        mockCard.validate.mockReturnValue(undefined)
        mockCard.confirm.mockResolvedValue({ error: { code: 'payment_intent_unexpected_state', payment_intent: { status: 'succeeded' } } })
        const pay = setup()
        await pay.continuePay()
        await pay.payStripe()
        expect(mockPush).toHaveBeenCalled()
    })

    it('drops a payment Stripe cancelled (after too many attempts), so Pay starts a fresh one', async () => {
        session()
        mockCard.validate.mockReturnValue(undefined)
        mockCard.confirm.mockResolvedValue({ error: { code: 'payment_intent_unexpected_state', payment_intent: { status: 'canceled' } } })
        const pay = setup()
        await pay.continuePay()
        await pay.payStripe()

        expect(axiosMock.history.post.some(r => r.url === '/invoice/42/stripe/confirm')).toBe(false) // not taken as paid
        expect(useAlertStore().setAlert).toHaveBeenCalledWith(expect.objectContaining({ message: 'message.co_payment_restart' }))
        expect(pay.showCardForm.value).toBe(false)
        expect(pay.busy.value).toBe(false)
    })

    it('shows a declined card in the Payment card, and lets the customer try again', async () => {
        session()
        mockCard.validate.mockReturnValue(undefined)
        mockCard.confirm.mockResolvedValue({ error: { code: 'card_declined', message: 'Your card was declined.' } })
        const pay = setup()
        await pay.continuePay()
        await pay.payStripe()
        expect(useAlertStore().setAlert).toHaveBeenCalledWith(expect.objectContaining({ message: 'Your card was declined.', component_name: 'payment' }))
        expect(pay.busy.value).toBe(false)
        expect(mockPush).not.toHaveBeenCalled()
    })

    it('shows a refused Razorpay order (over its limit) instead of nothing', async () => {
        axiosMock.onPost('/invoice/42/razorpay/order').reply(400, { success: false, message: 'Amount exceeds maximum amount allowed.' })
        const pay = setup({ gateway: 'Razorpay' })
        await pay.continuePay()
        expect(useAlertStore().setAlert).toHaveBeenCalledWith(expect.objectContaining({ message: 'Amount exceeds maximum amount allowed.', component_name: 'payment' }))
        expect(pay.busy.value).toBe(false)
    })

    it('opens Razorpay, confirms its payment on the server, and frees the button when closed', async () => {
        let options
        const open = jest.fn()
        globalThis.Razorpay = jest.fn((o) => { options = o; return { open } })
        axiosMock.onPost('/invoice/42/razorpay/order').reply(200, { data: { razorpay: { key: 'rzp_test' } } })
        axiosMock.onPost('/invoice/42/razorpay/confirm').reply(200, { success: true })
        const pay = setup({ gateway: 'Razorpay' })
        await pay.continuePay()
        expect(open).toHaveBeenCalled()

        options.modal.ondismiss()
        expect(pay.busy.value).toBe(false)

        await options.handler({ razorpay_payment_id: 'pay_1', razorpay_order_id: 'order_1', razorpay_signature: 'sig' })
        expect(JSON.parse(axiosMock.history.post.at(-1).data)).toEqual({ razorpay_payment_id: 'pay_1', razorpay_order_id: 'order_1', razorpay_signature: 'sig' })
        expect(mockPush).toHaveBeenCalled()
    })

    it.each(['stripe', 'Razorpay'])('%s: a payment under review shows the server\'s message and cannot be paid again', async (gateway) => {
        const refused = { success: false, message: 'Your payment is under review.', data: { under_review: true } }
        session('succeeded')
        let options
        globalThis.Razorpay = jest.fn((o) => { options = o; return { open: jest.fn() } })
        axiosMock.onPost('/invoice/42/razorpay/order').reply(200, { data: { razorpay: {} } })
        axiosMock.onPost(/confirm$/).reply(400, refused)
        const pay = setup({ gateway })
        await pay.continuePay()
        if (options) await options.handler({})

        expect(useAlertStore().setAlert).toHaveBeenCalledWith(expect.objectContaining({ message: 'Your payment is under review.' }))
        expect(pay.underReview.value).toBe(true)
        const posts = axiosMock.history.post.length
        await pay.continuePay()
        expect(axiosMock.history.post.length).toBe(posts)
        pay.reset() // another invoice
        expect(pay.underReview.value).toBe(false)
    })
})
