jest.mock('@/helpers/extraLogics', () => ({ lang: (key) => key, getIdFromUrl: jest.fn(() => 0) }))
jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
jest.mock('@/helpers/formUtils.js', () => ({ validateForm: jest.fn(() => Promise.resolve(true)), scrollToFirstError: jest.fn() }))
jest.mock('vue-router', () => ({
    useRouter: () => ({ push: jest.fn() }),
    useRoute: () => ({ params: {}, query: {} }),
    RouterLink: { template: '<a><slot /></a>' },
}))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import MockAdapter from 'axios-mock-adapter'
import http from '@/plugins/axios.js'
import { errorHandler } from '@/helpers/responseHandler'
import DashboardIndex from '@/pages/client/dashboard/DashboardIndex.vue'

const dashboardResponse = {
    data: {
        unpaid_invoices_count: 3,
        total_orders_count: 10,
        active_orders_count: 7,
        renewals_due_count: 2,
        amount_due: ['₹500.00'],
        unpaid_invoices: [{ id: 5, number: 'INV5', date: '2026-12-01', balance: '₹500.00' }],
        renewals_due: [{ id: 9, number: 'ORD9', product_name: 'Helpdesk', ends_at: '2026-12-01', state: 'expired', can_renew: true, product_id: 1, agents: 5 }],
    },
}

describe('DashboardIndex.vue', () => {
    let wrapper
    let axiosMock

    beforeEach(() => {
        axiosMock = new MockAdapter(http)
        axiosMock.onGet('/client-dashboard-details').reply(200, dashboardResponse)

        wrapper = mount(DashboardIndex, {
            global: {
                plugins: [createTestingPinia()],
                stubs: ['custom-loader', 'alert', 'mat-icon', 'RenewModal'],
            },
        })
    })

    afterEach(() => {
        axiosMock.restore()
        jest.clearAllMocks()
    })

    it('is a vue instance', () => {
        expect(wrapper.exists()).toBeTruthy()
    })

    it('hides loader after fetch resolves', async () => {
        await flushPromises()
        expect(wrapper.find('custom-loader-stub').exists()).toBeFalsy()
    })

    it('fetches GET /client-dashboard-details on mount', async () => {
        await flushPromises()
        expect(axiosMock.history.get.some(r => r.url.includes('/client-dashboard-details'))).toBe(true)
    })

    it('shows the amount due, active orders and renewals due', async () => {
        await flushPromises()
        expect(wrapper.vm.stats.map(v => String(v.value))).toEqual(['₹500.00', '7', '2'])
    })

    it('lists what needs attention: unpaid invoices first, then orders to renew', async () => {
        await flushPromises()
        expect(wrapper.vm.attention.map(a => a.key)).toEqual(['i5', 'o9'])
        expect(typeof wrapper.vm.attention[1].action).toBe('function')
    })

    it('shows only the 3 most urgent rows and links to the full lists', async () => {
        await flushPromises()
        expect(wrapper.text()).not.toContain('message.account_more_unpaid')

        const inv = n => ({ id: n, number: `INV${n}`, balance: '₹1' })
        axiosMock.onGet('/client-dashboard-details').reply(200, { data: { ...dashboardResponse.data, unpaid_invoices: [inv(1), inv(2), inv(3)] } })
        wrapper = mount(DashboardIndex, { global: { plugins: [createTestingPinia()], stubs: ['custom-loader', 'alert', 'mat-icon', 'RenewModal'] } })
        await flushPromises()
        expect(wrapper.findAll('section ul li')).toHaveLength(3)
        expect(wrapper.text()).toContain('message.account_more_unpaid')
        expect(wrapper.text()).toContain('message.account_more_renewals')
    })

    it('says all clear and nothing due when there is nothing to do', async () => {
        axiosMock.onGet('/client-dashboard-details').reply(200, { data: {} })
        wrapper = mount(DashboardIndex, { global: { plugins: [createTestingPinia()], stubs: ['custom-loader', 'alert', 'mat-icon', 'RenewModal'] } })
        await flushPromises()
        expect(wrapper.text()).toContain('message.account_all_clear')
        expect(wrapper.vm.stats[0].value).toBe('message.account_nothing_due')
    })

    it('calls errorHandler when API returns 500', async () => {
        axiosMock.onGet('/client-dashboard-details').reply(500, { message: 'Server error' })

        wrapper = mount(DashboardIndex, {
            global: {
                plugins: [createTestingPinia()],
                stubs: ['custom-loader', 'alert', 'mat-icon', 'RenewModal'],
            },
        })

        await flushPromises()
        expect(errorHandler).toHaveBeenCalled()
    })

    it('Renewals due opens a list that also has the orders not ended yet', async () => {
        await flushPromises()
        expect(wrapper.vm.stats[2].to).toMatch(/^\/my-orders\?state=all&ends_to=\d{4}-\d\d-\d\d$/)
    })
})
