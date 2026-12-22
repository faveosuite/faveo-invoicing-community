jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import HelpdeskConnections from '@/pages/admin/settings/helpdesk/HelpdeskConnections.vue'
import { successHandler } from '@/helpers/responseHandler'
import AppModal from '@/themes/adminlte/components/common/Modal.vue'
import TextField from '@/components/Reusable/FormField/TextField.vue'

const LIST = {
    data: {
        base_url: 'https://billing.test/v3',
        scopes: [
            { scope: 'helpdesk.read', description: 'Read' },
            { scope: 'helpdesk.notes', description: 'Notes' },
        ],
        tokens: [
            { id: 'abc', name: 'Desk', scopes: ['helpdesk.read'], owner: { name: 'Admin' }, created_at: '2026-12-09T00:00:00Z', expires_at: null },
        ],
    },
}

function mountPage() {
    return mount(HelpdeskConnections, {
        global: {
            plugins: [createTestingPinia()],
            stubs: ['AppAlert', 'AppModal', 'TextField', 'action-button', 'DeleteModal', 'spinner-loader'],
            directives: { tooltip: {} },
        },
    })
}

// The real dialog and text field: what screen readers get depends on their focus handling and markup.
function mountWithDialog() {
    return mount(HelpdeskConnections, {
        attachTo: document.body,
        global: {
            plugins: [createTestingPinia()],
            components: { AppModal, TextField },
            stubs: ['AppAlert', 'action-button', 'DeleteModal', 'spinner-loader'],
            directives: { tooltip: {} },
        },
    })
}

