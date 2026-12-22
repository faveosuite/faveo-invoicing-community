jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
jest.mock('@/core/composables/useDateTime', () => ({ useDateTime: () => ({ formatDate: (v) => v }) }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import OrganizationIndex from '@/pages/admin/organizations/OrganizationIndex.vue'

const STUBS = ['AppAlert', 'DataTable', 'DeleteModal', 'BulkActionIcons', 'TextField', 'DynamicSelect', 'action-button', 'router-link']

function mountIndex(extraStubs = {}) {
    return mount(OrganizationIndex, {
        global: {
            plugins: [createTestingPinia()],
            stubs: { ...Object.fromEntries(STUBS.map(name => [name, true])), ...extraStubs },
            directives: { tooltip: {} },
        },
    })
}

describe('OrganizationIndex.vue', () => {
    it('explains organisations and where to start when there are none', async () => {
        globalThis.mockHttp.onGet(/\/organizations$/).reply(200, { data: { data: [], total: 0 } })
        const wrapper = mountIndex()
        await flushPromises()

        const onboarding = wrapper.find('[data-test="onboarding"]')
        expect(onboarding.text()).toContain('organizations.no_organizations_hint')
        expect(onboarding.findAll('router-link-stub').map(l => l.attributes('to'))).toEqual(['/organizations/create', '/organizations/suggestions'])
        expect(globalThis.mockHttp.history.get[0].params).toEqual({ limit: 1 })
    })

    it('does not show the guidance once organisations exist', async () => {
        globalThis.mockHttp.onGet(/\/organizations$/).reply(200, { data: { data: [{ id: 1 }], total: 3 } })
        const wrapper = mountIndex()
        await flushPromises()

        expect(wrapper.find('[data-test="onboarding"]').exists()).toBe(false)
    })

    it('gives the icon-only header tools accessible names', () => {
        globalThis.mockHttp.onGet(/\/organizations$/).reply(200, { data: { data: [], total: 1 } })
        const wrapper = mountIndex()

        const filter = wrapper.find('[data-test="toggle-filter"]')
        expect(filter.attributes('aria-label')).toBe('message.filter')
        expect(filter.attributes('aria-expanded')).toBe('false')
        const links = wrapper.findAll('router-link-stub').map(l => l.attributes('aria-label'))
        expect(links).toEqual(expect.arrayContaining(['organizations.suggestions', 'organizations.create']))
    })

    it('words the bulk delete question for one organisation or several', async () => {
        globalThis.mockHttp.onGet(/\/organizations$/).reply(200, { data: { data: [{ id: 1 }], total: 3 } })
        const wrapper = mountIndex()
        await flushPromises()

        wrapper.vm.$.setupState.pendingBulkDelete = { ids: [4] }
        await flushPromises()
        expect(wrapper.find('delete-modal-stub').attributes('message')).toBe('organizations.delete_selected_confirm_one')

        wrapper.vm.$.setupState.pendingBulkDelete = { ids: [4, 5] }
        await flushPromises()
        expect(wrapper.find('delete-modal-stub').attributes('message')).toBe('organizations.delete_selected_confirm')
    })

    it('shows the sales manager column and filters the list by sales manager', async () => {
        globalThis.mockHttp.onGet(/\/organizations$/).reply(200, { data: { data: [{ id: 1 }], total: 3 } })
        const refresh = jest.fn()
        const wrapper = mountIndex({ DataTable: { template: '<div />', methods: { refresh } } })
        await flushPromises()
        const state = wrapper.vm.$.setupState

        expect(state.columns).toContain('sales_manager')
        expect(state.tableOptions.headings.sales_manager).toBe('organizations.sales_manager')
        expect(state.tableOptions.templates.sales_manager(null, { sales_manager: { id: 9, name: 'Sam Seller' } })).toBe('Sam Seller')
        expect(state.tableOptions.templates.sales_manager(null, { sales_manager: null })).toBe('—')

        await wrapper.find('[data-test="toggle-filter"]').trigger('click')
        expect(wrapper.find('[data-test="sales-manager-filter"] dynamic-select-stub').attributes('apiendpoint')).toBe('/search-admins')

        state.filters.sales_manager = { id: 9, name: 'Sam Seller' }
        state.applyFilters()
        expect(state.activeFilters).toEqual({ sales_manager_id: 9 })
        expect(refresh).toHaveBeenCalled()

        state.resetFilters()
        expect(state.activeFilters).toEqual({})
        expect(state.filters.sales_manager).toBeNull()
    })
})
