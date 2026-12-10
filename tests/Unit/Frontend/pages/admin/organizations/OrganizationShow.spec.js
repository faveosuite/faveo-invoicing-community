jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
jest.mock('vue-router', () => ({
    useRoute: () => ({ params: { id: '41' }, query: {} }),
    useRouter: () => ({ push: jest.fn() }),
    RouterLink: { template: '<a><slot /></a>' },
}))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import OrganizationShow from '@/pages/admin/organizations/OrganizationShow.vue'

const organization = {
    id: 41, name: 'Acme Ltd', domains: ['acme.test'], account_manager: null, notes: null, members_count: 1,
    external_refs: [{ system: 'faveo_helpdesk', system_label: 'Faveo Helpdesk', external_id: '1207', external_url: null }],
}

function mountPage() {
    return mount(OrganizationShow, {
        global: {
            plugins: [createTestingPinia()],
            stubs: ['loader', 'DataTable', 'DeleteModal', 'OrganizationMembers', 'action-button', 'router-link'],
            directives: { tooltip: {} },
        },
    })
}

describe('OrganizationShow.vue', () => {
    beforeEach(() => {
        globalThis.mockHttp.onGet(/\/organizations\/41$/).reply(200, { data: organization })
        globalThis.mockHttp.onGet(/\/organizations\/41\/summary$/).reply(200, { data: { currencies: [] } })
        globalThis.mockHttp.onGet(/\/organizations\/41\/activity$/).reply(200, { data: { data: [
            { id: 2, description: 'Organisation member added', summary: 'Member added: Jane Doe <jane@acme.test>', causer: 'Admin', created_at: '2026-12-10T10:00:00Z' },
            { id: 1, description: 'Organisation created', causer: 'Admin', created_at: '2026-12-10T09:00:00Z' },
        ] } })
    })

    it('shows the external system by its readable name', async () => {
        const wrapper = mountPage()
        await flushPromises()

        const refs = wrapper.find('[data-test="external-refs"]').text()
        expect(refs).toContain('Faveo Helpdesk #1207')
        expect(refs).not.toContain('faveo_helpdesk')
    })

    it('shows how the organisation was created without the raw source key', async () => {
        globalThis.mockHttp.onGet(/\/organizations\/41$/).reply(200, { data: { ...organization, source: 'api' } })
        const original = globalThis.__
        globalThis.__ = (key) => ({ 'organizations.source_api': 'Created through the API' })[key] ?? key
        try {
            const wrapper = mountPage()
            await flushPromises()

            expect(wrapper.find('[data-test="org-source"]').text()).toBe('Created through the API')
        } finally {
            globalThis.__ = original
        }
    })

    it('asks to unlink using the readable name and deletes by the system id', async () => {
        const wrapper = mountPage()
        await flushPromises()

        await wrapper.find('[data-test="external-refs"] button').trigger('click')
        const modal = wrapper.findComponent({ name: 'DeleteModal' })
        expect(modal.attributes('deleteurl')).toBe('/organizations/41/external-refs/faveo_helpdesk')
        // __() returns the key in tests; the label passed to it is the readable one.
        expect(wrapper.vm.unlinkRef.system_label).toBe('Faveo Helpdesk')
    })

    it('shows activity in plain words, naming the member', async () => {
        const wrapper = mountPage()
        await flushPromises()

        wrapper.vm.activate('activity')
        await flushPromises()

        const text = wrapper.find('[data-test="activity"]').text()
        expect(text).toContain('Member added: Jane Doe <jane@acme.test>')
        expect(text).toContain('Organisation created')
    })
})
