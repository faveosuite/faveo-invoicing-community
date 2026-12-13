jest.mock('@/helpers/formUtils.js', () => ({ scrollToFirstError: jest.fn() }))
const mockPush = jest.fn(() => Promise.resolve())
const mockCurrentRoute = { value: { fullPath: '/store?group=1', meta: {} } }
jest.mock('vue-router', () => ({ useRouter: () => ({ push: mockPush, currentRoute: mockCurrentRoute }) }))

import { mount, flushPromises } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import MockAdapter from 'axios-mock-adapter'
import http from '@/plugins/axios.js'
import { useAuthStore } from '@/core/stores/auth'
import TrialModal, { PENDING_TRIAL_KEY } from '@/themes/client/components/offers/TrialModal.vue'

const cloudData = {
    cloud_subdomain: 'cloud.example.com',
    products: [
        { id: 10, name: 'Helpdesk', days: 14, is_cloud: true, used: false },
        { id: 11, name: 'ServiceDesk', days: 14, is_cloud: true, used: false },
        { id: 12, name: 'Download', days: 7, is_cloud: false, used: false },
        { id: 13, name: 'Used', days: 7, is_cloud: false, used: true },
    ],
    data_centers: [{ id: 1, name: 'US' }, { id: 2, name: 'EU' }],
}

describe('TrialModal.vue', () => {
    let axiosMock

    async function openModal({ loggedIn, productId = null }) {
        const pinia = createTestingPinia()
        useAuthStore(pinia).user = loggedIn ? { id: 1, role: 'user' } : null
        const wrapper = mount(TrialModal, {
            props: { show: false, productId },
            global: { plugins: [pinia], stubs: ['modal', 'alert', 'reuse-loader', 'dynamic-select', 'mat-icon', 'CloudDomainField'] },
        })
        await wrapper.setProps({ show: true })
        await flushPromises()
        return wrapper
    }

    beforeEach(() => {
        axiosMock = new MockAdapter(http)
        axiosMock.onGet('store/trial-products').reply(200, { data: cloudData })
        sessionStorage.clear()
        mockCurrentRoute.value = { fullPath: '/store?group=1', meta: {} }
    })

    afterEach(() => {
        axiosMock.restore()
        jest.clearAllMocks()
    })

    it('guest submit saves the form and sends them to login with a way back to this page', async () => {
        const wrapper = await openModal({ loggedIn: false })
        wrapper.vm.domain = 'acme'
        wrapper.vm.selectedProduct = cloudData.products[1]
        wrapper.vm.selectedDataCenter = cloudData.data_centers[1]

        await wrapper.vm.submit()

        expect(JSON.parse(sessionStorage.getItem(PENDING_TRIAL_KEY))).toEqual({ domain: 'acme', product_id: 11, data_center_id: 2 })
        expect(mockPush).toHaveBeenCalledWith({ path: '/login', query: { redirect: '/store?group=1' } })
        expect(axiosMock.history.post).toHaveLength(0)
    })

    it('guest on a login-type page goes to plain /login (no redirect back to it)', async () => {
        mockCurrentRoute.value = { fullPath: '/login', meta: { guestOnly: true } }
        const wrapper = await openModal({ loggedIn: false })

        await wrapper.vm.submit()

        expect(mockPush).toHaveBeenCalledWith('/login')
    })

    it('reopening after login fills in the saved form once, then forgets it', async () => {
        sessionStorage.setItem(PENDING_TRIAL_KEY, JSON.stringify({ domain: 'acme', product_id: 11, data_center_id: 2 }))

        const wrapper = await openModal({ loggedIn: true })

        expect(wrapper.vm.domain).toBe('acme')
        expect(wrapper.vm.selectedProduct.id).toBe(11)
        expect(wrapper.vm.selectedDataCenter).toEqual(cloudData.data_centers[1])
        expect(sessionStorage.getItem(PENDING_TRIAL_KEY)).toBeNull()
        expect(axiosMock.history.post).toHaveLength(0) // user still confirms; nothing auto-submits
    })

    it('opens with an empty form when nothing was saved', async () => {
        const wrapper = await openModal({ loggedIn: true })

        expect(wrapper.vm.domain).toBe('')
        expect(wrapper.vm.selectedProduct).toBeNull()
    })

    it('lists the trials not used yet, labelled with their days', async () => {
        const wrapper = await openModal({ loggedIn: true })

        expect(wrapper.vm.products.map(p => p.id)).toEqual([10, 11, 12])
        expect(wrapper.vm.products[2].label).toBe('message.trial_product_option') // the i18n mock returns the key
    })

    it('a store card opens it on its own product', async () => {
        const wrapper = await openModal({ loggedIn: true, productId: 12 })

        expect(wrapper.vm.selectedProduct.id).toBe(12)
        expect(wrapper.vm.isCloud).toBe(false)
    })

    it('a self-hosted trial sends only the product and links to the order', async () => {
        axiosMock.onPost('free-trial/start').reply(200, { data: { order_id: 55 } })
        const wrapper = await openModal({ loggedIn: true, productId: 12 })

        await wrapper.vm.submit()
        await flushPromises()

        expect(JSON.parse(axiosMock.history.post[0].data)).toEqual({ product_id: 12 })
        expect(wrapper.vm.created).toMatchObject({ orderId: 55, siteUrl: '' })
    })

    it('a cloud trial needs its site name first', async () => {
        const wrapper = await openModal({ loggedIn: true, productId: 10 })

        await wrapper.vm.submit()

        expect(axiosMock.history.post).toHaveLength(0)
        expect(wrapper.vm.errors.domain).toBeTruthy()
    })

    it('ignores broken saved data instead of crashing', async () => {
        sessionStorage.setItem(PENDING_TRIAL_KEY, '{not json')

        const wrapper = await openModal({ loggedIn: true })

        expect(wrapper.vm.domain).toBe('')
        expect(sessionStorage.getItem(PENDING_TRIAL_KEY)).toBeNull()
    })
})
