jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import HelpdeskWebhooks from '@/pages/admin/settings/helpdesk/HelpdeskWebhooks.vue'
import { useAlertStore } from '@/core/stores/alert.js'
import { errorHandler, successHandler } from '@/helpers/responseHandler'
import AppModal from '@/themes/adminlte/components/common/Modal.vue'
import TextField from '@/components/Reusable/FormField/TextField.vue'

const ENDPOINT = {
    id: 5, url: 'https://hooks.example.test/in', events: ['invoice.paid', 'payment.failed'], description: 'Desk',
    active: true, failure_count: 2, connection: true,
}
const LIST = { data: { endpoints: [ENDPOINT] } }
const EVENTS = { data: { events: [
    { event: 'invoice.paid', description: 'Paid' },
    { event: 'payment.failed', description: 'Failed' },
] } }

function mountPage(mocks = {}) {
    return mount(HelpdeskWebhooks, {
        global: {
            plugins: [createTestingPinia()],
            stubs: ['AppAlert', 'AppModal', 'TextField', 'action-button', 'DeleteModal', 'spinner-loader'],
            directives: { tooltip: {} },
            mocks,
        },
    })
}

// The real dialog and text field: what screen readers get depends on their focus handling and markup.
function mountWithDialog() {
    return mount(HelpdeskWebhooks, {
        attachTo: document.body,
        global: {
            plugins: [createTestingPinia()],
            components: { AppModal, TextField },
            stubs: ['AppAlert', 'action-button', 'DeleteModal', 'spinner-loader'],
            directives: { tooltip: {} },
        },
    })
}

