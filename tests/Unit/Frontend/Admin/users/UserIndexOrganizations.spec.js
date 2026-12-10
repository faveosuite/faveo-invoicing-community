jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
const mockReplace = jest.fn()
jest.mock('vue-router', () => {
    const { h } = require('vue')
    return {
        useRouter: () => ({ push: jest.fn(), replace: mockReplace }),
        useRoute: () => ({ path: '/users', params: {}, query: { organization_id: '41' } }),
        RouterLink: { name: 'RouterLink', props: ['to'], render() { return h('a', { href: String(this.to) }, this.$slots.default?.()) } },
    }
})
jest.mock('@/core/composables/useDateTime', () => ({ useDateTime: () => ({ formatDate: (v) => v }) }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import UserIndex from '@/pages/admin/users/UserIndex.vue'

function mountIndex() {
    const wrapper = mount(UserIndex, {
        global: {
            plugins: [createTestingPinia()],
            stubs: { DataTable: true, AppAlert: true, DeleteModal: true, 'action-button': true, ColumnSelector: true, UserFilter: true, UserTableActions: true, BulkActionIcons: true, 'router-link': false, RouterLink: false },
            directives: { tooltip: {} },
        },
    })
    wrapper.vm.dtRef = { refresh: jest.fn() }
    return wrapper
}

describe('UserIndex.vue organisations', () => {
    beforeEach(() => {
        globalThis.mockHttp.onGet(/\/organizations\/41$/).reply(200, { data: { id: 41, name: 'Acme Ltd' } })
    })

    it('asks the list for organisations and keeps the organisation filter from the link', () => {
        const wrapper = mountIndex()

        const params = wrapper.vm.tableOptions.requestAdapter({ page: 1, limit: 10, query: '' })

        expect(params.with_organizations).toBe(1)
        expect(params.organization_id).toBe('41')
    })

    it('says which organisation the list is narrowed to and can clear it', async () => {
        const wrapper = mountIndex()
        await flushPromises()

        const banner = wrapper.find('[data-test="org-filter-banner"]')
        expect(banner.attributes('role')).toBe('status')
        expect(banner.find('a').attributes('href')).toBe('/organizations/41')
        expect(banner.text()).toContain('Acme Ltd')

        await wrapper.find('[data-test="clear-org-filter"]').trigger('click')
        expect(wrapper.find('[data-test="org-filter-banner"]').exists()).toBe(false)
        expect(wrapper.vm.tableOptions.requestAdapter({ page: 1 }).organization_id).toBeUndefined()
        // The address bar drops it too, so it no longer claims a filter the list does not apply.
        expect(mockReplace).toHaveBeenLastCalledWith({ query: {} })
    })

    it('shows organisation chips under the client name', () => {
        const wrapper = mountIndex()
        const row = { id: 7, first_name: 'Jane', last_name: 'Doe', organizations: [{ id: 41, name: 'Acme Ltd', is_primary: true }, { id: 42, name: 'Globex', is_primary: false }] }

        const cell = mount({ render: () => wrapper.vm.tableOptions.templates.name(null, row) }, { global: { stubs: { 'router-link': false, RouterLink: false } } })

        const hrefs = cell.findAll('a').map(a => a.attributes('href'))
        expect(hrefs).toEqual(['/users/7', '/organizations/41', '/organizations/42'])
        expect(cell.find('[data-test="org-chip-primary"]').exists()).toBe(true)
    })

    it('shows just the name for a client without organisations', () => {
        const wrapper = mountIndex()

        const cell = mount({ render: () => wrapper.vm.tableOptions.templates.name(null, { id: 8, first_name: 'Solo', last_name: '', organizations: [] }) }, { global: { stubs: { 'router-link': false, RouterLink: false } } })

        expect(cell.findAll('a')).toHaveLength(1)
        expect(cell.find('[data-test="org-chips"]').exists()).toBe(false)
    })
})
