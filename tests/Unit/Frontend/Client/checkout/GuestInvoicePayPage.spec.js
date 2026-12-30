jest.mock('@/helpers/extraLogics', () => ({ lang: (key) => key, getIdFromUrl: jest.fn(() => 0) }))
jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
jest.mock('@/helpers/formUtils.js', () => ({ validateForm: jest.fn(() => Promise.resolve(true)), scrollToFirstError: jest.fn() }))
const mockPush = jest.fn()
jest.mock('vue-router', () => ({
    useRouter: () => ({ push: mockPush, replace: jest.fn() }),
    useRoute: () => ({
        path: '/pay/invoice/77',
        params: { id: '77' },
        query: { link: 'nonce-abc', expires: '1893456000', signature: 'sig-123', use_credit: '1' },
    }),
}))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { useCartStore } from '@/core/stores/cart'
import MockAdapter from 'axios-mock-adapter'
import http from '@/plugins/axios.js'
import GuestInvoicePayPage from '@/pages/client/checkout/GuestInvoicePayPage.vue'
import CheckoutPage from '@/pages/client/checkout/CheckoutPage.vue'

const payInit = (status = 'pending', amount = '120.00') => ({
    data: {
        invoice: { id: 77, number: 'INV-0077', status },
        items: [{ id: 1, product_name: 'Helpdesk Pro', image: null, quantity: 1, agents: 5, subtotal: '120.00' }],
        summary: { subtotal_ex_tax: '120.00', tax_total: '0.00', taxes: [], discount: '0.00' },
        amount,
        paid: '0.00',
        credit_applied: '0.00',
        currency_symbol: '$',
        gateways: [{ name: 'Stripe', processing_fee: 0, fee_amount: '0.00', payable: amount }],
    },
})

const guestParams = { link: 'nonce-abc', expires: '1893456000', signature: 'sig-123' }

function mountPage() {
    return mount(GuestInvoicePayPage, {
        global: {
            plugins: [createTestingPinia({ initialState: { alert: {} } })],
            stubs: ['alert', 'mat-icon', 'RouterLink'],
        },
    })
}

describe('GuestInvoicePayPage.vue', () => {
    let axiosMock

    beforeEach(() => {
        axiosMock = new MockAdapter(http)
    })

    afterEach(() => {
        axiosMock.restore()
        jest.clearAllMocks()
    })

    it('loads the invoice through the guest endpoint with the signed link and never asks for credit', async () => {
        axiosMock.onGet('/pay/invoice/77/pay-init').reply(200, payInit())
        const wrapper = mountPage()
        await flushPromises()

        const request = axiosMock.history.get.find(r => r.url === '/pay/invoice/77/pay-init')
        expect(request).toBeTruthy()
        expect(request.params).toEqual({ ...guestParams, use_credit: 0 })
        expect(axiosMock.history.get.some(r => r.url.startsWith('/invoice/'))).toBe(false)
        expect(wrapper.text()).toContain('Helpdesk Pro')
    })

    it('sends the signed link with the gateway calls', async () => {
        axiosMock.onGet('/pay/invoice/77/pay-init').reply(200, payInit())
        axiosMock.onPost('/pay/invoice/77/stripe/session').reply(500)
        const wrapper = mountPage()
        await flushPromises()

        await wrapper.findComponent(CheckoutPage).vm.continuePay()
        await flushPromises()

        const post = axiosMock.history.post.find(r => r.url === '/pay/invoice/77/stripe/session')
        expect(JSON.parse(post.data)).toEqual({ ...guestParams, use_credit: false })
    })

    it('shows the paid state instead of the cart flow once paid', async () => {
        axiosMock.onGet('/pay/invoice/77/pay-init').reply(200, payInit())
        const wrapper = mountPage()
        await flushPromises()

        wrapper.findComponent(CheckoutPage).vm.guestPayment.onPaid()
        await flushPromises()

        expect(wrapper.find('[data-test="guest-paid"]').exists()).toBe(true)
        expect(useCartStore().fetchCart).not.toHaveBeenCalled()
        expect(mockPush).not.toHaveBeenCalled()
    })

    it('shows an already paid invoice as paid', async () => {
        axiosMock.onGet('/pay/invoice/77/pay-init').reply(200, payInit('success', '0.00'))
        const wrapper = mountPage()
        await flushPromises()

        expect(wrapper.find('[data-test="guest-paid"]').exists()).toBe(true)
        expect(wrapper.find('[data-pay]').exists()).toBe(false)
    })

    it('shows the server message for an expired or revoked link', async () => {
        axiosMock.onGet('/pay/invoice/77/pay-init').reply(403, { message: 'This payment link has expired or is no longer valid.' })
        const wrapper = mountPage()
        await flushPromises()

        expect(wrapper.text()).toContain('This payment link has expired or is no longer valid.')
    })

    it('names the invoice being paid and lets the guest choose the gateway', async () => {
        const data = payInit()
        data.data.invoice.date = '2026-12-01 10:00:00'
        data.data.gateways = [
            { name: 'Stripe', processing_fee: 5, fee_amount: '6.00', payable: '126.00' },
            { name: 'Razorpay', processing_fee: 7, fee_amount: '8.40', payable: '128.40' },
        ]
        axiosMock.onGet('/pay/invoice/77/pay-init').reply(200, data)
        axiosMock.onPost('/pay/invoice/77/razorpay/order').reply(500)
        const wrapper = mountPage()
        await flushPromises()

        expect(wrapper.find('[data-test="guest-invoice"]').text()).toContain('message.invoice_dated')

        const radios = wrapper.findAll('input[name="payment_gateway"]')
        expect(radios.length).toBe(2)
        await radios[1].setValue(true)
        expect(wrapper.text()).toContain('128.40')

        await wrapper.findComponent(CheckoutPage).vm.continuePay()
        await flushPromises()

        expect(axiosMock.history.post.some(r => r.url === '/pay/invoice/77/razorpay/order')).toBe(true)
        expect(axiosMock.history.post.some(r => r.url === '/pay/invoice/77/stripe/session')).toBe(false)
    })

    it('says nothing about renewing or credit, and has no way into the account pages', async () => {
        const data = payInit()
        data.data.auto_renew = undefined
        axiosMock.onGet('/pay/invoice/77/pay-init').reply(200, data)
        const wrapper = mountPage()
        await flushPromises()

        expect(wrapper.find('[data-pay]').exists()).toBe(true)
        expect(wrapper.find('[data-renews-note]').exists()).toBe(false)
        expect(wrapper.find('input[name="use_credit"]').exists()).toBe(false)
        expect(wrapper.findComponent({ name: 'BackLink' }).exists()).toBe(false)
    })
})
