jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import HelpdeskConnections from '@/pages/admin/settings/helpdesk/HelpdeskConnections.vue'
import { successHandler } from '@/helpers/responseHandler'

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
})
