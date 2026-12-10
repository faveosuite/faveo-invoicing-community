jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))

import { mount, RouterLinkStub } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import OrganizationSuggestions from '@/pages/admin/organizations/OrganizationSuggestions.vue'

const PAGE = {
    data: {
        current_page: 1,
        last_page: 1,
        data: [
            { id: 5, name: 'Acme Ltd', domain: 'acme.test', strength: 'strong', members_count: 12, status: 'pending',
              members: [{ id: 1, name: 'Jane Doe', email: 'jane@acme.test' }] },
        ],
    },
}

function mountPage() {
    return mount(OrganizationSuggestions, {
        global: {
            plugins: [createTestingPinia()],
            stubs: { AppAlert: true, AppModal: true, DynamicSelect: true, 'action-button': true, loader: true, RouterLink: RouterLinkStub },
            directives: { tooltip: {} },
        },
    })
}

describe('OrganizationSuggestions.vue', () => {
    beforeEach(() => {
        globalThis.mockHttp.onGet(/\/organization-suggestions/).reply(200, PAGE)
    })

    it('lists pending suggestions with members and strength', async () => {
        const wrapper = mountPage()
        await flushPromises()

        const row = wrapper.find('[data-test="suggestion-5"]')
        expect(row.text()).toContain('acme.test')
        expect(row.text()).toContain('jane@acme.test')
        expect(row.find('.badge').classes()).toContain('bg-success')
        expect(globalThis.mockHttp.history.get[0].params.status).toBe('pending')
    })

    it('gives the icon-only Refresh button an accessible name', async () => {
        const wrapper = mountPage()
        await flushPromises()

        const btn = wrapper.find('[data-test="refresh"]')
        expect(btn.attributes('aria-label')).toBe('organizations.refresh_suggestions')
        expect(btn.attributes('type')).toBe('button')
    })

    it('accepts with the edited name', async () => {
        globalThis.mockHttp.onPost(/\/organization-suggestions\/5\/accept$/).reply(201, { message: 'ok', data: { organization_id: 9 } })
        const wrapper = mountPage()
        await flushPromises()

        wrapper.vm.names[5] = 'Acme'
        await wrapper.find('[data-test="accept-5"]').trigger('click')
        await flushPromises()

        expect(JSON.parse(globalThis.mockHttp.history.post[0].data)).toEqual({ name: 'Acme' })
    })

    it('ignores and merges', async () => {
        globalThis.mockHttp.onPost(/\/5\/ignore$/).reply(200, { message: 'ok' })
        globalThis.mockHttp.onPost(/\/5\/merge$/).reply(200, { message: 'ok' })
        const wrapper = mountPage()
        await flushPromises()

        await wrapper.find('[data-test="ignore-5"]').trigger('click')
        await flushPromises()
        expect(globalThis.mockHttp.history.post[0].url).toMatch(/\/5\/ignore$/)

        wrapper.vm.mergeRow = PAGE.data.data[0]
        wrapper.vm.mergeTarget = { id: 41, name: 'Acme Group' }
        await wrapper.vm.merge()
        await flushPromises()
        expect(JSON.parse(globalThis.mockHttp.history.post[1].data)).toEqual({ organization_id: 41 })
        expect(wrapper.vm.mergeRow).toBeNull()
    })

    it('offers only a merge into the organisation that already owns the domain', async () => {
        globalThis.mockHttp.reset()
        const matched = { ...PAGE.data.data[0], id: 6, matches_organization: { id: 11, name: 'Acme Again' } }
        globalThis.mockHttp.onGet(/\/organization-suggestions/).reply(200, { data: { ...PAGE.data, data: [matched] } })
        globalThis.mockHttp.onPost(/\/6\/merge$/).reply(200, { message: 'ok' })
        const wrapper = mountPage()
        await flushPromises()

        const row = wrapper.find('[data-test="suggestion-6"]')
        expect(row.find('[data-test="matches-6"]').text()).toContain('organizations.matches_organization')
        expect(row.find('[data-test="accept-6"]').exists()).toBe(false)
        expect(row.find('[data-test="merge-6"]').exists()).toBe(false)
        expect(row.find('[data-test="ignore-6"]').exists()).toBe(true)

        await row.find('[data-test="merge-match-6"]').trigger('click')
        await flushPromises()
        expect(globalThis.mockHttp.history.post[0].url).toMatch(/\/6\/merge$/)
        expect(JSON.parse(globalThis.mockHttp.history.post[0].data)).toEqual({ organization_id: 11 })
    })

    it('shows the empty state', async () => {
        globalThis.mockHttp.reset()
        globalThis.mockHttp.onGet(/\/organization-suggestions/).reply(200, { data: { data: [], current_page: 1, last_page: 1 } })
        const wrapper = mountPage()
        await flushPromises()

        expect(wrapper.find('[data-test="empty"]').exists()).toBe(true)
    })
})
