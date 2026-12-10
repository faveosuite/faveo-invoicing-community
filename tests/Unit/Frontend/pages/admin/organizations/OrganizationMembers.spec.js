jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import OrganizationMembers from '@/pages/admin/organizations/components/OrganizationMembers.vue'

function mountMembers() {
    return mount(OrganizationMembers, {
        props: { organizationId: 41 },
        global: {
            plugins: [createTestingPinia()],
            stubs: ['DataTable', 'DynamicSelect', 'TextField', 'action-button', 'DeleteModal'],
            directives: { tooltip: {} },
        },
    })
}

describe('OrganizationMembers.vue', () => {
    it('adds picked clients and e-mails with the chosen role', async () => {
        globalThis.mockHttp.onPost(/\/organizations\/41\/members$/).reply(200, { message: 'ok', data: { added: [1, 2] } })
        const wrapper = mountMembers()

        wrapper.vm.pickedClients = [{ id: 1, email: 'jane@acme.test' }]
        wrapper.vm.emailText = 'john@acme.test, ann@acme.test'
        wrapper.vm.newRole = 'billing_contact'
        await wrapper.vm.addMembers()
        await flushPromises()

        expect(JSON.parse(globalThis.mockHttp.history.post[0].data)).toEqual({
            role: 'billing_contact', user_ids: [1], emails: ['john@acme.test', 'ann@acme.test'],
        })
        expect(wrapper.emitted('changed')).toBeTruthy()
        expect(wrapper.vm.pickedClients).toEqual([])
    })

    it('labels Add members as an add action with visible text, not an icon-only save', () => {
        const btn = mountMembers().find('[data-test="add-members-btn"]')
        expect(btn.attributes('action')).toBe('add')
        expect(btn.attributes('icononly')).toBe('false')
        expect(btn.attributes('label')).toBe('organizations.add_members')
    })

    it('does nothing without input', async () => {
        const wrapper = mountMembers()
        await wrapper.vm.addMembers()
        expect(globalThis.mockHttp.history.post.length).toBe(0)
    })

    it('changes role and primary flag', async () => {
        globalThis.mockHttp.onPatch(/\/organizations\/41\/members\/7$/).reply(200, { message: 'ok' })
        const wrapper = mountMembers()

        await wrapper.vm.updateMember({ user_id: 7 }, { is_primary: true })
        await flushPromises()

        expect(JSON.parse(globalThis.mockHttp.history.patch[0].data)).toEqual({ is_primary: true })
    })

    it('names each row\'s role select and buttons after the member', () => {
        const original = globalThis.__
        globalThis.__ = (key, params) => (params ? `${key}|${Object.values(params).join('|')}` : key)
        try {
            const { templates } = mountMembers().vm.options
            const jane = { user_id: 7, name: 'Jane Example', email: 'jane@acme.test', role: 'member', is_primary: false }
            const noName = { user_id: 8, name: '', email: 'ann@acme.test', role: 'member', is_primary: false }

            expect(templates.role(null, jane).props['aria-label']).toBe('organizations.role_of|Jane Example (jane@acme.test)')
            expect(templates.role(null, noName).props['aria-label']).toBe('organizations.role_of|ann@acme.test')
            expect(templates.action(null, jane).props['aria-label']).toBe('organizations.remove_member_named|Jane Example (jane@acme.test)')
            expect(templates.is_primary(null, jane).props['aria-label']).toBe('organizations.make_primary_for|Jane Example (jane@acme.test)')

            // The primary member's star is not an empty cell to a screen reader.
            const star = mount({ render: () => templates.is_primary(null, { ...jane, is_primary: true }) })
            expect(star.find('i.fa-star').attributes('aria-hidden')).toBe('true')
            expect(star.find('.visually-hidden').text()).toBe('organizations.primary_organization_of|Jane Example (jane@acme.test)')
        } finally {
            globalThis.__ = original
        }
    })
})

