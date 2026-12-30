jest.mock('@/helpers/extraLogics', () => ({ lang: (key) => key, getIdFromUrl: jest.fn(() => 1) }))
jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
jest.mock('vue-router', () => ({ useRouter: () => ({ push: jest.fn() }), useRoute: () => ({ params: {}, query: {} }), RouterLink: { template: '<a><slot/></a>' } }))
jest.mock('@/core/composables/useDateTime', () => ({ useDateTime: () => ({ formatDateTime: (v) => v, formatDate: (v) => v }) }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import MockAdapter from 'axios-mock-adapter'
import http from '@/plugins/axios.js'
import LicensesView from '../../../../../Resources/js/Pages/License/LicensesView.vue'

const licenseFixture = {
    id: 1, license_code: 'LIC-001', license_status: 1,
    client_email: 'test@example.com', client_id: 5,
    product_title: 'Product A', product_id: 2,
    license_domain: 'example.com', license_ip: '1.2.3.4', // NOSONAR
    installation_counts: 3, license_expire_date: '2025-12-31',
}

describe('LicensesView.vue', () => {
    let wrapper
    let axiosMock

    beforeEach(() => {
        axiosMock = new MockAdapter(http)
        axiosMock.onGet(/\/api\/admin\/licenseView\//).reply(200, { data: licenseFixture })
        wrapper = mount(LicensesView, {
            global: {
                plugins: [createTestingPinia()],
                stubs: ['AppAlert', 'DataTable', 'table-actions', 'inline-loader', 'action-button', 'delete-modal'],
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

    it('fetches license data on mount', async () => {
        await flushPromises()
        expect(axiosMock.history.get.length).toBeGreaterThan(0)
        expect(axiosMock.history.get[0].url).toContain('/api/admin/licenseView/')
    })

    it('loading is false after data loads', async () => {
        await flushPromises()
        expect(wrapper.vm.loading).toBe(false)
    })

    it('populates license_code after successful fetch', async () => {
        await flushPromises()
        expect(wrapper.vm.license_code).toBe('LIC-001')
    })

    it('populates client_email after successful fetch', async () => {
        await flushPromises()
        expect(wrapper.vm.client_email).toBe('test@example.com')
    })

    it('populates product_title after successful fetch', async () => {
        await flushPromises()
        expect(wrapper.vm.product_title).toBe('Product A')
    })

    it('populates installation_counts after successful fetch', async () => {
        await flushPromises()
        expect(wrapper.vm.installation_counts).toBe(3)
    })

    it('handles fetch error gracefully', async () => {
        axiosMock.onGet(/\/api\/admin\/licenseView\//).reply(500, { message: 'Error' })
        wrapper = mount(LicensesView, {
            global: {
                plugins: [createTestingPinia()],
                stubs: ['AppAlert', 'DataTable', 'table-actions', 'inline-loader', 'action-button', 'delete-modal'],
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

    it('showDeleteModal toggles showModal off when called twice', () => {
        wrapper.vm.showDeleteModal()
        wrapper.vm.showDeleteModal()
        expect(wrapper.vm.showModal).toBe(false)
    })

    it('onClose sets showModal to false', () => {
        wrapper.vm.showDeleteModal()
        expect(wrapper.vm.showModal).toBe(true)
        wrapper.vm.onClose()
        expect(wrapper.vm.showModal).toBe(false)
    })

    it('onDeleted can be called without throwing', () => {
        expect(() => wrapper.vm.onDeleted()).not.toThrow()
    })

    // ── Tab switching ─────────────────────────────────────────────────────────

    it('activeTab defaults to installations', () => {
        expect(wrapper.vm.activeTab).toBe('installations')
    })

    it('shows its installations, checks and past sites, each from its own address', async () => {
        await flushPromises()
        expect(wrapper.findAll('.nav-link')).toHaveLength(3)
        expect(wrapper.find('data-table-stub').attributes('url')).toBe('/api/admin/licenseInstallation/1')
        await wrapper.findAll('.nav-link')[2].trigger('click')
        expect(wrapper.find('data-table-stub').attributes('url')).toBe('/api/admin/licensePastInstallations/1')
        await wrapper.findAll('.nav-link')[1].trigger('click')
        expect(wrapper.find('data-table-stub').attributes('url')).toBe('/api/admin/licenseChecks/1')
    })

    it('installation rows link to the installation and warn when its plugins go too', () => {
        const { data: [row], count } = wrapper.vm.installationOptions.responseAdapter({ data: { data: { data: [{ id: 3, deletes_plugins: true }], total: 1 } } })
        expect(row).toMatchObject({ edit_url: '/installations/3/edit', view_url: '/installations/3/view', idVal: 3, modalMessage: 'installation_delete_confirm' })
        expect(count).toBe(1)
    })

    it('shows dashes for what an installation or a past site does not have', () => {
        const now = wrapper.vm.installationOptions.templates
        const past = wrapper.vm.pastOptions.templates
        const cells = ['installation_domain', 'installation_ip', 'version', 'plugins_count', 'last_check_in'].map(name => now[name](null, {}))
        expect([...cells, past.version_number(null, {}), past.installation_last_active_date(null, {})]).toEqual(Array(7).fill('—'))
        expect(now.installation_domain(null, { installation_domain: 'site.com' }).props.href).toBe('https://site.com')
    })

    it('shows the rarely used rules only when they are set', async () => {
        await flushPromises()
        expect(wrapper.text()).toContain('license_ip') // the fixture has one
        expect(wrapper.text()).not.toContain('licensed_machine_id')
    })

    // ── copyCommand ───────────────────────────────────────────────────────────

    it('copyCommand sets copied to true then resets after timer', async () => {
        jest.useFakeTimers()
        Object.assign(navigator, { clipboard: { writeText: jest.fn() } })
        await flushPromises()
        wrapper.vm.copyCommand()
        expect(wrapper.vm.copied).toBe(true)
        jest.advanceTimersByTime(2001)
        await wrapper.vm.$nextTick()
        expect(wrapper.vm.copied).toBe(false)
    })

    describe('updateStatesWithData()', () => {
        const FULL = {
            product_title: 'P', client_email: 'e@x.test', client_id: 9, latest_call_backs: [{ id: 1 }],
            license_date: '2024-01-01', license_limit: 4, license_expire_date: '2025-01-01',
            license_ip: '10.0.0.1', license_domain: 'd.test', license_machine_id: 'M1', // NOSONAR
            license_code: 'C1', license_status: 2, installation_counts: 5, license_order_number: 777,
            license_order_id: 88, product_id: 3, id: 42,
        }
        const state = vm => ({
            product_title: vm.product_title, client_email: vm.client_email, client_id: vm.client_id,
            latest_call_backs: vm.latest_call_backs, license_date: vm.license_date, installation_limit: vm.installation_limit,
            license_expire_date: vm.license_expire_date, license_ip: vm.license_ip, license_domain: vm.license_domain,
            license_machine_id: vm.license_machine_id, license_code: vm.license_code, license_status: vm.license_status,
            installation_counts: vm.installation_counts,
            license_order_number: vm.license_order_number, license_order_id: vm.license_order_id,
            product_id: vm.product_id, license_id: vm.license_id,
        })

        it('copies every field from the response', async () => {
            await flushPromises()
            wrapper.vm.updateStatesWithData(FULL)

            expect(state(wrapper.vm)).toEqual({
                product_title: 'P', client_email: 'e@x.test', client_id: 9, latest_call_backs: [{ id: 1 }],
                license_date: '2024-01-01', installation_limit: 4, license_expire_date: '2025-01-01',
                license_ip: '10.0.0.1', license_domain: 'd.test', license_machine_id: 'M1', // NOSONAR
                license_code: 'C1', license_status: 2, installation_counts: 5, license_order_number: 777,
                license_order_id: 88, product_id: 3, license_id: 42,
            })
        })

        it('keeps earlier values for missing fields, but blanks the name/email/client and order id', async () => {
            await flushPromises()
            wrapper.vm.updateStatesWithData(FULL)
            wrapper.vm.updateStatesWithData({ license_limit: 0, license_status: 0, license_code: '' })

            expect(state(wrapper.vm)).toEqual({
                ...state({ ...FULL, installation_limit: 4, license_id: 42 }),
                product_title: '', client_email: '', client_id: '', license_order_id: null,
                installation_limit: 0, license_status: 0, license_code: 'C1', license_id: 42,
            })
        })
    })
})
