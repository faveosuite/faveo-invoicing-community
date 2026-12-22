jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
jest.mock('vue-router', () => {
    const { h } = require('vue')
    return {
        RouterLink: { name: 'RouterLink', props: ['to'], render() { return h('a', { href: String(this.to) }, this.$slots.default?.()) } },
    }
})

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import OrganizationChips from '@/pages/admin/organizations/components/OrganizationChips.vue'
import ClientOrganizations from '@/pages/admin/organizations/components/ClientOrganizations.vue'
import UserOrganizationsCard from '@/pages/admin/organizations/components/UserOrganizationsCard.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import { successHandler } from '@/helpers/responseHandler'

// Translations with their parameters visible, so tests can tell rows apart.
const tr = (key, params) => (params ? `${key}|${Object.values(params).join('|')}` : key)
const original = globalThis.__

const ACME = { id: 41, name: 'Acme Ltd', is_primary: true, role: 'owner' }
const GLOBEX = { id: 42, name: 'Globex', is_primary: false, role: 'member' }

function globalConfig(extraStubs = {}) {
    return {
        plugins: [createTestingPinia()],
        stubs: { 'router-link': false, RouterLink: false, loader: true, DynamicSelect: true, 'action-button': true, ...extraStubs },
        directives: { tooltip: {} },
        mocks: { __: tr },
    }
}

beforeEach(() => { globalThis.__ = tr })
afterEach(() => {
    globalThis.__ = original
    jest.useRealTimers()
})

describe('OrganizationChips.vue', () => {
    it('links each organisation to its page with a distinct accessible name', () => {
        const wrapper = mount(OrganizationChips, { props: { organizations: [ACME, GLOBEX] }, global: globalConfig() })

        const links = wrapper.findAll('a')
        expect(links.map(l => l.attributes('href'))).toEqual(['/organizations/41', '/organizations/42'])
        expect(links.map(l => l.attributes('aria-label'))).toEqual([
            'organizations.view_named|Acme Ltd organizations.primary_marker',
            'organizations.view_named|Globex',
        ])
        expect(wrapper.findAll('[data-test="org-chip-primary"]')).toHaveLength(1)
    })

    it('marks the primary one only when there are several', () => {
        const wrapper = mount(OrganizationChips, { props: { organizations: [ACME] }, global: globalConfig() })

        expect(wrapper.find('[data-test="org-chip-primary"]').exists()).toBe(false)
        expect(wrapper.find('a').attributes('aria-label')).toBe('organizations.view_named|Acme Ltd')
    })

    it('caps long lists with a "+N more" note', () => {
        const many = [ACME, GLOBEX, { id: 43, name: 'Initech' }, { id: 44, name: 'Hooli' }]
        const wrapper = mount(OrganizationChips, { props: { organizations: many, max: 2 }, global: globalConfig() })

        expect(wrapper.findAll('a')).toHaveLength(2)
        expect(wrapper.find('[data-test="org-chips-more"]').text()).toBe('organizations.more_organizations|2')
    })

    it('renders nothing (or a dash on request) without organisations', () => {
        expect(mount(OrganizationChips, { props: { organizations: [] }, global: globalConfig() }).text()).toBe('')
        expect(mount(OrganizationChips, { props: { organizations: [], showEmpty: true }, global: globalConfig() }).text()).toBe('—')
    })
})

describe('ClientOrganizations.vue', () => {
    it("shows the client's organisations as links", async () => {
        globalThis.mockHttp.onGet(/\/users\/7\/organizations$/).reply(200, { data: [ACME] })
        const wrapper = mount(ClientOrganizations, { props: { clientId: 7 }, global: globalConfig() })
        await flushPromises()

        expect(wrapper.find('a').attributes('href')).toBe('/organizations/41')
        expect(wrapper.text()).toContain('Acme Ltd')
    })

    it('gives the page a label worded for one organisation or several', async () => {
        const label = { label: '<template #label="{ label }"><b data-test="label">{{ label }}</b></template>' }
        globalThis.mockHttp.onGet(/\/users\/7\/organizations$/).reply(200, { data: [ACME] })
        const one = mount(ClientOrganizations, { props: { clientId: 7 }, slots: label, global: globalConfig() })
        await flushPromises()
        expect(one.find('[data-test="label"]').text()).toBe('organizations.client_organization')

        globalThis.mockHttp.onGet(/\/users\/8\/organizations$/).reply(200, { data: [ACME, GLOBEX] })
        const several = mount(ClientOrganizations, { props: { clientId: 8 }, slots: label, global: globalConfig() })
        await flushPromises()
        expect(several.find('[data-test="label"]').text()).toBe('organizations.client_organizations')
    })

    it('offers to add the client to one when there is none', async () => {
        globalThis.mockHttp.onGet(/\/users\/7\/organizations$/).reply(200, { data: [] })
        const wrapper = mount(ClientOrganizations, { props: { clientId: 7 }, global: globalConfig() })
        await flushPromises()

        const none = wrapper.find('[data-test="client-orgs-none"]')
        expect(none.text()).toContain('organizations.add_to_organization')
        expect(none.find('a').attributes('href')).toBe('/users/7')
    })

    it('stays quiet when the lookup fails, and asks nothing without a client', async () => {
        globalThis.mockHttp.onGet(/\/users\/7\/organizations$/).reply(500)
        const failing = mount(ClientOrganizations, { props: { clientId: 7 }, global: globalConfig() })
        await flushPromises()
        expect(failing.find('[data-test="client-orgs-none"]').exists()).toBe(true)

        globalThis.mockHttp.resetHistory()
        mount(ClientOrganizations, { props: { clientId: null }, global: globalConfig() })
        await flushPromises()
        expect(globalThis.mockHttp.history.get).toHaveLength(0)
    })
})