describe('HelpdeskConnections.vue', () => {
    beforeEach(() => {
        globalThis.mockHttp.onGet(/\/settings\/helpdesk-tokens$/).reply(200, LIST)
    })

    it('lists existing connections and the base URL', async () => {
        const wrapper = mountPage()
        await flushPromises()

        expect(wrapper.find('[data-test="base-url"]').text()).toBe('https://billing.test/v3')
        expect(wrapper.find('[data-test="tokens"]').text()).toContain('Desk')
        // Scopes read in plain words (the dialog's descriptions); the raw key is the tooltip.
        const scopes = wrapper.findAll('[data-test="token-scopes"] li')
        expect(scopes.map(li => li.text())).toEqual(['Read'])
        expect(scopes[0].attributes('title')).toBe('helpdesk.read')
    })

    it('requires a name and at least one scope before posting', async () => {
        const wrapper = mountPage()
        await flushPromises()

        wrapper.vm.openCreate()
        wrapper.vm.form.name = ''
        wrapper.vm.form.scopes = []
        await wrapper.vm.createToken()

        expect(wrapper.vm.errors.name).toBeTruthy()
        expect(wrapper.vm.errors.scopes).toBeTruthy()
        expect(globalThis.mockHttp.history.post.length).toBe(0)
    })

    it('creates a connection and shows the token once', async () => {
        globalThis.mockHttp.onPost(/\/settings\/helpdesk-tokens$/).reply(201, {
            message: 'created',
            data: { id: 'new', name: 'Support', scopes: ['helpdesk.read'], token: 'eyJ.secret.token' },
        })
        const wrapper = mountPage()
        await flushPromises()

        wrapper.vm.openCreate()
        wrapper.vm.form.name = 'Support'
        await wrapper.vm.createToken()
        await flushPromises()

        const body = JSON.parse(globalThis.mockHttp.history.post[0].data)
        expect(body).toEqual({ name: 'Support', scopes: ['helpdesk.read'] })
        expect(wrapper.find('[data-test="issued-token"] input').element.value).toBe('eyJ.secret.token')
        // Named with the translated label, like the webhook secret box.
        expect(wrapper.find('[data-test="issued-token-value"]').attributes('aria-label')).toBe('helpdesk.token')
        expect(wrapper.vm.showCreate).toBe(false)
        // The token box is the confirmation; the same message is not repeated in an alert.
        expect(successHandler).not.toHaveBeenCalled()
    })

    it('names the icon-only New connection button', async () => {
        const wrapper = mountPage()
        await flushPromises()
        const btn = wrapper.find('[data-test="new-connection"]')
        expect(btn.attributes('aria-label')).toBe('helpdesk.new_connection')
        expect(btn.attributes('type')).toBe('button')
        // The admin's date format (store default d/m/Y), not the browser locale.
        expect(wrapper.text()).toContain('09/12/2026')
    })

    it('shows the empty state when there are no tokens', async () => {
        globalThis.mockHttp.reset()
        globalThis.mockHttp.onGet(/\/settings\/helpdesk-tokens$/).reply(200, { data: { scopes: [], tokens: [] } })
        const wrapper = mountPage()
        await flushPromises()

        expect(wrapper.find('[data-test="empty"]').exists()).toBe(true)
    })

    it('names each Revoke button after its connection', async () => {
        const tr = (key, params) => (params ? `${key}|${Object.values(params).join('|')}` : key)
        globalThis.mockHttp.reset()
        globalThis.mockHttp.onGet(/\/settings\/helpdesk-tokens$/).reply(200, { data: { ...LIST.data, tokens: [LIST.data.tokens[0], { ...LIST.data.tokens[0], id: 'def', name: 'Second desk' }] } })
        const wrapper = mount(HelpdeskConnections, {
            global: {
                plugins: [createTestingPinia()],
                stubs: ['AppAlert', 'AppModal', 'TextField', 'action-button', 'DeleteModal', 'spinner-loader'],
                directives: { tooltip: {} },
                mocks: { __: tr },
            },
        })
        await flushPromises()

        expect(wrapper.findAll('[data-test="revoke"]').map(b => b.attributes('aria-label')))
            .toEqual(['helpdesk.revoke_named|Desk', 'helpdesk.revoke_named|Second desk'])
    })

    it('tells apart Revoke buttons of connections that share a name', async () => {
        const tr = (key, params) => (params ? `${key}|${Object.values(params).join('|')}` : key)
        const token = LIST.data.tokens[0]
        globalThis.mockHttp.reset()
        globalThis.mockHttp.onGet(/\/settings\/helpdesk-tokens$/).reply(200, { data: { ...LIST.data, tokens: [
            { ...token, id: 'a1', name: 'Local verification', created_at: '2026-12-10T05:17:59Z' },
            { ...token, id: 'a2', name: 'Local verification', created_at: '2026-12-09T13:00:06Z' },
            { ...token, id: 'a3', name: 'Twin', created_at: '2026-12-09T13:00:06Z' },
            { ...token, id: 'a4', name: 'Twin', created_at: '2026-12-09T13:00:06Z' },
            { ...token, id: 'a5', name: 'Desk' },
        ] } })
        const wrapper = mount(HelpdeskConnections, {
            global: {
                plugins: [createTestingPinia()],
                stubs: ['AppAlert', 'AppModal', 'TextField', 'action-button', 'DeleteModal', 'spinner-loader'],
                directives: { tooltip: {} },
                mocks: { __: tr },
            },
        })
        await flushPromises()

        const labels = wrapper.findAll('[data-test="revoke"]').map(b => b.attributes('aria-label'))
        expect(new Set(labels).size).toBe(5)
        expect(labels[0]).toMatch(/^helpdesk\.revoke_named\|Local verification \(helpdesk\.created .+\)$/)
        expect(labels[2]).toMatch(/#1$/)
        expect(labels[3]).toMatch(/#2$/)
        // A unique name stays short.
        expect(labels[4]).toBe('helpdesk.revoke_named|Desk')
        expect(wrapper.findAll('[data-test="revoke"]').every(b => b.attributes('title') === b.attributes('aria-label'))).toBe(true)
    })

    it('moves focus to the list heading after a revoke, not to the page', async () => {
        const attached = mount(HelpdeskConnections, {
            attachTo: document.body,
            global: {
                plugins: [createTestingPinia()],
                stubs: ['AppAlert', 'AppModal', 'TextField', 'action-button', 'DeleteModal', 'spinner-loader'],
                directives: { tooltip: {} },
            },
        })
        await flushPromises()
        globalThis.mockHttp.onGet(/\/settings\/helpdesk-tokens$/).reply(200, { data: { ...LIST.data, tokens: [] } })

        const revoke = attached.find('[data-test="revoke"]')
        revoke.element.focus()
        await revoke.trigger('click')
        attached.findComponent({ name: 'DeleteModal' }).vm.$emit('deleted')
        await flushPromises()

        const title = attached.find('[data-test="connections-title"]')
        expect(title.attributes('tabindex')).toBe('-1')
        expect(document.activeElement).toBe(title.element)
        attached.unmount()
    })

    it('moves focus to the token shown once, which reads the "copy it now" message with it', async () => {
        globalThis.mockHttp.onPost(/\/settings\/helpdesk-tokens$/).reply(201, {
            data: { id: 'new', name: 'Support', scopes: ['helpdesk.read'], token: 'eyJ.secret.token' },
        })
        const wrapper = mountWithDialog()
        await flushPromises()

        const opener = wrapper.find('[data-test="new-connection"]')
        opener.element.focus()
        await opener.trigger('click')
        await flushPromises()
        await wrapper.find('#text-field-name').setValue('Support')
        await wrapper.vm.createToken()
        await flushPromises()

        const box = wrapper.find('[data-test="issued-token"]')
        const input = wrapper.find('[data-test="issued-token-value"]')
        expect(box.element.tagName).toBe('OUTPUT') // implicit role=status
        // Not handed back to "+ New connection" by the closing dialog.
        expect(document.activeElement).toBe(input.element)
        expect(document.getElementById(input.attributes('aria-describedby')).textContent).toContain('helpdesk.token_created')
        wrapper.unmount()
    })

    it('ties each error to its field, announces it, focuses the field and clears the scope error once one is ticked', async () => {
        const wrapper = mountWithDialog()
        await flushPromises()
        await wrapper.find('[data-test="new-connection"]').trigger('click')
        await flushPromises()

        // Empty name.
        await wrapper.vm.createToken()
        await flushPromises()
        const name = wrapper.find('#text-field-name')
        expect(name.attributes('aria-invalid')).toBe('true')
        const nameError = document.getElementById(name.attributes('aria-describedby'))
        expect(nameError.textContent).toBe('helpdesk.name_required')
        expect(nameError.getAttribute('role')).toBe('alert')
        expect(document.activeElement).toBe(name.element)

        // Named, but no scope.
        await name.setValue('Support')
        expect(name.attributes('aria-invalid')).toBeUndefined()
        expect(name.attributes('aria-describedby')).toBeUndefined()
        await wrapper.find('#scope-helpdesk\\.read').setValue(false)
        await wrapper.vm.createToken()
        await flushPromises()
        const fieldset = wrapper.find('fieldset')
        const scopesError = document.getElementById(fieldset.attributes('aria-describedby'))
        expect(scopesError.textContent).toBe('helpdesk.select_scopes')
        expect(scopesError.getAttribute('role')).toBe('alert')
        expect(document.activeElement).toBe(wrapper.find('#scope-helpdesk\\.read').element)

        // Ticking a scope answers the message: it goes at once, not at the next Save.
        await wrapper.find('#scope-helpdesk\\.notes').setValue(true)
        expect(wrapper.find('#scopes-error').exists()).toBe(false)
        expect(fieldset.attributes('aria-describedby')).toBeUndefined()
        expect(globalThis.mockHttp.history.post.length).toBe(0)
        wrapper.unmount()
    })
})
