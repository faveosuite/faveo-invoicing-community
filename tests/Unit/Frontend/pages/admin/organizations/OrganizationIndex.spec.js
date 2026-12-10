jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
jest.mock('@/core/composables/useDateTime', () => ({ useDateTime: () => ({ formatDate: (v) => v }) }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import OrganizationIndex from '@/pages/admin/organizations/OrganizationIndex.vue'

function mountIndex() {
    return mount(OrganizationIndex, {
        global: {
            plugins: [createTestingPinia()],
            stubs: ['AppAlert', 'DataTable', 'DeleteModal', 'BulkActionIcons', 'TextField', 'action-button', 'router-link'],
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
})
