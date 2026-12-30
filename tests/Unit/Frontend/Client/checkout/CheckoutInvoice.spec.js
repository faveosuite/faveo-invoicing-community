jest.mock('@/helpers/extraLogics', () => ({ lang: (key) => key, getIdFromUrl: jest.fn(() => 0) }))
const mockReplace = jest.fn(() => Promise.resolve())
const mockRoute = require('vue').reactive({ path: '/checkout', params: {}, query: {} })
jest.mock('vue-router', () => ({ useRouter: () => ({ push: jest.fn(), replace: mockReplace }), useRoute: () => mockRoute, RouterLink: { template: '<a><slot/></a>' } }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import MockAdapter from 'axios-mock-adapter'
import http from '@/plugins/axios.js'
import CheckoutPage from '@/pages/client/checkout/CheckoutPage.vue'

const cart = { items: [{ id: 1, name: 'Product A', quantity: 1 }], grand_total: '99.00', grand_total_after_credit: '0.00', available_credit: '99.00', gateways: [] }

// Paying an invoice: /checkout?invoice=ID
describe('CheckoutPage.vue — invoice mode', () => {
    let axiosMock
    let wrapper
    const mountPage = (cartState = null) => {
        wrapper?.unmount()
        wrapper = mount(CheckoutPage, { global: {
            plugins: [createTestingPinia({ initialState: { cart: { cart: cartState, loading: false, error: null } } })],
            stubs: { 'reuse-loader': true, 'mat-icon': true, alert: true },
        } })
        return wrapper
    }
    const init = (over = {}) => ({ data: { invoice: { id: 55, number: 'INV-55' }, items: [{ id: 1, product_name: 'Helpdesk' }], summary: {}, amount: '50.00',
        paid: 0, credit_applied: 0, available_credit: '80.00', currency_symbol: '$', gateways: [{ name: 'Razorpay' }], auto_renew: null, ...over } })
    const open = async (query, over) => {
        axiosMock.onGet('/invoice/55/pay-init').reply(200, init(over))
        mockRoute.query = { invoice: '55', ...query }
        mountPage()
        await flushPromises()
        return wrapper
    }

    beforeEach(() => { axiosMock = new MockAdapter(http); jest.clearAllMocks() })
    afterEach(() => { wrapper.unmount(); wrapper = null; axiosMock.restore(); mockRoute.query = {} })

    it('a link never spends the credit balance by itself; without credit it starts paying', async () => {
        await open({ pay: '1', use_credit: '1' }, { amount: '0.00' })
        expect(mockReplace).toHaveBeenCalledWith({ query: { invoice: '55', use_credit: '1' } })
        expect(axiosMock.history.post).toHaveLength(0)

        axiosMock.onPost('/invoice/55/razorpay/order').reply(400, { message: 'no' })
        await open({ pay: '1', gateway: 'Razorpay' })
        expect(axiosMock.history.post.map(r => r.url)).toEqual(['/invoice/55/razorpay/order'])
    })

    it('pressing the button in the cart does pay the new invoice with credit', async () => {
        axiosMock.onPost('/my-cart/place-order').reply(200, { data: { invoice_id: 55 } })
        axiosMock.onPost('/invoice/55/apply-credit').reply(200, { data: { paid_in_full: true } })
        axiosMock.onGet('/invoice/55/pay-init').reply(200, init({ amount: '0.00' }))
        mockReplace.mockImplementation(({ query }) => { mockRoute.query = query; return Promise.resolve() })
        mountPage(cart)
        wrapper.vm.useCredit = true
        await wrapper.vm.proceed()
        await flushPromises()
        mockReplace.mockImplementation(() => Promise.resolve())
        expect(axiosMock.history.post.map(r => r.url)).toContain('/invoice/55/apply-credit')
    })

    it('says before paying that the invoice turns renewal on', async () => {
        const note = w => w.find('[data-renews-note]')
        expect(note(await open({}, { auto_renew: { date: '2027-12-18' } })).text()).toContain('message.co_auto_renews_on')
        const undated = note(await open({}, { auto_renew: { date: null } })).text()
        expect(undated).toContain('message.co_auto_renew_off_any_time')
        expect(undated).not.toContain('message.co_auto_renews_on')
        expect(note(await open({}, { auto_renew: null })).exists()).toBe(false)
        expect(note(await open({}, { auto_renew: { date: null }, amount: '0.00' })).exists()).toBe(false) // credit covers it
    })

    it('a failed load shows the error, with no total and no pay button', async () => {
        await open({})
        expect(wrapper.find('[data-pay]').exists()).toBe(true)
        axiosMock.onGet('/invoice/55/pay-init').reply(500, { message: 'Could not load' })
        await wrapper.vm.loadInvoice()
        expect(wrapper.text()).toContain('Could not load')
        expect(wrapper.find('[data-pay]').exists()).toBe(false)
    })
})
