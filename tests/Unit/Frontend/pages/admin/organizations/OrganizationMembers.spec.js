jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import OrganizationMembers from '@/pages/admin/organizations/components/OrganizationMembers.vue'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import { errorHandler } from '@/helpers/responseHandler'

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
    beforeEach(() => jest.clearAllMocks())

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

    it('reports a refused address on the e-mail box, says nobody was added and moves focus there', async () => {
        const message = '"not-an-email" is not a valid e-mail address. Correct it and try again. Nobody was added.'
        globalThis.mockHttp.onPost(/\/organizations\/41\/members$/).reply(412, { success: false, message: { 'emails.1': message } })
        const wrapper = mount(OrganizationMembers, {
            props: { organizationId: 41 },
            attachTo: document.body,
            global: {
                plugins: [createTestingPinia()],
                components: { TextField },
                stubs: ['DataTable', 'DynamicSelect', 'action-button', 'DeleteModal'],
                directives: { tooltip: {} },
            },
        })

        const box = wrapper.find('[data-test="emails-field"] textarea')
        await box.setValue('jane@acme.test\nnot-an-email')
        await wrapper.vm.addMembers()
        await flushPromises()

        // On the field, like the other fields' errors, not only in the alert at the top of the page.
        expect(errorHandler).not.toHaveBeenCalled()
        expect(box.attributes('aria-invalid')).toBe('true')
        const described = document.getElementById(box.attributes('aria-describedby'))
        expect(described.textContent).toBe(message)
        expect(described.getAttribute('role')).toBe('alert')
        expect(document.activeElement).toBe(box.element)
        expect(wrapper.emitted('changed')).toBeFalsy()

        // Fixing the box clears the error.
        await box.setValue('jane@acme.test')
        expect(box.attributes('aria-invalid')).toBeUndefined()
        wrapper.unmount()
    })

    it('leaves other refusals to the page alert', async () => {
        globalThis.mockHttp.onPost(/\/organizations\/41\/members$/).reply(412, { success: false, message: { user_ids: 'No client with these ids: 9. Nobody was added.' } })
        const wrapper = mountMembers()
        wrapper.vm.pickedClients = [{ id: 9, email: 'gone@acme.test' }]
        await wrapper.vm.addMembers()
        await flushPromises()

        expect(errorHandler).toHaveBeenCalled()
        expect(wrapper.vm.emailError).toBe('')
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
            expect(table.element.tagName).toBe('SECTION') // a named section is a region landmark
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

    it('puts the old role back on screen when the server refuses the change', async () => {
        globalThis.mockHttp.onPatch(/\/organizations\/41\/members\/7$/).replyOnce(500)
        globalThis.mockHttp.onPatch(/\/organizations\/41\/members\/7$/).replyOnce(200, { message: 'ok' })
        const row = { user_id: 7, name: 'Jane Example', email: 'jane@acme.test', role: 'member', is_primary: false }
        const { templates } = mountMembers().vm.options
        const select = mount({ render: () => templates.role(null, row) }).find('select')
        expect(select.element.value).toBe('member')

        await select.setValue('owner')
        await flushPromises()
        expect(errorHandler).toHaveBeenCalled()
        expect(select.element.value).toBe('member')

        await select.setValue('owner')
        await flushPromises()
        expect(select.element.value).toBe('owner')
    })
})