describe('HelpdeskWebhooks.vue', () => {
    beforeEach(() => {
        globalThis.mockHttp.onGet(/\/helpdesk\/webhooks$/).reply(200, LIST)
        globalThis.mockHttp.onGet(/\/helpdesk\/webhooks\/events$/).reply(200, EVENTS)
    })

    it('lists endpoints with their events, status and failures', async () => {
        const wrapper = mountPage()
        await flushPromises()

        const row = wrapper.find('[data-test="endpoint-5"]')
        expect(row.text()).toContain('https://hooks.example.test/in')
        // Events read in plain words; the raw key is the tooltip.
        const events = row.findAll('[data-test="endpoint-events"] li')
        expect(events.map(li => li.text())).toEqual(['Paid', 'Failed'])
        expect(events.map(li => li.attributes('title'))).toEqual(['invoice.paid', 'payment.failed'])
        expect(row.text()).toContain('helpdesk.webhook_active')
        expect(row.text()).toContain('2')
    })

    it('validates the form before posting', async () => {
        const wrapper = mountPage()
        await flushPromises()

        wrapper.vm.openCreate()
        wrapper.vm.form.url = ''
        wrapper.vm.form.events = []
        await wrapper.vm.createEndpoint()

        expect(wrapper.vm.errors.url).toBeTruthy()
        expect(wrapper.vm.errors.events).toBeTruthy()
        expect(globalThis.mockHttp.history.post.length).toBe(0)
    })

    it('creates an endpoint with an Idempotency-Key and shows the secret once', async () => {
        globalThis.mockHttp.onPost(/\/helpdesk\/webhooks$/).reply(201, { data: { ...ENDPOINT, id: 6, secret: 'whsec_test_value' } })
        const wrapper = mountPage()
        await flushPromises()

        wrapper.vm.openCreate()
        wrapper.vm.form.url = 'https://hooks.example.test/new'
        wrapper.vm.form.events = ['*', 'invoice.paid']
        await wrapper.vm.createEndpoint()
        await flushPromises()

        const post = globalThis.mockHttp.history.post[0]
        expect(JSON.parse(post.data)).toEqual({ url: 'https://hooks.example.test/new', description: null, events: ['*'] })
        expect(post.headers['Idempotency-Key']).toBeTruthy()
        const notice = wrapper.find('[data-test="issued-secret"]')
        // A native <output> is announced as a status message, like role="status".
        expect(notice.element.tagName).toBe('OUTPUT')
        expect(notice.find('input').element.value).toBe('whsec_test_value')
        expect(wrapper.vm.issued).toEqual({ id: 6, url: 'https://hooks.example.test/in', secret: 'whsec_test_value' })
        expect(wrapper.find('[data-test="issued-secret-endpoint"]').exists()).toBe(true)
    })

    describe('Idempotency-Key', () => {
        const realCrypto = globalThis.crypto
        const useCrypto = (value) => Object.defineProperty(globalThis, 'crypto', { value, configurable: true, writable: true })
        afterEach(() => useCrypto(realCrypto))

        it('uses the browser\'s crypto UUID when there is one', async () => {
            useCrypto({ randomUUID: () => 'uuid-from-crypto', getRandomValues: jest.fn() })
            const wrapper = mountPage()
            await flushPromises()
            expect(wrapper.vm.idempotencyKey()).toBe('uuid-from-crypto')
        })

        it('falls back to crypto random bytes as hex', async () => {
            useCrypto({ getRandomValues: (bytes) => bytes.fill(171) })
            const wrapper = mountPage()
            await flushPromises()
            expect(wrapper.vm.idempotencyKey()).toBe('ab'.repeat(16))
        })

        it('without Web Crypto, still gives a different key per click', async () => {
            useCrypto(undefined)
            const wrapper = mountPage()
            await flushPromises()
            const first = wrapper.vm.idempotencyKey()
            const second = wrapper.vm.idempotencyKey()
            expect(first).toMatch(/^\d+-\d+$/)
            expect(second).not.toBe(first)
        })
    })

    it('stops showing the secret once its endpoint is deleted, but keeps another endpoint\'s', async () => {
        globalThis.mockHttp.onPost(/\/helpdesk\/webhooks$/).reply(201, { data: { ...ENDPOINT, id: 6, secret: 'whsec_test_value' } })
        const wrapper = mountPage()
        await flushPromises()

        wrapper.vm.openCreate()
        wrapper.vm.form.url = 'https://hooks.example.test/new'
        wrapper.vm.form.events = ['*']
        await wrapper.vm.createEndpoint()
        await flushPromises()

        // Deleting a different endpoint leaves the box alone.
        wrapper.vm.deleteId = 5
        wrapper.vm.onDeleted()
        await flushPromises()
        expect(wrapper.find('[data-test="issued-secret"]').exists()).toBe(true)

        wrapper.vm.deleteId = 6
        wrapper.vm.onDeleted()
        await flushPromises()
        expect(wrapper.find('[data-test="issued-secret"]').exists()).toBe(false)
    })

    it('moves focus to the list heading after a delete, and to the log heading after a redelivery', async () => {
        globalThis.mockHttp.onGet(/\/helpdesk\/webhooks\/5\/deliveries/).reply(200, { data: { data: [
            { id: 91, event: 'invoice.paid', status: 'failed', attempt: 7, response_code: 500, created_at: '2026-12-10T00:00:00Z' },
        ] } })
        globalThis.mockHttp.onPost(/\/helpdesk\/webhooks\/deliveries\/91\/redeliver$/).reply(200, { data: {} })
        const wrapper = mount(HelpdeskWebhooks, {
            attachTo: document.body,
            global: {
                plugins: [createTestingPinia()],
                stubs: ['AppAlert', 'AppModal', 'TextField', 'action-button', 'DeleteModal', 'spinner-loader'],
                directives: { tooltip: {} },
            },
        })
        await flushPromises()

        await wrapper.find('[data-test="endpoint-5"] [data-test="deliveries"]').trigger('click')
        await flushPromises()
        const redeliver = wrapper.find('[data-test="delivery-91"] [data-test="redeliver"]')
        redeliver.element.focus()
        await redeliver.trigger('click')
        await flushPromises()
        expect(document.activeElement).toBe(wrapper.find('[data-test="deliveries-title"]').element)

        globalThis.mockHttp.onGet(/\/helpdesk\/webhooks$/).reply(200, { data: { endpoints: [] } })
        const remove = wrapper.find('[data-test="endpoint-5"] [data-test="delete"]')
        remove.element.focus()
        await remove.trigger('click')
        wrapper.findComponent({ name: 'DeleteModal' }).vm.$emit('deleted')
        await flushPromises()

        const title = wrapper.find('[data-test="webhooks-title"]')
        expect(title.attributes('tabindex')).toBe('-1')
        expect(document.activeElement).toBe(title.element)
        wrapper.unmount()
    })

    it('opens the delivery log with focus on its heading, and the Deliveries button says what it controls', async () => {
        let finish
        globalThis.mockHttp.onGet(/\/helpdesk\/webhooks\/5\/deliveries/).reply(() => new Promise(resolve => { finish = () => resolve([200, { data: { data: [] } }]) }))
        const wrapper = mount(HelpdeskWebhooks, {
            attachTo: document.body,
            global: {
                plugins: [createTestingPinia()],
                stubs: ['AppAlert', 'AppModal', 'TextField', 'action-button', 'DeleteModal', 'spinner-loader'],
                directives: { tooltip: {} },
            },
        })
        await flushPromises()

        const btn = wrapper.find('[data-test="endpoint-5"] [data-test="deliveries"]')
        expect(btn.attributes('aria-controls')).toBe('webhook-delivery-log')
        expect(btn.attributes('aria-expanded')).toBe('false')
        btn.element.focus()
        await btn.trigger('click')
        await flushPromises()

        // The log opens below the list, often out of view: focus (and so the scroll position and
        // the screen reader) is on its heading at once, while the log is still loading.
        expect(wrapper.find('[data-test="delivery-log"]').attributes('id')).toBe('webhook-delivery-log')
        expect(document.activeElement).toBe(wrapper.find('[data-test="deliveries-title"]').element)
        expect(btn.attributes('aria-expanded')).toBe('true')
        finish()
        await flushPromises()
        expect(document.activeElement).toBe(wrapper.find('[data-test="deliveries-title"]').element)
        wrapper.unmount()
    })

    it('shows the SSRF refusal on the URL field', async () => {
        globalThis.mockHttp.onPost(/\/helpdesk\/webhooks$/).reply(422, { success: false, code: 'url_not_allowed', message: 'Private address' })
        const wrapper = mountPage()
        await flushPromises()

        wrapper.vm.openCreate()
        wrapper.vm.form.url = 'https://10.0.0.1/in'
        await wrapper.vm.createEndpoint()
        await flushPromises()

        expect(wrapper.vm.errors.url).toBe('Private address')
        expect(wrapper.vm.showCreate).toBe(true)
    })

    it('loads the delivery log, filters it and redelivers', async () => {
        globalThis.mockHttp.onGet(/\/helpdesk\/webhooks\/5\/deliveries/).reply(200, { data: { data: [
            { id: 91, event: 'invoice.paid', status: 'failed', attempt: 7, response_code: 500, created_at: '2026-12-10T00:00:00Z' },
        ] } })
        globalThis.mockHttp.onPost(/\/helpdesk\/webhooks\/deliveries\/91\/redeliver$/).reply(200, { data: {} })
        const wrapper = mountPage()
        await flushPromises()

        await wrapper.find('[data-test="endpoint-5"] [data-test="deliveries"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-test="delivery-91"]').text()).toContain('failed')

        wrapper.vm.statusFilter = 'failed'
        await wrapper.vm.loadDeliveries()
        const last = globalThis.mockHttp.history.get.at(-1)
        expect(last.params).toEqual({ status: 'failed', limit: 50 })

        await wrapper.find('[data-test="delivery-91"] [data-test="redeliver"]').trigger('click')
        await flushPromises()
        const post = globalThis.mockHttp.history.post.find(r => r.url.endsWith('/deliveries/91/redeliver'))
        expect(post.headers['Idempotency-Key']).toBeTruthy()
    })

    it('offers no redelivery for a delivery that is still pending, and uses the configured date format', async () => {
        globalThis.mockHttp.onGet(/\/helpdesk\/webhooks\/5\/deliveries/).reply(200, { data: { data: [
            { id: 92, event: 'client.created', status: 'pending', attempt: 0, created_at: '2026-12-10T13:14:55Z' },
            { id: 93, event: 'client.created', status: 'success', attempt: 1, response_code: 200, created_at: '2026-12-10T13:14:55Z' },
            { id: 94, event: 'client.created', status: 'failed', attempt: 7, response_code: null, error: 'timeout', error_message: 'The endpoint did not answer within 10 seconds.', created_at: '2026-12-10T13:20:00Z' },
        ] } })
        const wrapper = mountPage({ __: (key, params) => (params ? `${key}|${Object.values(params).join('|')}` : key) })
        await flushPromises()
        await wrapper.find('[data-test="endpoint-5"] [data-test="deliveries"]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-test="delivery-92"] [data-test="redeliver"]').exists()).toBe(false)
        // Each Redeliver button says which delivery it resends: the event and when it was created.
        expect(wrapper.find('[data-test="delivery-93"] [data-test="redeliver"]').attributes('aria-label')).toBe('helpdesk.webhook_redeliver_named|client.created|10/12/2026 13:14')
        // The log shows why an attempt failed in plain words, never the stored code or cURL text.
        expect(wrapper.find('[data-test="delivery-94"]').text()).toContain('The endpoint did not answer within 10 seconds.')
        expect(wrapper.find('[data-test="delivery-94"]').text()).not.toContain('timeout')
        // d/m/Y H:i (the store's default), not the browser locale's "12/10/2026, 1:14:55 PM".
        expect(wrapper.find('[data-test="delivery-93"]').text()).toContain('10/12/2026 13:14')
    })

    it('names the icon-only Add endpoint button', async () => {
        const wrapper = mountPage()
        await flushPromises()
        const btn = wrapper.find('[data-test="new-webhook"]')
        expect(btn.attributes('aria-label')).toBe('helpdesk.new_webhook')
        expect(btn.attributes('type')).toBe('button')
    })

    it('turns an endpoint off and sends a test', async () => {
        globalThis.mockHttp.onPatch(/\/helpdesk\/webhooks\/5$/).reply(200, { data: {} })
        globalThis.mockHttp.onPost(/\/helpdesk\/webhooks\/5\/test$/).reply(200, { data: { delivered: true } })
        const wrapper = mountPage()
        await flushPromises()

        await wrapper.find('[data-test="endpoint-5"] [data-test="toggle"]').trigger('click')
        await wrapper.find('[data-test="endpoint-5"] [data-test="test"]').trigger('click')
        await flushPromises()

        expect(JSON.parse(globalThis.mockHttp.history.patch[0].data)).toEqual({ active: false })
        expect(globalThis.mockHttp.history.post.some(r => r.url.endsWith('/5/test'))).toBe(true)
    })

    it('keeps focus on Send test and Turn on/off while the list reloads', async () => {
        globalThis.mockHttp.onPatch(/\/helpdesk\/webhooks\/5$/).reply(200, { data: {} })
        globalThis.mockHttp.onPost(/\/helpdesk\/webhooks\/5\/test$/).reply(200, { data: { delivered: true } })
        const wrapper = mount(HelpdeskWebhooks, {
            attachTo: document.body,
            global: {
                plugins: [createTestingPinia()],
                stubs: ['AppAlert', 'AppModal', 'TextField', 'action-button', 'DeleteModal', 'spinner-loader'],
                directives: { tooltip: {} },
            },
        })
        await flushPromises()

        for (const action of ['test', 'toggle']) {
            const button = wrapper.find(`[data-test="endpoint-5"] [data-test="${action}"]`)
            button.element.focus()
            await button.trigger('click')
            // While the list reloads the rows stay in place; no spinner takes the table's place.
            expect(wrapper.find('spinner-loader-stub').exists()).toBe(false)
            await flushPromises()
            expect(button.element.isConnected).toBe(true)
            expect(document.activeElement).toBe(button.element)
        }
        expect(globalThis.mockHttp.history.get.filter(r => /\/helpdesk\/webhooks$/.test(r.url))).toHaveLength(3)
        wrapper.unmount()
    })

    it('shows a failed test as an error with the reason, not as a success', async () => {
        globalThis.mockHttp.onPost(/\/helpdesk\/webhooks\/5\/test$/).reply(200, {
            success: true, message: 'The test delivery failed: HTTP 500.', data: { delivered: false, response_code: 500 },
        })
        const wrapper = mountPage()
        await flushPromises()
        successHandler.mockClear()

        await wrapper.find('[data-test="endpoint-5"] [data-test="test"]').trigger('click')
        await flushPromises()

        expect(successHandler).not.toHaveBeenCalled()
        expect(useAlertStore().setAlert).toHaveBeenCalledWith({ type: 'danger', message: 'The test delivery failed: HTTP 500.', component_name: 'helpdesk-webhooks' })
    })

    it('marks an endpoint that keeps failing, with when it started and its last success', async () => {
        globalThis.mockHttp.reset()
        globalThis.mockHttp.onGet(/\/helpdesk\/webhooks$/).reply(200, { data: { endpoints: [
            { ...ENDPOINT, failure_count: 33, failing_since: '2026-01-05T08:12:00Z', last_success_at: '2026-01-04T10:00:00Z' },
            { ...ENDPOINT, id: 6, failure_count: 0, failing_since: null, last_success_at: null },
        ] } })
        globalThis.mockHttp.onGet(/\/helpdesk\/webhooks\/events$/).reply(200, EVENTS)
        const wrapper = mountPage()
        await flushPromises()

        const failing = wrapper.find('[data-test="endpoint-5"] [data-test="endpoint-status"]')
        expect(failing.find('.badge').text()).toBe('helpdesk.webhook_failing')
        expect(failing.find('.badge').classes()).toContain('bg-warning')
        expect(failing.find('[data-test="failing-since"]').exists()).toBe(true)
        expect(failing.find('[data-test="last-success"]').text()).toBe('helpdesk.webhook_last_success')

        const healthy = wrapper.find('[data-test="endpoint-6"] [data-test="endpoint-status"]')
        expect(healthy.find('.badge').text()).toBe('helpdesk.webhook_active')
        expect(healthy.find('[data-test="failing-since"]').exists()).toBe(false)
        expect(healthy.find('[data-test="last-success"]').text()).toBe('helpdesk.webhook_never_delivered')
    })

    it('tells an endpoint Faveo Invoicing turned off after repeated failures from one an admin turned off', async () => {
        const original = globalThis.__
        const tr = (key, params) => (params ? `${key}|${Object.values(params).join('|')}` : key)
        globalThis.__ = tr
        try {
            globalThis.mockHttp.reset()
            globalThis.mockHttp.onGet(/\/helpdesk\/webhooks$/).reply(200, { data: { endpoints: [
                { ...ENDPOINT, active: false, failure_count: 248, failing_since: '2026-01-05T08:12:00Z', disabled_at: '2026-01-06T09:00:00Z', last_success_at: null },
                { ...ENDPOINT, id: 6, active: false, failure_count: 0, failing_since: null, disabled_at: null },
            ] } })
            globalThis.mockHttp.onGet(/\/helpdesk\/webhooks\/events$/).reply(200, EVENTS)
            const wrapper = mount(HelpdeskWebhooks, {
                global: {
                    plugins: [createTestingPinia()],
                    stubs: ['AppAlert', 'AppModal', 'TextField', 'action-button', 'DeleteModal', 'spinner-loader'],
                    directives: { tooltip: {} },
                    mocks: { __: tr },
                },
            })
            await flushPromises()

            const auto = wrapper.find('[data-test="endpoint-5"] [data-test="endpoint-status"]')
            expect(auto.find('.badge').text()).toBe('helpdesk.webhook_inactive')
            const note = auto.find('[data-test="auto-disabled"]')
            expect(note.exists()).toBe(true)
            expect(note.text()).toMatch(/^helpdesk\.webhook_auto_disabled\|.+\|248$/)

            const manual = wrapper.find('[data-test="endpoint-6"] [data-test="endpoint-status"]')
            expect(manual.find('.badge').text()).toBe('helpdesk.webhook_inactive')
            expect(manual.find('[data-test="auto-disabled"]').exists()).toBe(false)
        } finally {
            globalThis.__ = original
        }
    })

    it('shows the empty state', async () => {
        globalThis.mockHttp.reset()
        globalThis.mockHttp.onGet(/\/helpdesk\/webhooks$/).reply(200, { data: { endpoints: [] } })
        globalThis.mockHttp.onGet(/\/helpdesk\/webhooks\/events$/).reply(200, EVENTS)
        const wrapper = mountPage()
        await flushPromises()

        expect(wrapper.find('[data-test="empty"]').exists()).toBe(true)
    })

    it('asks before rotating the secret in the app modal, not window.confirm', async () => {
        const confirmSpy = jest.spyOn(globalThis, 'confirm').mockImplementation(() => true)
        globalThis.mockHttp.onPost(/\/helpdesk\/webhooks\/5\/rotate-secret$/).reply(200, { data: { id: 5, secret: 'whsec_rotated' } })
        const wrapper = mountPage()
        await flushPromises()

        await wrapper.find('[data-test="rotate"]').trigger('click')
        expect(wrapper.vm.rotateTarget?.id).toBe(5)
        expect(globalThis.mockHttp.history.post.length).toBe(0)

        await wrapper.vm.rotate(wrapper.vm.rotateTarget)
        await flushPromises()

        expect(confirmSpy).not.toHaveBeenCalled()
        expect(globalThis.mockHttp.history.post[0].url).toMatch(/\/helpdesk\/webhooks\/5\/rotate-secret$/)
        expect(wrapper.vm.issued).toEqual({ id: 5, url: 'https://hooks.example.test/in', secret: 'whsec_rotated' })
        expect(wrapper.vm.rotateTarget).toBeNull()
        confirmSpy.mockRestore()
    })

    it('labels every delivery status filter option', async () => {
        globalThis.mockHttp.onGet(/\/helpdesk\/webhooks\/5\/deliveries/).reply(200, { data: { data: [] } })
        const wrapper = mountPage()
        await flushPromises()
        await wrapper.vm.showDeliveries(ENDPOINT)
        await flushPromises()

        const labels = wrapper.findAll('[data-test="status-filter"] option').map(o => o.text())
        expect(labels).toEqual(['helpdesk.webhook_status_all', 'helpdesk.webhook_status_pending', 'helpdesk.webhook_status_success', 'helpdesk.webhook_status_failed'])
        expect(labels).not.toContain('—')
    })

    it('names each row\'s icon buttons after its endpoint', async () => {
        const original = globalThis.__
        const tr = (key, params) => (params ? `${key}|${Object.values(params).join('|')}` : key)
        globalThis.__ = tr
        try {
            globalThis.mockHttp.reset()
            globalThis.mockHttp.onGet(/\/helpdesk\/webhooks$/).reply(200, { data: { endpoints: [ENDPOINT, { ...ENDPOINT, id: 6, url: 'https://hooks.example.test/other' }] } })
            globalThis.mockHttp.onGet(/\/helpdesk\/webhooks\/events$/).reply(200, EVENTS)
            const wrapper = mount(HelpdeskWebhooks, {
                global: {
                    plugins: [createTestingPinia()],
                    stubs: ['AppAlert', 'AppModal', 'TextField', 'action-button', 'DeleteModal', 'spinner-loader'],
                    directives: { tooltip: {} },
                    mocks: { __: tr },
                },
            })
            await flushPromises()

            for (const test of ['test', 'deliveries', 'toggle', 'rotate', 'delete']) {
                const names = wrapper.findAll(`[data-test="${test}"]`).map(b => b.attributes('aria-label'))
                expect(names).toHaveLength(2)
                expect(new Set(names).size).toBe(2)
                expect(names[1]).toContain('https://hooks.example.test/other')
            }
            expect(wrapper.find('[data-test="endpoint-6"] [data-test="delete"]').attributes('aria-label'))
                .toBe('helpdesk.row_action|message.delete|https://hooks.example.test/other')
        } finally {
            globalThis.__ = original
        }
    })

    it('moves focus to a new endpoint\'s secret, shown once, which reads the message with it', async () => {
        globalThis.mockHttp.onPost(/\/helpdesk\/webhooks$/).reply(201, { data: { id: 9, url: 'https://new.example.test/hook', secret: 'whsec_new' } })
        const wrapper = mountWithDialog()
        await flushPromises()

        const opener = wrapper.find('[data-test="new-webhook"]')
        opener.element.focus()
        await opener.trigger('click')
        await flushPromises()
        await wrapper.find('#text-field-url').setValue('https://new.example.test/hook')
        await wrapper.vm.createEndpoint()
        await flushPromises()

        const box = wrapper.find('[data-test="issued-secret"]')
        const input = wrapper.find('[data-test="issued-secret-value"]')
        expect(box.element.tagName).toBe('OUTPUT') // implicit role=status
        expect(document.activeElement).toBe(input.element)
        expect(document.getElementById(input.attributes('aria-describedby')).textContent).toContain('helpdesk.webhook_secret_once')
        wrapper.unmount()
    })

    it('moves focus to the rotated secret once the confirmation dialog has closed', async () => {
        globalThis.mockHttp.onPost(/\/helpdesk\/webhooks\/5\/rotate-secret$/).reply(200, { data: { id: 5, secret: 'whsec_rotated' } })
        const wrapper = mountWithDialog()
        await flushPromises()

        const rotate = wrapper.find('[data-test="rotate"]')
        rotate.element.focus()
        await rotate.trigger('click')
        await flushPromises()
        await wrapper.vm.rotate(wrapper.vm.rotateTarget)
        await flushPromises()

        expect(document.activeElement).toBe(wrapper.find('[data-test="issued-secret-value"]').element)
        wrapper.unmount()
    })

    it('does not move focus when rotating fails', async () => {
        globalThis.mockHttp.onPost(/\/helpdesk\/webhooks\/5\/rotate-secret$/).reply(500, {})
        const wrapper = mountWithDialog()
        await flushPromises()

        const rotate = wrapper.find('[data-test="rotate"]')
        rotate.element.focus()
        await rotate.trigger('click')
        await flushPromises()
        await wrapper.vm.rotate(wrapper.vm.rotateTarget)
        await flushPromises()

        expect(wrapper.find('[data-test="issued-secret"]').exists()).toBe(false)
        expect(document.activeElement).toBe(rotate.element)
        wrapper.unmount()
    })

    it('ties the URL and event errors to their fields and clears the event error once one is ticked', async () => {
        globalThis.mockHttp.onPost(/\/helpdesk\/webhooks$/).reply(422, { success: false, code: 'url_not_allowed', message: 'Give a public https URL.' })
        const wrapper = mountWithDialog()
        await flushPromises()
        await wrapper.find('[data-test="new-webhook"]').trigger('click')
        await flushPromises()

        // Refused by the server.
        await wrapper.find('#text-field-url').setValue('notaurl')
        await wrapper.vm.createEndpoint()
        await flushPromises()
        const url = wrapper.find('#text-field-url')
        expect(url.attributes('aria-invalid')).toBe('true')
        const urlError = document.getElementById(url.attributes('aria-describedby'))
        expect(urlError.textContent).toBe('Give a public https URL.')
        expect(urlError.getAttribute('role')).toBe('alert')
        expect(document.activeElement).toBe(url.element)

        // No event picked.
        await url.setValue('https://ok.example.test/hook')
        await wrapper.find('#event-all').setValue(false)
        await wrapper.vm.createEndpoint()
        await flushPromises()
        const fieldset = wrapper.find('fieldset')
        const eventsError = document.getElementById(fieldset.attributes('aria-describedby'))
        expect(eventsError.textContent).toBe('helpdesk.webhook_event_required')
        expect(eventsError.getAttribute('role')).toBe('alert')
        expect(document.activeElement).toBe(wrapper.find('#event-all').element)

        await wrapper.find('#event-invoice\\.paid').setValue(true)
        expect(wrapper.find('#events-error').exists()).toBe(false)
        expect(fieldset.attributes('aria-describedby')).toBeUndefined()
        wrapper.unmount()
    })

    it('shows a refused description on its field, focuses it, and clears it on typing', async () => {
        errorHandler.mockImplementationOnce((e, component, { setErrors }) => setErrors({ description: 'Too long.' }))
        globalThis.mockHttp.onPost(/\/helpdesk\/webhooks$/).reply(412, {})
        const wrapper = mountWithDialog()
        await flushPromises()
        wrapper.vm.openCreate()
        await flushPromises()
        wrapper.vm.form.url = 'https://hooks.example.test/new'
        await wrapper.vm.createEndpoint()
        await flushPromises()

        const field = document.getElementById('text-field-description')
        expect(field.getAttribute('aria-invalid')).toBe('true')
        expect(document.getElementById(field.getAttribute('aria-describedby')).textContent).toBe('Too long.')
        expect(document.activeElement).toBe(field)

        field.value = 'Desk'
        field.dispatchEvent(new Event('input'))
        await flushPromises()
        expect(wrapper.vm.errors.description).toBeUndefined()
        wrapper.unmount()
    })

    describe('delivery log', () => {
        const delivery = (id) => ({ id, event: 'invoice.paid', status: 'failed', attempt: 1, response_code: 500, created_at: '2026-12-10T00:00:00Z' })
        const open = (wrapper, id) => wrapper.find(`[data-test="endpoint-${id}"] [data-test="deliveries"]`).trigger('click')
        beforeEach(() => {
            globalThis.mockHttp.onGet(/\/helpdesk\/webhooks$/).reply(200, { data: { endpoints: [ENDPOINT, { ...ENDPOINT, id: 6, url: 'https://hooks.example.test/b' }] } })
        })

        it('never shows a late answer under another endpoint', async () => {
            let answerFirst
            globalThis.mockHttp.onGet(/\/webhooks\/5\/deliveries/).reply(() => new Promise(resolve => { answerFirst = () => resolve([200, { data: { data: [delivery(91)] } }]) }))
            globalThis.mockHttp.onGet(/\/webhooks\/6\/deliveries/).reply(200, { data: { data: [delivery(92)] } })
            const wrapper = mountPage()
            await flushPromises()
            await open(wrapper, 5)
            await flushPromises()
            await open(wrapper, 6)
            await flushPromises()
            answerFirst()
            await flushPromises()

            expect(wrapper.find('[data-test="delivery-92"]').exists()).toBe(true)
            expect(wrapper.find('[data-test="delivery-91"]').exists()).toBe(false)
        })

        it('shows a failed load as failed, not the previous endpoint\'s rows, and can try again', async () => {
            globalThis.mockHttp.onGet(/\/webhooks\/5\/deliveries/).reply(200, { data: { data: [delivery(91)] } })
            globalThis.mockHttp.onGet(/\/webhooks\/6\/deliveries/).replyOnce(500)
            globalThis.mockHttp.onGet(/\/webhooks\/6\/deliveries/).reply(200, { data: { data: [delivery(92)] } })
            const wrapper = mountPage()
            await flushPromises()
            await open(wrapper, 5)
            await flushPromises()
            await open(wrapper, 6)
            await flushPromises()
            expect(wrapper.find('[data-test="delivery-91"]').exists()).toBe(false)
            expect(wrapper.find('[data-test="delivery-log"]').text()).not.toContain('helpdesk.webhook_no_deliveries')

            await wrapper.find('[data-test="load-retry"]').trigger('click')
            await flushPromises()
            expect(wrapper.find('[data-test="delivery-92"]').exists()).toBe(true)
        })
    })

    it('ignores a second press of Send test, Turn off and Redeliver while the first runs', async () => {
        const waiting = []
        const hold = () => new Promise(resolve => { waiting.push(() => resolve([200, { data: {} }])) })
        globalThis.mockHttp.onGet(/\/webhooks\/5\/deliveries/).reply(200, { data: { data: [{ id: 91, event: 'invoice.paid', status: 'failed', attempt: 1, created_at: '2026-12-10T00:00:00Z' }] } })
        globalThis.mockHttp.onPost(/\/(test|redeliver)$/).reply(hold)
        globalThis.mockHttp.onPatch(/\/helpdesk\/webhooks\/5$/).reply(hold)
        const wrapper = mountPage()
        await flushPromises()
        await wrapper.find('[data-test="deliveries"]').trigger('click')
        await flushPromises()

        const buttons = ['test', 'toggle', 'redeliver'].map(name => wrapper.find(`[data-test="${name}"]`))
        for (const button of buttons) {
            await button.trigger('click')
            expect(button.attributes('aria-disabled')).toBe('true')
            await button.trigger('click')
        }
        await flushPromises()
        expect([globalThis.mockHttp.history.post.length, globalThis.mockHttp.history.patch.length]).toEqual([2, 1])

        waiting.forEach(finish => finish())
        await flushPromises()
        expect(wrapper.find('[data-test="test"]').attributes('aria-disabled')).toBe('false')
        await wrapper.find('[data-test="test"]').trigger('click')
        await flushPromises()
        expect(globalThis.mockHttp.history.post.filter(r => r.url.endsWith('/test'))).toHaveLength(2)
    })
})
