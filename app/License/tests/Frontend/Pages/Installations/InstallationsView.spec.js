jest.mock('@/helpers/extraLogics', () => ({ lang: (key) => key, getIdFromUrl: jest.fn(() => 1) }))
jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
jest.mock('@/core/composables/useDateTime', () => ({ useDateTime: () => ({ formatDateTime: (v) => v, formatDate: (v) => v }) }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import MockAdapter from 'axios-mock-adapter'
import http from '@/plugins/axios.js'
import InstallationsView from '../../../../../Resources/js/Pages/Installations/InstallationsView.vue'

const installationFixture = {
    id: 1, installation_domain: 'example.com', installation_ip: '1.2.3.4', // NOSONAR
    installation_status: 1, product_title: 'Product A',
    license_code: 'LIC-001', license_id: 5,
}

describe('InstallationsView.vue', () => {
    let wrapper
    let axiosMock

    beforeEach(() => {
        axiosMock = new MockAdapter(http)
        axiosMock.onGet(/\/api\/admin\/installationView\//).reply(200, { data: installationFixture })
        wrapper = mount(InstallationsView, {
            global: {
                plugins: [createTestingPinia()],
                stubs: ['AppAlert', 'DataTable', 'table-actions', 'inline-loader', 'action-button', 'AppModal'],
            },
        })
    })

    afterEach(() => {
        axiosMock.restore()
    })

    it('is a vue instance', () => {
        expect(wrapper.exists()).toBeTruthy()
    })

    it('renders the card structure', () => {
        expect(wrapper.find('.card').exists()).toBe(true)
    })

    it('fetches installation data on mount', async () => {
        await flushPromises()
        expect(axiosMock.history.get.length).toBeGreaterThan(0)
        expect(axiosMock.history.get[0].url).toContain('/api/admin/installationView/')
    })

    it('loading is false after data loads', async () => {
        await flushPromises()
        expect(wrapper.vm.loading).toBe(false)
    })

    it('populates installation_domain after fetch', async () => {
        await flushPromises()
        expect(wrapper.vm.installation_domain).toBe('example.com')
    })

    it('populates installation_ip after fetch', async () => {
        await flushPromises()
        expect(wrapper.vm.installation_ip).toBe('1.2.3.4') // NOSONAR
    })

    it('populates product_title after fetch', async () => {
        await flushPromises()
        expect(wrapper.vm.product_title).toBe('Product A')
    })

    it('populates license_code after fetch', async () => {
        await flushPromises()
        expect(wrapper.vm.license_code).toBe('LIC-001')
    })

    it('handles fetch error gracefully', async () => {
        axiosMock.onGet(/\/api\/admin\/installationView\//).reply(500, { message: 'Error' })
        wrapper = mount(InstallationsView, {
            global: {
                plugins: [createTestingPinia()],
                stubs: ['AppAlert', 'DataTable', 'table-actions', 'inline-loader', 'action-button', 'AppModal'],
            },
        })
        await flushPromises()
        expect(wrapper.vm.loading).toBe(false)
    })

    // ── Delete modal ──────────────────────────────────────────────────────────

    it('showDeleteModal toggles showModal to true', () => {
        expect(wrapper.vm.showModal).toBe(false)
        wrapper.vm.showDeleteModal()
        expect(wrapper.vm.showModal).toBe(true)
    })

    it('onClose sets showModal to false', () => {
        wrapper.vm.showDeleteModal()
        wrapper.vm.onClose()
        expect(wrapper.vm.showModal).toBe(false)
    })

    it('onDeleted can be called without throwing', () => {
        expect(() => wrapper.vm.onDeleted()).not.toThrow()
    })

    // ── Plugins and links ─────────────────────────────────────────────────────

    it('a plugin has only its license checks, and links to the product it runs with', async () => {
        await flushPromises()
        expect(wrapper.vm.tab).toBe('plugins')
        expect(wrapper.findAll('.nav-link')).toHaveLength(2)
        wrapper.vm.updateStatesWithData({ is_plugin: true, installed_with: { id: 9, name: 'Helpdesk' } })
        await wrapper.vm.$nextTick()
        expect(wrapper.vm.tab).toBe('checks')
        expect(wrapper.findAll('.nav-link')).toHaveLength(1)
        expect(wrapper.find('a[href$="/admin/installations/9/view"]').text()).toBe('Helpdesk')
    })

    it('says which license a plugin uses, and dashes for what is unknown', () => {
        const { license_used, version, last_check_in } = wrapper.vm.options.templates
        expect(license_used(null, { own_license: { id: 4, code: 'ABCD1234' } }).props.to).toBe('/licenses/4/view')
        expect([license_used, version, last_check_in].map(cell => cell(null, {}))).toEqual(['same_as_product', '—', '—'])
    })
})
