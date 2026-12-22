jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
jest.mock('@/core/composables/useStripeCard', () => ({ useStripeCard: () => ({ errors: {} }), loadScript: jest.fn(() => Promise.resolve()) }))

import { mount, flushPromises } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import MockAdapter from 'axios-mock-adapter'
import http from '@/plugins/axios.js'
import { errorHandler } from '@/helpers/responseHandler'
import SaveMethodModal from '@/pages/client/billing/SaveMethodModal.vue'

describe('SaveMethodModal.vue', () => {
    it('shows why an approved mandate was not saved, and offers the methods again', async () => {
        const axiosMock = new MockAdapter(http)
        axiosMock.onPost('/client/payment-methods/setup').reply(200, { data: { gateway: 'Razorpay', flow: 'checkout', client: {} } })
        axiosMock.onPost('/client/payment-methods/complete').reply(400, { message: 'no' })
        let options
        globalThis.Razorpay = jest.fn((o) => { options = o; return { open: jest.fn() } })
        const wrapper = mount(SaveMethodModal, {
            props: { show: true, gateways: [{ name: 'Razorpay', flow: 'checkout' }] },
            global: { plugins: [createTestingPinia()], stubs: { modal: { template: '<div><slot name="fields" /></div>' }, alert: true } },
        })
        await wrapper.find('button').trigger('click')
        await flushPromises()
        expect(wrapper.find('button').exists()).toBe(false)

        await options.handler({ razorpay_payment_id: 'pay_1' })
        expect(errorHandler).toHaveBeenCalledWith(expect.anything(), 'save-method-modal')
        expect(wrapper.find('button').exists()).toBe(true)
        expect(wrapper.emitted('saved')).toBeUndefined()
        axiosMock.restore()
        delete globalThis.Razorpay
    })
})
