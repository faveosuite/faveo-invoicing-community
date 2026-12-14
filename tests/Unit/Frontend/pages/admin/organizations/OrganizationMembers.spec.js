jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import OrganizationMembers from '@/pages/admin/organizations/components/OrganizationMembers.vue'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'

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

    it('says the role box is for new members only, so nobody expects it to change existing ones', () => {
        expect(mountMembers().find('[data-test="member-role-label"]').text()).toBe('organizations.role_for_new_members')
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

    describe('keeps keyboard focus on the page', () => {
        // The table stands in for DataTable: a row's button, which a refresh removes (as a redrawn row is).
        const TableStub = {
            template: '<div><button v-if="!refreshed" type="button" data-test="row-button">Row</button></div>',
            data: () => ({ refreshed: false }),
            methods: { refresh() { this.refreshed = true } },
        }
        function mountAttached() {
            return mount(OrganizationMembers, {
                props: { organizationId: 41 },
                attachTo: document.body,
                global: {
                    plugins: [createTestingPinia()],
                    components: { DeleteModal },
                    stubs: { DataTable: TableStub, DynamicSelect: true, TextField: true, 'action-button': true, Teleport: { template: '<div><slot /></div>' }, AppAlert: true },
                    directives: { tooltip: {} },
                },
            })
        }

        it('moves focus to the members table after Remove member, not to the page', async () => {
            globalThis.mockHttp.onDelete(/\/organizations\/41\/members\/7$/).reply(200, { message: 'Member removed.' })
            const wrapper = mountAttached()
            const rowButton = wrapper.find('[data-test="row-button"]')
            rowButton.element.focus()
            wrapper.vm.removing = { user_id: 7, name: 'Jane Doe', email: 'jane@acme.test' }
            await flushPromises()

            // Confirm in the real dialog.
            await wrapper.find('.modal-footer action-button-stub').trigger('click')
            await flushPromises()

            expect(wrapper.find('.modal').exists()).toBe(false)
            expect(wrapper.find('[data-test="row-button"]').exists()).toBe(false)
            const table = wrapper.find('[data-test="members-table"]')
            expect(document.activeElement).toBe(table.element)
            expect(table.attributes('role')).toBe('region')
            expect(table.attributes('aria-label')).toBe('organizations.members')
            wrapper.unmount()
        })

        it('moves focus to the members table after Make primary (the button becomes the star)', async () => {
            globalThis.mockHttp.onPatch(/\/organizations\/41\/members\/7$/).reply(200, { message: 'ok' })
            const wrapper = mountAttached()
            wrapper.find('[data-test="row-button"]').element.focus()

            await wrapper.vm.updateMember({ user_id: 7 }, { is_primary: true })
            await flushPromises()

            expect(document.activeElement).toBe(wrapper.find('[data-test="members-table"]').element)
            wrapper.unmount()
        })
    })
})
