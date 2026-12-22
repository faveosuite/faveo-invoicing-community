jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
const mockReplace = jest.fn()
let mockQuery = { organization_id: '41' }
jest.mock('vue-router', () => {
    const { h } = require('vue')
    return {
        useRouter: () => ({ push: jest.fn(), replace: mockReplace }),
        useRoute: () => ({ path: '/users', params: {}, query: mockQuery }),
        RouterLink: { name: 'RouterLink', props: ['to'], render() { return h('a', { href: String(this.to) }, this.$slots.default?.()) } },
    }
})
jest.mock('@/core/composables/useDateTime', () => ({ useDateTime: () => ({ formatDate: (v) => v }) }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import UserIndex from '@/pages/admin/users/UserIndex.vue'
import { errorHandler } from '@/helpers/responseHandler'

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
        mockQuery = { organization_id: '41' }
        globalThis.mockHttp.onGet(/\/organizations\/41$/).reply(200, { data: { id: 41, name: 'Acme Ltd' } })
    })

    it.each([
        ['a deleted organisation', '96'],
        ['a malformed id', 'abc'],
    ])('says in words when the list is filtered by %s, never "#id"', async (_, id) => {
        mockQuery = { organization_id: id }
        globalThis.mockHttp.onGet(/\/organizations\/96$/).reply(404, { success: false, message: 'Record not found', code: 'not_found' })
        const wrapper = mountIndex()
        await flushPromises()

        const banner = wrapper.find('[data-test="org-filter-banner"]')
        expect(banner.find('[data-test="org-filter-missing"]').text()).toBe('organizations.filter_organization_missing')
        expect(banner.text()).not.toContain(`#${id}`)
        expect(banner.find('a').exists()).toBe(false)
        // A malformed id is not even asked for.
        if (id === 'abc') expect(globalThis.mockHttp.history.get.some(r => r.url.includes('/organizations/abc'))).toBe(false)
        // It can still be cleared.
        expect(banner.find('[data-test="clear-org-filter"]').exists()).toBe(true)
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
        expect(banner.element.tagName).toBe('OUTPUT') // implicit role=status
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

    it('reports a failed lookup of the organisation, but not a missing one (the banner says that)', async () => {
        errorHandler.mockClear()
        globalThis.mockHttp.onGet(/\/organizations\/41$/).reply(500)
        const wrapper = mountIndex()
        await flushPromises()
        expect(errorHandler).toHaveBeenCalledWith(expect.anything(), 'users-index')
        expect(wrapper.find('[data-test="org-filter-missing"]').exists()).toBe(false)

        errorHandler.mockClear()
        globalThis.mockHttp.onGet(/\/organizations\/41$/).reply(404)
        mountIndex()
        await flushPromises()
        expect(errorHandler).not.toHaveBeenCalled()
    })
})
