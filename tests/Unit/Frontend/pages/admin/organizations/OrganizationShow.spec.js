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

// Translations with their parameters visible, so tests can tell rows and values apart.
const tr = (key, params) => (params ? `${key}|${Object.values(params).join('|')}` : key)

function mountPage(mocks = {}, options = {}) {
    return mount(OrganizationShow, {
        ...options,
        global: {
            plugins: [createTestingPinia()],
            stubs: ['loader', 'DataTable', 'DeleteModal', 'OrganizationMembers', 'action-button', 'router-link'],
            directives: { tooltip: {} },
            mocks,
        },
    })
}

async function withTranslator(fn) {
    const original = globalThis.__
    globalThis.__ = tr
    try {
        await fn()
    } finally {
        globalThis.__ = original
    }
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

    it('says which helpdesk organisation it is linked to, in words', async () => {
        await withTranslator(async () => {
            const wrapper = mountPage({ __: tr })
            await flushPromises()

            const refs = wrapper.find('[data-test="external-refs"]')
            expect(refs.find('[data-test="external-ref-label"]').text()).toBe('organizations.linked_to_system|Faveo Helpdesk|1207')
            expect(refs.text()).not.toContain('faveo_helpdesk')
            // The Unlink button names the link it removes.
            expect(refs.find('[data-test="unlink"]').attributes('aria-label')).toBe('organizations.unlink_named|Faveo Helpdesk|1207')
        })
    })

    it('shows the sales manager, or a dash when there is none', async () => {
        const none = mountPage()
        await flushPromises()
        expect(none.find('[data-test="org-sales-manager"]').text()).toBe('—')

        globalThis.mockHttp.onGet(/\/organizations\/41$/).reply(200, { data: { ...organization, sales_manager: { id: 9, name: 'Sam Seller', email: 'sam@example.test' } } })
        const wrapper = mountPage()
        await flushPromises()
        expect(wrapper.find('[data-test="org-sales-manager"]').text()).toBe('Sam Seller')
    })

    it('explains what domains do, and what to do without one', async () => {
        const wrapper = mountPage()
        await flushPromises()
        expect(wrapper.find('[data-test="org-domains"]').text()).toContain('acme.test')
        expect(wrapper.find('[data-test="domains-explained"]').text()).toBe('organizations.domains_explained')

        globalThis.mockHttp.onGet(/\/organizations\/41$/).reply(200, { data: { ...organization, domains: [], external_refs: [] } })
        const bare = mountPage()
        await flushPromises()
        expect(bare.find('[data-test="no-domains"]').text()).toContain('organizations.no_domains')
        expect(bare.find('[data-test="not-linked"]').text()).toBe('organizations.not_linked_explained')
    })

    it('guides staff when there are no members, orders or invoices yet', async () => {
        globalThis.mockHttp.onGet(/\/organizations\/41$/).reply(200, { data: { ...organization, members_count: 0 } })
        globalThis.mockHttp.onGet(/\/organizations\/41\/summary$/).reply(200, { data: { currencies: [], order_count: 0, invoice_count: 0, payment_count: 0 } })
        const wrapper = mountPage()
        await flushPromises()

        expect(wrapper.find('[data-test="overview-no-members"]').text()).toContain('organizations.no_members_hint')
        expect(wrapper.find('[data-test="members-in-client-list"]').exists()).toBe(false)
        wrapper.vm.activate('orders')
        await flushPromises()
        expect(wrapper.find('[data-test="no-orders"]').text()).toBe('organizations.no_orders')
        expect(wrapper.find('[data-test="no-invoices"]').exists()).toBe(true)
        expect(wrapper.find('[data-test="no-payments"]').exists()).toBe(true)
    })

    it('labels the roll-up columns and explains the totals', async () => {
        globalThis.mockHttp.onGet(/\/organizations\/41\/summary$/).reply(200, { data: {
            currencies: [{ currency: 'USD', invoice_total: '1346.00', amount_paid: '291.00', payments_received: '55.00', balance: '60.00' }],
            order_count: 1, invoice_count: 3, payment_count: 1, active_order_count: 1, overdue_invoice_count: 1,
        } })
        const wrapper = mountPage()
        await flushPromises()

        const table = wrapper.find('[data-test="currency-totals"]')
        // Both figures, so they match the member's profile: recorded payments, and settled (marked paid).
        expect(table.findAll('th').map(th => th.text())).toEqual(['message.currency', 'organizations.invoice_total', 'organizations.payments_received', 'organizations.amount_settled', 'organizations.outstanding'])
        // Money as the member's profile shows it (symbol and separators), not raw numbers.
        const money = (n) => new Intl.NumberFormat(undefined, { style: 'currency', currency: 'USD' }).format(n)
        expect(table.findAll('tbody td').map(td => td.text())).toEqual(['USD', money(1346), money(55), money(291), money(60)])
        expect(table.find('[data-test="payments-received"]').text()).toBe(money(55))
        expect(table.find('td.text-success').text()).toBe(money(291))
        expect(table.find('td.text-danger').text()).toBe(money(60))
        // Scrolls inside its own box at phone width instead of widening the page.
        expect(table.element.parentElement.classList.contains('table-responsive')).toBe(true)
        expect(wrapper.text()).toContain('organizations.rollup_explained')
        expect(wrapper.find('[data-test="members-in-client-list"]').exists()).toBe(true)
    })

    it('marks the active tab for screen readers', async () => {
        const wrapper = mountPage()
        await flushPromises()

        expect(wrapper.find('[data-test="tab-overview"]').attributes('aria-selected')).toBe('true')
        await wrapper.find('[data-test="tab-members"]').trigger('click')
        expect(wrapper.find('[data-test="tab-members"]').attributes('aria-selected')).toBe('true')
        expect(wrapper.find('[data-test="tab-overview"]').attributes('aria-selected')).toBe('false')
    })

    it('ties each tab to its panel and moves between tabs with the arrow keys', async () => {
        const wrapper = mountPage({}, { attachTo: document.body })
        await flushPromises()

        const keys = ['overview', 'members', 'orders', 'invoices', 'payments', 'activity']
        for (const key of keys) {
            const tab = wrapper.find(`[data-test="tab-${key}"]`)
            const panel = wrapper.find(`#org-panel-${key}`)
            expect(tab.attributes('id')).toBe(`org-tab-${key}`)
            expect(tab.attributes('aria-controls')).toBe(`org-panel-${key}`)
            // Tabs are native buttons; the panels themselves are not extra Tab stops.
            expect(tab.element.tagName).toBe('BUTTON')
            expect(tab.attributes('type')).toBe('button')
            expect(panel.attributes('role')).toBe('tabpanel')
            expect(panel.attributes('tabindex')).toBeUndefined()
            expect(panel.attributes('aria-labelledby')).toBe(`org-tab-${key}`)
        }
        // Only the selected tab is in the Tab order.
        expect(wrapper.find('[data-test="tab-overview"]').attributes('tabindex')).toBe('0')
        expect(wrapper.find('[data-test="tab-members"]').attributes('tabindex')).toBe('-1')

        const list = wrapper.find('[role="tablist"]')
        await list.trigger('keydown', { key: 'ArrowRight' })
        await flushPromises()
        expect(wrapper.find('[data-test="tab-members"]').attributes('aria-selected')).toBe('true')
        expect(document.activeElement.id).toBe('org-tab-members')
        await list.trigger('keydown', { key: 'End' })
        expect(wrapper.find('[data-test="tab-activity"]').attributes('aria-selected')).toBe('true')
        await list.trigger('keydown', { key: 'ArrowRight' })
        expect(wrapper.find('[data-test="tab-overview"]').attributes('aria-selected')).toBe('true')
        await list.trigger('keydown', { key: 'ArrowLeft' })
        expect(wrapper.find('[data-test="tab-activity"]').attributes('aria-selected')).toBe('true')
        wrapper.unmount()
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

        await wrapper.find('[data-test="unlink"]').trigger('click')
        const modal = wrapper.findComponent({ name: 'DeleteModal' })
        expect(modal.attributes('deleteurl')).toBe('/organizations/41/external-refs/faveo_helpdesk')
        // __() returns the key in tests; the label passed to it is the readable one.
        expect(wrapper.vm.unlinkRef.system_label).toBe('Faveo Helpdesk')
    })

    it('moves focus to the Helpdesk link heading after an unlink, not to the page', async () => {
        const wrapper = mountPage({}, { attachTo: document.body })
        await flushPromises()
        globalThis.mockHttp.onGet(/\/organizations\/41$/).reply(200, { data: { ...organization, external_refs: [] } })

        const unlink = wrapper.find('[data-test="unlink"]')
        unlink.element.focus()
        await unlink.trigger('click')
        const modal = wrapper.findAllComponents({ name: 'DeleteModal' })
            .find(m => m.attributes('deleteurl') === '/organizations/41/external-refs/faveo_helpdesk')
        modal.vm.$emit('deleted')
        await flushPromises()

        expect(wrapper.find('[data-test="unlink"]').exists()).toBe(false)
        const title = wrapper.find('[data-test="helpdesk-link-title"]')
        expect(title.attributes('tabindex')).toBe('-1')
        expect(document.activeElement).toBe(title.element)
        wrapper.unmount()
    })

    it('shows activity in plain words, naming the member', async () => {
        const wrapper = mountPage()
        await flushPromises()

        wrapper.vm.activate('activity')
        await flushPromises()

        const text = wrapper.find('[data-test="activity"]').text()
        expect(text).toContain('Member added: Jane Doe <jane@acme.test>')
        expect(text).toContain('Organisation created')
        // Everything fits on one page: no "Show older entries".
        expect(wrapper.find('[data-test="activity-more"]').exists()).toBe(false)
    })

    it('reaches older activity a page at a time and moves focus to the first older entry', async () => {
        const entry = id => ({ id, description: `Entry ${id}`, causer: 'Admin', created_at: '2026-12-10T09:00:00Z' })
        globalThis.mockHttp.onGet(/\/organizations\/41\/activity$/).reply(config => {
            const page = config.params?.page ?? 1
            const ids = page === 1 ? [5, 4] : page === 2 ? [3, 2] : [1]
            return [200, { data: { data: ids.map(entry), current_page: page, last_page: 3, total: 5 } }]
        })
        const wrapper = mountPage({}, { attachTo: document.body })
        await flushPromises()
        wrapper.vm.activate('activity')
        await flushPromises()

        const items = () => wrapper.findAll('[data-test="activity"] li').map(li => li.find('strong').text())
        expect(items()).toEqual(['Entry 5', 'Entry 4'])
        expect(wrapper.find('[data-test="activity-count"]').text()).toBe('organizations.activity_shown')

        const more = wrapper.find('[data-test="activity-more"]')
        more.element.focus()
        await more.trigger('click')
        await flushPromises()
        expect(items()).toEqual(['Entry 5', 'Entry 4', 'Entry 3', 'Entry 2'])
        expect(document.activeElement.textContent).toContain('Entry 3')

        await wrapper.find('[data-test="activity-more"]').trigger('click')
        await flushPromises()
        expect(items()).toEqual(['Entry 5', 'Entry 4', 'Entry 3', 'Entry 2', 'Entry 1'])
        // The last page is shown: the button goes, and focus is on the entry it brought in.
        expect(wrapper.find('[data-test="activity-more"]').exists()).toBe(false)
        expect(document.activeElement.textContent).toContain('Entry 1')

        // Opening the tab again starts from the newest entries.
        wrapper.vm.activate('activity')
        await flushPromises()
        expect(items()).toEqual(['Entry 5', 'Entry 4'])
        wrapper.unmount()
    })

    it('loads the record tables again after the members change', async () => {
        const summary = { currencies: [], order_count: 1, invoice_count: 1, payment_count: 1 }
        globalThis.mockHttp.onGet(/\/organizations\/41\/summary$/).reply(200, { data: summary })
        const wrapper = mountPage()
        await flushPromises()
        const table = (key) => wrapper.find(`#org-panel-${key} data-table-stub`)

        for (const key of ['orders', 'invoices', 'payments', 'members']) await wrapper.find(`[data-test="tab-${key}"]`).trigger('click')
        const before = table('orders').element
        wrapper.findComponent({ name: 'OrganizationMembers' }).vm.$emit('changed')
        await flushPromises()
        expect(['orders', 'invoices', 'payments'].map(key => table(key).exists())).toEqual([false, false, false])

        await wrapper.find('[data-test="tab-orders"]').trigger('click')
        expect(table('orders').exists()).toBe(true)
        expect(table('orders').element).not.toBe(before)

        // The change can also finish while a record tab is already open: it must not go blank.
        const open = table('orders').element
        wrapper.findComponent({ name: 'OrganizationMembers' }).vm.$emit('changed')
        await flushPromises()
        expect(table('orders').exists()).toBe(true)
        expect(table('orders').element).not.toBe(open)
    })

    it('says the totals could not be loaded instead of loading for ever, and can try again', async () => {
        globalThis.mockHttp.onGet(/\/organizations\/41\/summary$/).reply(500)
        const wrapper = mountPage()
        await flushPromises()
        const overview = wrapper.find('[data-test="overview"]')
        expect(overview.find('loader-stub').exists()).toBe(false)

        globalThis.mockHttp.onGet(/\/organizations\/41\/summary$/).reply(200, { data: { currencies: [], order_count: 3, active_order_count: 2 } })
        await overview.find('[data-test="load-retry"]').trigger('click')
        await flushPromises()
        expect(overview.find('[data-test="load-failed"]').exists()).toBe(false)
        expect(overview.text()).toContain('2 / 3')
    })
})
