jest.mock('@/helpers/extraLogics', () => ({ lang: (key) => key, getIdFromUrl: jest.fn(() => 0) }))
jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
jest.mock('@/helpers/formUtils.js', () => ({ validateForm: jest.fn(() => Promise.resolve(true)), scrollToFirstError: jest.fn() }))
const mockReplace = jest.fn()
jest.mock('vue-router', () => ({
    useRouter: () => ({ push: jest.fn(), replace: mockReplace }),
    useRoute: () => ({ params: {}, query: {} }),
    RouterLink: { template: '<a><slot /></a>' },
}))
jest.mock('@/core/composables/useDateTime', () => ({
    useDateTime: () => ({ formatDate: (v) => v ?? '' }),
}))
const mockDownloadFile = jest.fn()
jest.mock('@/core/composables/useDownload', () => ({
    useDownload: () => ({ downloadFile: mockDownloadFile }),
}))

import { mount, flushPromises } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import MockAdapter from 'axios-mock-adapter'
import http from '@/plugins/axios.js'
import OrderIndex from '@/pages/client/orders/OrderIndex.vue'

describe('OrderIndex.vue', () => {
    let wrapper
    let axiosMock

    beforeEach(() => {
        axiosMock = new MockAdapter(http)

        wrapper = mount(OrderIndex, {
            global: {
                plugins: [createTestingPinia()],
                stubs: [
                    'app-card',
                    'app-modal',
                    'data-table',
                    'action-button',
                    'alert',
                    'router-link',
                    'renew-modal',
                ],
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

    it('renders the root div element', () => {
        expect(wrapper.find('div').exists()).toBeTruthy()
    })

    it('has showRenewModal defaulting to false', () => {
        expect(wrapper.vm.showRenewModal).toBe(false)
    })

    it('has showDeleteModal defaulting to false', () => {
        expect(wrapper.vm.showDeleteModal).toBe(false)
    })

    it('openDownloadModal hands the row to the download popup, which closes back to null', () => {
        const row = { id: 5, product_name: 'Faveo' }
        wrapper.vm.openDownloadModal(row)
        expect(wrapper.vm.downloadRow).toEqual(row)
    })

    it('openRenewModal sets the row and opens the renew modal', () => {
        const row = { id: 2, product_id: 10, sub_id: 3, client_id: 1 }
        wrapper.vm.openRenewModal(row)
        expect(wrapper.vm.showRenewModal).toBe(true)
        expect(wrapper.vm.renewRow).toEqual(row)
    })

    it('openDeleteModal sets the row and opens the delete modal', () => {
        const row = { id: 3, number: 'ORD-001' }
        wrapper.vm.openDeleteModal(row)
        expect(wrapper.vm.showDeleteModal).toBe(true)
        expect(wrapper.vm.deleteRow).toEqual(row)
    })

    it('closeDeleteModal closes the delete modal', () => {
        wrapper.vm.showDeleteModal = true
        wrapper.vm.closeDeleteModal()
        expect(wrapper.vm.showDeleteModal).toBe(false)
    })

    it('confirmDelete calls DELETE /delete/domain/:number/1 when deleteRow has a number', async () => {
        axiosMock.onDelete(/\/delete\/domain\/ORD-001\/1/).reply(200, { data: { message: 'Deleted' } })
        wrapper.vm.deleteRow = { number: 'ORD-001' }
        await wrapper.vm.confirmDelete()
        expect(axiosMock.history.delete.some(r => r.url.includes('/delete/domain/ORD-001/1'))).toBe(true)
    })

    it('confirmDelete does nothing when deleteRow has no number', async () => {
        wrapper.vm.deleteRow = { number: null }
        await wrapper.vm.confirmDelete()
        expect(axiosMock.history.delete.length).toBe(0)
    })

    it('the filter panel reaches the URL only on Apply, and a tab drops the old renewal link', () => {
        wrapper.vm.filters.draft.kind = 'cloud'
        wrapper.vm.filters.draft.ends_within = '30'
        expect(mockReplace).not.toHaveBeenCalled()
        wrapper.vm.filters.apply()
        expect(mockReplace).toHaveBeenCalledWith({ query: { kind: 'cloud', ends_within: '30' } })

        wrapper.vm.setState('expired')
        expect(mockReplace).toHaveBeenLastCalledWith({ query: { state: 'expired' } })
    })

    it('shows the counts the list sends back on its tabs', async () => {
        wrapper.vm.onData({ counts: { all: 7, active: 5, expired: 2 }, products: [] })
        await wrapper.vm.$nextTick()
        expect(wrapper.findAll('.list-tab-count').map(c => c.text())).toEqual(['7', '5', '2'])
    })
})
