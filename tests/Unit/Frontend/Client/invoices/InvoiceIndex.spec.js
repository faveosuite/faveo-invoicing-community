const mockRoute = { params: {}, query: {} }
jest.mock('@/helpers/responseHandler.js', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
jest.mock('@/plugins/axios', () => ({ __esModule: true, default: { get: jest.fn(() => Promise.resolve({ data: { data: {} } })), delete: jest.fn() } }))
jest.mock('vue-router', () => ({
    useRouter: () => ({ push: jest.fn(), replace: jest.fn() }),
    useRoute: () => mockRoute,
    RouterLink: { template: '<a><slot /></a>' },
}))

import mitt from 'mitt'
import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import InvoiceIndex from '@/pages/client/invoices/InvoiceIndex.vue'

// The theme's components are registered globally by the client app, so they are stubbed here.
const globalStubs = {
    'data-table': { template: '<div class="data-table" :url="url"></div>', props: ['url', 'dataColumns', 'option'] },
    'dynamic-select': true,
    'date-time-picker': true,
    'text-field': true,
    'mat-icon': true,
    alert: true,
    modal: true,
}
const directives = { tooltip: {} }

const mountPage = () => mount(InvoiceIndex, {
    global: { plugins: [createTestingPinia()], stubs: globalStubs, directives },
})

describe('InvoiceIndex.vue', () => {
    beforeAll(() => { globalThis.emitter = mitt() })
    afterEach(() => { mockRoute.query = {}; jest.clearAllMocks() })

    it('renders All / Unpaid / Partly paid / Paid tabs', () => {
        expect(mountPage().findAll('button[aria-pressed]')).toHaveLength(4)
    })

    it('points the table at get-my-invoices', () => {
        expect(mountPage().find('.data-table').attributes('url')).toBe('get-my-invoices')
    })

    it('sends several types and products as array params', () => {
        mockRoute.query = { type: 'purchase,renewal', product: '3', status: 'unpaid' }
        const url = decodeURIComponent(mountPage().find('.data-table').attributes('url'))
        expect(url).toContain('status=unpaid')
        expect(url).toContain('type[]=purchase&type[]=renewal')
        expect(url).toContain('product[]=3')
    })

    it('shows a refund pill instead of Paid on a refunded invoice', () => {
        const opts = mountPage().find('.data-table').element.__vueParentComponent.props.option
        const pill = row => opts.templates.status(null, row).children
        expect(pill({ status: 'Paid', refund_status: 'refunded' })).toBe('message.invoice_refunded')
        expect(pill({ status: 'Paid', refund_status: 'partially refunded' })).toBe('message.invoice_partly_refunded')
        expect(pill({ status: 'Paid', refund_status: null })).toBe('message.account_filter_paid')
    })

    it('links Pay now to /checkout?invoice=:id', () => {
        expect(mountPage().vm.payLink(7)).toEqual({ path: '/checkout', query: { invoice: 7 } })
    })
})
