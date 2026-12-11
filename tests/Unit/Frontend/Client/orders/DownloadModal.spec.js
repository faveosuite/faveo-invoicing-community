jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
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
import DownloadModal from '@/pages/client/orders/components/DownloadModal.vue'

describe('DownloadModal.vue', () => {
    let axiosMock
    const mountWith = (order) => mount(DownloadModal, {
        props: { order },
        global: { plugins: [createTestingPinia()], stubs: ['app-modal', 'data-table', 'alert', 'loader'] },
    })

    beforeEach(() => {
        axiosMock = new MockAdapter(http)
    })

    afterEach(() => {
        axiosMock.restore()
        jest.clearAllMocks()
    })

    it('has no versions URL without an order', () => {
        expect(mountWith(null).vm.downloadVersionsUrl).toBeNull()
    })

    it('opening for an order loads its featured versions and the updates-ended notice', async () => {
        axiosMock.onGet(/\/get-versions\/7/).reply(200, { data: {
            data: [], total: 0,
            featured: [{ version: 'v10.2.2', release_type: 'official', can_download: true }],
            updates_ended_on: '2026-07-01 00:00:00',
        } })
        const wrapper = mountWith({ id: 7, product_name: 'Helpdesk Pro' })
        await flushPromises()

        expect(wrapper.vm.downloadVersionsUrl).toContain('/get-versions/7')
        expect(wrapper.vm.featured.map(v => v.version)).toEqual(['v10.2.2'])
        expect(wrapper.vm.versionsMeta).toEqual({ updates_ended_on: '2026-07-01 00:00:00', has_previous: false })
        expect(wrapper.vm.versionsLoading).toBe(false)
    })

    it('downloadVersion closes the popup and starts the download with the product name', () => {
        const wrapper = mountWith({ id: 7, product_name: 'Helpdesk Pro' })
        wrapper.vm.downloadVersion({ version: 'v10.2.2', download_url: '/download/7/3' })

        expect(wrapper.emitted('close')).toHaveLength(1)
        expect(mockDownloadFile).toHaveBeenCalledWith('/download/7/3', 'Helpdesk Pro v10.2.2')
    })

    it('renew from the popup closes it and asks to renew that order', () => {
        const order = { id: 7, product_name: 'Helpdesk Pro' }
        const wrapper = mountWith(order)
        wrapper.vm.renewFromVersions()

        expect(wrapper.emitted('close')).toHaveLength(1)
        expect(wrapper.emitted('renew')[0]).toEqual([order])
    })

    it('labels one card "latest", or official + release candidate when the latest is an RC', () => {
        const wrapper = mountWith(null)
        wrapper.vm.featured = [{ version: 'v10.2.2', release_type: 'official' }]
        expect(wrapper.vm.featuredLabel(wrapper.vm.featured[0])).toBe('message.latest_version')

        wrapper.vm.featured = [{ version: 'v10.3.0.RC.1', release_type: 'pre_release' }, { version: 'v10.2.1', release_type: 'official' }]
        expect(wrapper.vm.featuredLabel(wrapper.vm.featured[0])).toBe('message.latest_release_candidate')
        expect(wrapper.vm.featuredLabel(wrapper.vm.featured[1])).toBe('message.latest_official_version')
    })

    it('offers "show more" on release notes only when their text is long', () => {
        const wrapper = mountWith(null)
        expect(wrapper.vm.longNotes({ description: `<p>${'word '.repeat(60)}</p>` })).toBe(true)
        expect(wrapper.vm.longNotes({ description: '<b>Short fix</b>' })).toBe(false)
        expect(wrapper.vm.longNotes({ description: null })).toBe(false)
    })

    it('marks RC and Beta as previews with a not-for-live-use hint; official as recommended', () => {
        const wrapper = mountWith(null)
        expect(wrapper.vm.isPreview({ release_type: 'pre_release' })).toBe(true)
        expect(wrapper.vm.isPreview({ release_type: 'beta' })).toBe(true)
        expect(wrapper.vm.isPreview({ release_type: 'official' })).toBe(false)
        expect(wrapper.vm.releaseHint({ release_type: 'pre_release' })).toBe('message.release_hint_pre_release')
        expect(wrapper.vm.releaseHint({ release_type: 'beta' })).toBe('message.release_hint_beta')
        expect(wrapper.vm.releaseHint({ release_type: 'official' })).toBe('message.release_hint_official')
    })
})