describe('UserOrganizationsCard.vue', () => {
    function mountCard(props = {}) {
        return mount(UserOrganizationsCard, { props: { userId: 7, company: 'Acme Ltd', ...props }, global: globalConfig() })
    }

    it('lists memberships with role and a primary badge, and reports them to the page', async () => {
        globalThis.mockHttp.onGet(/\/users\/7\/organizations$/).reply(200, { data: [ACME, GLOBEX] })
        const wrapper = mountCard()
        await flushPromises()

        const list = wrapper.find('[data-test="user-orgs-list"]')
        expect(list.findAll('a').map(l => l.attributes('href'))).toEqual(['/organizations/41', '/organizations/42'])
        expect(wrapper.findAll('[data-test="user-org-primary"]')).toHaveLength(1)
        expect(list.text()).toContain('owner')
        expect(wrapper.emitted('loaded')[0][0]).toEqual([ACME, GLOBEX])
    })

    it('explains the empty state', async () => {
        globalThis.mockHttp.onGet(/\/users\/7\/organizations$/).reply(200, { data: [] })
        const wrapper = mountCard()
        await flushPromises()

        const empty = wrapper.find('[data-test="user-orgs-empty"]')
        expect(empty.text()).toContain('organizations.not_in_any')
        expect(empty.text()).toContain('organizations.not_in_any_hint')
    })

    it('adds the client to a picked organisation, naming it on the button and in the message', async () => {
        globalThis.mockHttp.onGet(/\/users\/7\/organizations$/).reply(200, { data: [] })
        globalThis.mockHttp.onPost(/\/organizations\/42\/members$/).reply(200, { message: 'Members added.', data: { added: [7] } })
        const wrapper = mountCard()
        await flushPromises()

        expect(wrapper.find('[data-test="add-to-org"]').attributes('disabled')).toBe('true')
        wrapper.vm.target = { id: 42, name: 'Globex' }
        await wrapper.vm.$nextTick()
        expect(wrapper.find('[data-test="add-to-org"]').attributes('label')).toBe('organizations.add_to_organization: Globex')

        await wrapper.vm.add()
        await flushPromises()
        expect(JSON.parse(globalThis.mockHttp.history.post[0].data)).toEqual({ user_ids: [7] })
        expect(successHandler.mock.calls.at(-1)[0].data.message).toBe('organizations.added_to|Globex')
        expect(wrapper.vm.target).toBeNull()
    })

    it('creates a new organisation inline, prefilled with the client company, and adds the client', async () => {
        globalThis.mockHttp.onGet(/\/users\/7\/organizations$/).reply(200, { data: [] })
        globalThis.mockHttp.onPost(/\/organizations$/).reply(201, { message: 'Organisation created.', data: { id: 50, name: 'Acme Ltd' } })
        globalThis.mockHttp.onPost(/\/organizations\/50\/members$/).reply(200, { message: 'Members added.', data: { added: [7] } })
        const wrapper = mountCard()
        await flushPromises()

        await wrapper.find('[data-test="show-create"]').trigger('click')
        const input = wrapper.find('[data-test="new-org-name"]')
        expect(input.element.value).toBe('Acme Ltd')
        expect(wrapper.find('label[for="new-organization-name"]').exists()).toBe(true)

        await wrapper.find('[data-test="create-form"]').trigger('submit')
        await flushPromises()

        expect(JSON.parse(globalThis.mockHttp.history.post[0].data)).toEqual({ name: 'Acme Ltd' })
        expect(globalThis.mockHttp.history.post[1].url).toMatch(/\/organizations\/50\/members$/)
        expect(successHandler.mock.calls.at(-1)[0].data.message).toBe('organizations.created_and_added|Acme Ltd')
        expect(wrapper.find('[data-test="create-form"]').exists()).toBe(false)
    })

    it('says when the client is already a member, instead of claiming they were added', async () => {
        globalThis.mockHttp.onGet(/\/users\/7\/organizations$/).reply(200, { data: [ACME] })
        globalThis.mockHttp.onPost(/\/organizations\/41\/members$/).reply(200, { message: 'Already members.', data: { added: [], already_members: [7] } })
        const wrapper = mountCard()
        await flushPromises()

        wrapper.vm.target = { id: 41, name: 'Acme Ltd' }
        await wrapper.vm.add()
        await flushPromises()

        // No role is sent, so the server keeps the client's role.
        expect(JSON.parse(globalThis.mockHttp.history.post[0].data)).toEqual({ user_ids: [7] })
        expect(successHandler.mock.calls.at(-1)[0].data.message).toBe('organizations.already_member_of|Acme Ltd')
    })

    it('warns that the prefilled name already exists and offers to add the client to it instead', async () => {
        globalThis.mockHttp.onGet(/\/users\/7\/organizations$/).reply(200, { data: [] })
        globalThis.mockHttp.onGet(/\/organizations\/lookup/).reply(200, { data: { matches: [{ organization: { id: 41, name: 'Acme Ltd' }, matched_by: 'name', confidence: 'low' }] } })
        globalThis.mockHttp.onPost(/\/organizations\/41\/members$/).reply(200, { message: 'Members added.', data: { added: [7] } })
        const wrapper = mountCard()
        await flushPromises()

        jest.useFakeTimers()
        await wrapper.find('[data-test="show-create"]').trigger('click')
        await jest.advanceTimersByTimeAsync(350)
        await flushPromises()

        expect(globalThis.mockHttp.history.get.find(r => r.url.endsWith('/organizations/lookup')).params).toEqual({ name: 'Acme Ltd' })
        const notice = wrapper.find('[data-test="duplicate-organization"]')
        expect(notice.find('a').attributes('href')).toBe('/organizations/41')
        await notice.find('[data-test="duplicate-organization-use"]').trigger('click')
        await flushPromises()

        expect(globalThis.mockHttp.history.post.map(r => r.url)).toEqual(['/organizations/41/members'])
        expect(successHandler.mock.calls.at(-1)[0].data.message).toBe('organizations.added_to|Acme Ltd')
        expect(wrapper.find('[data-test="create-form"]').exists()).toBe(false)
    })

    it('will not create an organisation with a one-letter name', async () => {
        globalThis.mockHttp.onGet(/\/users\/7\/organizations$/).reply(200, { data: [] })
        const wrapper = mountCard({ company: '' })
        await flushPromises()

        await wrapper.find('[data-test="show-create"]').trigger('click')
        await wrapper.find('[data-test="new-org-name"]').setValue('A')
        expect(wrapper.find('[data-test="create-and-add"]').attributes('disabled')).toBeDefined()
        await wrapper.find('[data-test="create-form"]').trigger('submit')
        await flushPromises()
        expect(globalThis.mockHttp.history.post).toHaveLength(0)
    })

    describe('keeps keyboard focus on the card', () => {
        // The real combobox: its search box is where focus must land.
        globalThis.IntersectionObserver ??= class { observe() {} disconnect() {} }
        function mountAttached() {
            return mount(UserOrganizationsCard, {
                props: { userId: 7, company: 'Acme Ltd' },
                attachTo: document.body,
                global: { ...globalConfig({ DynamicSelect: false, ToolTip: true }), components: { DynamicSelect } },
            })
        }

        it('returns focus to the organisation search box, list closed, after Add', async () => {
            globalThis.mockHttp.onGet(/\/users\/7\/organizations$/).reply(200, { data: [] })
            globalThis.mockHttp.onPost(/\/organizations\/42\/members$/).reply(200, { data: { added: [7] } })
            const wrapper = mountAttached()
            await flushPromises()

            wrapper.vm.target = { id: 42, name: 'Globex' }
            await wrapper.vm.$nextTick()
            wrapper.find('[data-test="add-to-org"]').element.focus()
            await wrapper.vm.add()
            await flushPromises()

            const search = wrapper.find('#add_to_organization')
            expect(document.activeElement).toBe(search.element)
            expect(wrapper.find('.vs__dropdown-toggle').attributes('aria-expanded')).toBe('false')
            wrapper.unmount()
        })

        it('returns focus to "Create new" after the inline form creates and adds', async () => {
            globalThis.mockHttp.onGet(/\/users\/7\/organizations$/).reply(200, { data: [] })
            globalThis.mockHttp.onPost(/\/organizations$/).reply(201, { data: { id: 50, name: 'Acme Ltd' } })
            globalThis.mockHttp.onPost(/\/organizations\/50\/members$/).reply(200, { data: { added: [7] } })
            const wrapper = mountAttached()
            await flushPromises()

            await wrapper.find('[data-test="show-create"]').trigger('click')
            await flushPromises()
            wrapper.find('[data-test="create-and-add"]').element.focus()
            await wrapper.find('[data-test="create-form"]').trigger('submit')
            await flushPromises()

            expect(document.activeElement).toBe(wrapper.find('[data-test="show-create"]').element)
            wrapper.unmount()
        })
    })
})
