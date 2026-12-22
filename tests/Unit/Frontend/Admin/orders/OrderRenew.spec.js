jest.mock('@/helpers/responseHandler.js', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
const mockPush = jest.fn()
jest.mock('vue-router', () => ({
    useRouter: () => ({ push: mockPush }),
    useRoute: () => ({ params: { id: '7' }, query: {} }),
}))
jest.mock('@/plugins/i18n', () => ({ __: (key) => key }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { errorHandler } from '@/helpers/responseHandler.js'
import OrderRenew from '@/pages/admin/orders/OrderRenew.vue'

const posts = () => globalThis.mockHttp.history.post.filter(r => r.url.includes('/admin/renew/7'))

async function open() {
    globalThis.mockHttp.onGet(/\/order\/7/).reply(200, { data: { can_renew: true, order: { product: 1, subscription: { plan: { id: 3, name: 'Yearly' } } } } })
    globalThis.mockHttp.onGet(/\/get-renew-cost/).reply(200, { data: { renewalPrice: '100.00', formatted_price: '$100.00' } })
    const w = mount(OrderRenew, { global: { plugins: [createTestingPinia()], stubs: ['AppAlert', 'DynamicSelect', 'AppModal', 'action-button'] } })
    await flushPromises()
    w.vm.form.payment_method = 'cash'
    return w
}

describe('OrderRenew.vue', () => {
    beforeEach(() => { globalThis.mockHttp.resetHistory(); errorHandler.mockClear() })

    it('keeps the button off after renewing, until the page moves on', async () => {
        globalThis.mockHttp.onPost(/\/admin\/renew\/7/).reply(200, { success: true })
        const w = await open()
        await w.vm.submit()
        expect(w.vm.saving).toBe(true)
        expect(posts()[0].headers['X-Form-Key']).toMatch(/^[0-9a-f]{32}$/)
    })

    it('asks before renewing an order renewed today, then sends the answer', async () => {
        globalThis.mockHttp.onPost(/\/admin\/renew\/7/).replyOnce(409, { message: 'Already renewed', data: { confirm_renew_again: true } })
            .onPost(/\/admin\/renew\/7/).reply(200, { success: true })
        const w = await open()
        await w.vm.submit()
        expect(w.vm.renewAgain).toBe('Already renewed')
        expect(w.vm.saving).toBe(false)
        expect(errorHandler).not.toHaveBeenCalled()

        await w.vm.submit(true)
        expect(JSON.parse(posts()[1].data).renew_again).toBe(true)
        expect(w.vm.renewAgain).toBe('')
    })

    it('a normal click is never taken for "renew again"', async () => {
        globalThis.mockHttp.onPost(/\/admin\/renew\/7/).reply(400, { message: 'no' })
        const w = await open()
        await w.vm.submit(new Event('submit'))
        expect(JSON.parse(posts()[0].data).renew_again).toBeUndefined()
        expect(w.vm.saving).toBe(false)
        expect(errorHandler).toHaveBeenCalled()
    })
})
