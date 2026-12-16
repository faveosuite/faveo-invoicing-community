jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))

import { mount, flushPromises } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import MockAdapter from 'axios-mock-adapter'
import http from '@/plugins/axios.js'
import PaymentMethods from '@/pages/client/billing/PaymentMethods.vue'

describe('PaymentMethods.vue', () => {
    let axiosMock
    const methods = [
        { id: 1, label: 'Visa •••• 4242', gateway: 'Stripe', type: 'card', expires: '12/2029', is_default: true, status: 'active', mandate_max: null, auto_charge: true },
        { id: 2, label: 'UPI mandate', gateway: 'Razorpay', type: 'upi', expires: null, is_default: false, status: 'active', mandate_max: '₹15,000.00', auto_charge: true },
    ]
    const mountPage = () => mount(PaymentMethods, {
        global: { plugins: [createTestingPinia()], stubs: ['modal', 'alert', 'SaveMethodModal', 'PageHeader', 'Skeleton'] },
    })

    beforeEach(() => {
        axiosMock = new MockAdapter(http)
        axiosMock.onGet('/client/payment-methods').reply(200, { data: { methods, gateways: [{ name: 'Stripe', flow: 'card_element' }] } })
    })

    afterEach(() => {
        axiosMock.restore()
        jest.clearAllMocks()
    })

    it('renders methods and default badge', async () => {
        const wrapper = mountPage()
        await flushPromises()

        expect(wrapper.text()).toContain('Visa •••• 4242')
        expect(wrapper.text()).toContain('UPI mandate')
        expect(wrapper.text()).toContain('message.billing_default')
        expect(wrapper.text()).toContain('message.billing_mandate_max')
    })

    it('make default posts and reloads', async () => {
        axiosMock.onPost('/client/payment-methods/2/default').reply(200, { message: 'ok' })
        const wrapper = mountPage()
        await flushPromises()

        await wrapper.vm.$.setupState.makeDefault(methods[1])
        await flushPromises()

        expect(axiosMock.history.post.map(r => r.url)).toContain('/client/payment-methods/2/default')
        expect(axiosMock.history.get.length).toBe(2)
    })

    it('remove calls DELETE and refreshes', async () => {
        axiosMock.onDelete('/client/payment-methods/2').reply(200, { message: 'ok' })
        const wrapper = mountPage()
        await flushPromises()

        wrapper.vm.$.setupState.removing = methods[1]
        await wrapper.vm.$.setupState.remove()
        await flushPromises()

        expect(axiosMock.history.delete.map(r => r.url)).toContain('/client/payment-methods/2')
        expect(axiosMock.history.get.length).toBe(2)
    })
})
