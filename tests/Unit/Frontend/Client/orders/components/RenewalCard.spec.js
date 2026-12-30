jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
jest.mock('@/core/composables/useDateTime', () => ({ useDateTime: () => ({ formatDate: (v) => v ?? '' }) }))

import { mount, flushPromises } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import MockAdapter from 'axios-mock-adapter'
import http from '@/plugins/axios.js'
import RenewalCard from '@/pages/client/orders/components/RenewalCard.vue'

const base = {
    status: 'active', collection: 'auto', current_period_end: '2027-01-30',
    next_charge: { date: '2027-01-31', total: '₹1,180.00' },
    payment_method: { id: 1, label: 'Visa •••• 4242' }, cancel_at: null, open_invoice: null,
    can: { enable_auto: false, disable_auto: true },
}

describe('RenewalCard.vue', () => {
    let axiosMock
    const mountCard = (renewal = {}) => mount(RenewalCard, {
        props: { orderId: 9, renewal: { ...base, ...renewal } },
        global: { plugins: [createTestingPinia()], stubs: ['modal', 'alert', 'SaveMethodModal'] },
    })

    beforeEach(() => { axiosMock = new MockAdapter(http) })
    afterEach(() => { axiosMock.restore(); jest.clearAllMocks() })

    it('on: one switch and what will be charged, no cancel or status badge', () => {
        const wrapper = mountCard()

        expect(wrapper.find('#auto-renew-switch').exists()).toBe(true)
        expect(wrapper.text()).toContain('message.billing_next_charge_auto')
        expect(wrapper.text()).not.toContain('message.billing_cancel')
        expect(wrapper.text()).not.toContain('message.billing_status_')
    })

    it('off: says it expires unless paid', () => {
        const wrapper = mountCard({ collection: 'manual', payment_method: null, can: { enable_auto: true, disable_auto: false } })

        expect(wrapper.text()).toContain('message.billing_off_note')
        expect(wrapper.text()).not.toContain('message.billing_next_charge')
        expect(wrapper.vm.$.setupState.endsOn).toBe('2027-01-31') // same day the page shows, not the last paid day
    })

    it('paused by an admin switch: says a pay link comes instead of the charge line', () => {
        const wrapper = mountCard({ auto_paused: true })
        expect(wrapper.find('[data-auto-paused]').text()).toBe('message.billing_auto_paused_note')
        expect(wrapper.text()).not.toContain('message.billing_next_charge_auto')
    })

    it('approve button opens the invoice pay page', () => {
        const wrapper = mountCard({ open_invoice: { id: 5, total: '₹1,180.00', due_date: '2027-01-31', pay_url: 'http://x/my-invoice/5', can_pay: true,
            last_attempt: { outcome: 'requires_action', needs_approval: true, next_retry_at: null } } })

        const link = wrapper.find('a[href="http://x/my-invoice/5"]')
        expect(link.exists()).toBe(true)
        expect(link.text()).toBe('message.billing_approve_payment')
    })

    it('no pay button while a charge is in flight', () => {
        const wrapper = mountCard({ open_invoice: { id: 5, total: '₹1,180.00', due_date: '2027-01-31', pay_url: 'http://x/my-invoice/5', can_pay: false,
            last_attempt: { outcome: 'pending', needs_approval: false, next_retry_at: null } } })

        expect(wrapper.find('a[href="http://x/my-invoice/5"]').exists()).toBe(false)
        expect(wrapper.text()).toContain('message.billing_charge_in_progress')
    })

    it('turning off asks first, then passes the new summary up', async () => {
        axiosMock.onDelete('/client/orders/9/auto-renew').reply(200, { message: 'ok', data: { ...base, collection: 'manual' } })
        const wrapper = mountCard()

        wrapper.vm.$.setupState.toggle()
        expect(wrapper.vm.$.setupState.confirm).toBe(true)
        await wrapper.vm.$.setupState.call('delete', 'auto-renew')
        await flushPromises()

        expect(wrapper.emitted('update:renewal')[0][0].collection).toBe('manual')
    })

    it('turning on with saved methods asks which one, then posts it', async () => {
        axiosMock.onGet('/client/payment-methods').reply(200, { data: { methods: [{ id: 3, label: 'Visa', gateway: 'Stripe', status: 'active', auto_charge: true, is_default: true }], gateways: [] } })
        axiosMock.onPost('/client/orders/9/auto-renew').reply(200, { message: 'ok', data: base })
        const wrapper = mountCard({ collection: 'manual', can: { ...base.can, enable_auto: true, disable_auto: false } })

        await wrapper.vm.$.setupState.toggle()
        await flushPromises()
        expect(wrapper.vm.$.setupState.picking).toBe(true)
        await wrapper.vm.$.setupState.enable(3)
        await flushPromises()

        expect(JSON.parse(axiosMock.history.post[0].data)).toEqual({ payment_method_id: 3 })
    })
})
