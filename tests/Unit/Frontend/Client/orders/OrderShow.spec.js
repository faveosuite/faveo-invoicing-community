jest.mock('@/helpers/extraLogics', () => ({ lang: (key) => key, getIdFromUrl: jest.fn(() => 0) }))
jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
jest.mock('@/helpers/formUtils.js', () => ({ validateForm: jest.fn(() => Promise.resolve(true)), scrollToFirstError: jest.fn() }))
jest.mock('vue-router', () => ({
    useRouter: () => ({ push: jest.fn(), replace: jest.fn() }),
    useRoute: () => ({ params: { id: '1' }, query: {} }),
    RouterLink: { template: '<a><slot /></a>' },
}))
jest.mock('@/core/composables/useDateTime', () => ({
    useDateTime: () => ({ formatDate: (v) => v ?? '' }),
}))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import MockAdapter from 'axios-mock-adapter'
import http from '@/plugins/axios.js'
import { errorHandler, successHandler } from '@/helpers/responseHandler'
import OrderShow from '@/pages/client/orders/OrderShow.vue'

const orderFixture = {
    id: 1,
    can_renew: true,
    number: 'ORD-001',
    order_date: '2025-01-01',
    status: 'Active',
    update_ends_at: '2026-01-01',
    license_ends_at: '2026-01-01',
    serial_key: 'ABC-DEF-GHI',
    is_cloud: false,
    is_terminated: false,
    whatsapp_enabled: false,
    autorenewal_enabled: false,
    is_subscribed: false,
    user: {
        name: 'John Doe',
        email: 'john@example.com',
        mobile: '1234567890',
        address: '123 Main St',
    },
}

describe('OrderShow.vue', () => {
    let wrapper
    let axiosMock

    beforeEach(() => {
        axiosMock = new MockAdapter(http)
        axiosMock.onGet('/get-my-order/1').reply(200, { data: orderFixture })

        wrapper = mount(OrderShow, {
            global: {
                plugins: [createTestingPinia()],
                stubs: [
                    'app-card',
                    'app-alert',
                    'app-modal',
                    'data-table',
                    'action-button',
                    'alert',
                    'router-link',
                    'loader',
                    'renew-modal',
                    'whatsapp-panel',
                    'modal',
                    'select-field',
                    'client-field',
                ],
            },
        })
    })

    afterEach(() => {
        axiosMock.restore()
        jest.clearAllMocks()
    })

    it('is a vue instance', () => {
        expect(wrapper.exists()).toBeTruthy()
    })

    it('calls GET /get-my-order/:id on mount', async () => {
        await flushPromises()
        expect(axiosMock.history.get.some(r => r.url.includes('/get-my-order/1'))).toBe(true)
    })

    it('sets order data after successful API call', async () => {
        await flushPromises()
        expect(wrapper.vm.order).toEqual(orderFixture)
        expect(wrapper.vm.loading).toBe(false)
    })

    it('features: limits up top, a checklist per category with a badge only when not from the plan', async () => {
        await flushPromises()
        wrapper.vm.order = { ...orderFixture, has_extras: true, entitlements: [
            { code: 'adhocapp', label: 'Adhoc Approval', type: 'boolean', category: 'Plugins', value: true, bought: false, source: 'plan', description: 'Approve tickets outside the workflow.' },
            { code: 'adhocapppro', label: 'Adhoc Approval', type: 'boolean', category: 'Plugins', value: true, bought: false, source: 'trial', until: '2027-01-12' },
            { code: 'chat', label: 'Live Chat', type: 'boolean', category: null, value: true, bought: true, source: 'addon' },
            { code: 'storage', label: 'Storage', type: 'number', category: null, value: null, bought: false, source: 'plan' },
        ] }
        await wrapper.vm.$nextTick()
        wrapper.vm.openTab('features')
        await wrapper.vm.$nextTick()
        expect(wrapper.vm.featureGroups.map(g => [g.name, g.items.length])).toEqual([['Plugins', 2], ['message.features', 1]])
        expect(wrapper.findAll('.order-limit').map(l => l.text())).toEqual(['Storagemessage.unlimited'])
        const rows = wrapper.findAll('.order-checklist li')
        expect(rows).toHaveLength(3) // same names, both shown
        expect(rows[0].find('.rounded-full').exists()).toBe(false) // from the plan: no badge
        expect(rows[1].text()).toContain('message.order_feature_trial_until')
        expect(wrapper.vm.featureSummary).toBe('message.order_features_count, message.order_addons_count, message.order_trials_count')

        await rows[2].find('button').trigger('click') // the add-on chip opens Add-ons
        expect(wrapper.vm.activeTab).toBe('extras')

        wrapper.vm.openTab('features')
        wrapper.vm.featureSearch = 'workflow' // the filter reads descriptions too
        await wrapper.vm.$nextTick()
        expect(wrapper.findAll('.order-checklist li')).toHaveLength(1)
        expect(wrapper.findAll('.order-limit')).toHaveLength(0)
    })

    it('shows the product image in the header, and the kind icon when there is none or it fails', async () => {
        await flushPromises()
        wrapper.vm.order = { ...orderFixture, kind: 'self_hosted', product_image: 'https://x.test/logo.png' }
        await wrapper.vm.$nextTick()
        const img = wrapper.find('.order-hero-icon img')
        expect(img.attributes('src')).toBe('https://x.test/logo.png')
        await img.trigger('error')
        expect(wrapper.find('.order-hero-icon img').exists()).toBe(false)
        expect(wrapper.find('.order-hero-icon i').exists()).toBe(true)

        wrapper.vm.order = { ...orderFixture, kind: 'self_hosted', product_image: null }
        await wrapper.vm.$nextTick()
        expect(wrapper.find('.order-hero-icon i').exists()).toBe(true)
    })

    it('overview counts installations; the Installations section lists the active ones in a table', async () => {
        await flushPromises()
        const installs = [{ id: 1, domain: 'help.acme.test', ip: '10.0.0.1', version: 'v4.0.2', last_active: '2026-12-09' }]
        wrapper.vm.order = { ...orderFixture, kind: 'self_hosted', install_limit: 3, installations: installs, installations_count: 1 }
        await wrapper.vm.$nextTick()
        expect(wrapper.findAll('.order-slots span').map(x => x.classes('bg-portal-header'))).toEqual([true, false, false])
        expect(wrapper.vm.installLeft).toBe('message.order_install_left')
        expect(wrapper.text()).not.toContain('help.acme.test') // no list on the overview

        wrapper.vm.openTab('installations')
        await wrapper.vm.$nextTick()
        expect(wrapper.findAll('#panel-installations tbody tr').map(r => r.find('td').text())).toEqual(['help.acme.test'])

        wrapper.vm.order = { ...orderFixture, kind: 'self_hosted', install_limit: 1, installations: installs, installations_count: 1 }
        await wrapper.vm.$nextTick()
        expect(wrapper.vm.installLeft).toBe('message.order_install_none_left')
        wrapper.vm.order = { ...orderFixture, kind: 'self_hosted', install_limit: 0, installations: [], installations_count: 0 }
        await wrapper.vm.$nextTick()
        expect(wrapper.vm.installLeft).toBe('message.order_install_no_limit')
    })

    it('header pill follows the order state from the server', async () => {
        for (const [state, tone] of [['active', 'good'], ['expired', 'warn'], ['terminated', 'bad']]) {
            wrapper.vm.order = { ...orderFixture, state }
            await wrapper.vm.$nextTick()
            expect(wrapper.vm.statusTone).toBe(tone)
            expect(wrapper.vm.statusText).toBe(`message.order_state_${state}`)
        }
    })

    it('removes one installation and keeps the others', async () => {
        axiosMock.onDelete('/my-order/1/installations/1').reply(200, { success: true, message: 'removed' })
        wrapper.vm.order = { ...orderFixture, kind: 'self_hosted', can_reissue: true, install_limit: 2, installations_count: 2,
            installations: [{ id: 1, domain: 'a.test' }, { id: 2, domain: 'b.test' }] }
        wrapper.vm.removingInstall = wrapper.vm.order.installations[0]
        await wrapper.vm.removeInstall()
        await flushPromises()
        expect(wrapper.vm.order.installations.map(i => i.id)).toEqual([2])
        expect(wrapper.vm.removingInstall).toBe(null)
    })

    it('sells add-ons where the customer looks: plan rows, the overview, and features not in the plan', async () => {
        await flushPromises()
        axiosMock.onGet('/my-order/1/extras').reply(200, { data: { extras: [
            { id: 1, code: 'agents', label: 'Agents', type: 'number', quantity: 2, renew_quantity: 2, unit_price: 5, currency: 'INR', can_buy: true, reason: null },
            { id: 2, code: 'sla', label: 'SLA', type: 'boolean', quantity: 0, renew_quantity: 0, unit_price: 9, currency: 'INR', can_buy: true, reason: null },
            { id: 3, code: 'gone', label: 'Old thing', type: 'boolean', quantity: 0, renew_quantity: 0, unit_price: 9, currency: 'INR', can_buy: false, reason: 'Not for sale.' },
        ] } })
        wrapper.vm.order = { ...orderFixture, kind: 'self_hosted', has_extras: true, entitlements: [
            { code: 'agents', label: 'Agents', type: 'number', category: null, value: 7, bought: true, source: 'addon' },
        ] }
        await wrapper.vm.loadExtras()
        await wrapper.vm.$nextTick()
        expect(wrapper.find('.order-plan-bought').text()).toBe('message.order_plus_bought')
        expect(wrapper.find('.order-upsell').text()).toContain('SLA')
        expect(wrapper.find('.order-upsell').text()).not.toContain('Old thing') // something buyable wins over locked ones
        expect(wrapper.vm.tabs.find(t => t.id === 'extras').hint).toBe('message.order_addons_available')

        await wrapper.find('.order-plan-add').trigger('click')
        expect(wrapper.vm.buyingExtra.code).toBe('agents')

        wrapper.vm.openTab('features')
        await wrapper.vm.$nextTick()
        expect(wrapper.findAll('.order-not-in-plan li').map(l => l.text())).toEqual([expect.stringContaining('SLA')])
    })

    it('names the features when there are only a few, instead of a bare "1 feature"', async () => {
        await flushPromises()
        wrapper.vm.order = { ...orderFixture, entitlements: [
            { code: 'reports', label: 'Reports', type: 'boolean', category: null, value: true, source: 'plan' },
        ] }
        await wrapper.vm.$nextTick()
        expect(wrapper.vm.featureSummary).toBe('message.order_feature_one')
    })

    it('shows an unlimited limit (null) instead of hiding it', async () => {
        await flushPromises()
        wrapper.vm.order = { ...orderFixture, entitlements: [
            { code: 'storage', label: 'Storage', type: 'number', value: null },
            { code: 'mailboxes', label: 'Mailboxes', type: 'number', value: 3 },
            { code: 'region', label: 'Region', type: 'text', value: null },
        ] }
        wrapper.vm.openTab('overview')
        await wrapper.vm.$nextTick()
        expect(wrapper.findAll('.order-plan-rows li').map(c => c.text())).toEqual(['Storagemessage.unlimited', 'Mailboxes3'])
    })

    it('sets loading to false when API returns 500', async () => {
        axiosMock.onGet('/get-my-order/1').reply(500, { message: 'Server error' })

        const w = mount(OrderShow, {
            global: {
                plugins: [createTestingPinia()],
                stubs: [
                    'app-card', 'app-alert', 'app-modal', 'data-table',
                    'action-button', 'alert', 'router-link', 'loader',
                    'renew-modal', 'whatsapp-panel', 'modal',
                    'select-field', 'client-field',
                ],
            },
        })
        await flushPromises()
        expect(w.vm.loading).toBe(false)
        w.unmount()
    })

    it('calls errorHandler when API returns 500', async () => {
        axiosMock.onGet('/get-my-order/1').reply(500, { message: 'Server error' })

        const w = mount(OrderShow, {
            global: {
                plugins: [createTestingPinia()],
                stubs: [
                    'app-card', 'app-alert', 'app-modal', 'data-table',
                    'action-button', 'alert', 'router-link', 'loader',
                    'renew-modal', 'whatsapp-panel', 'modal',
                    'select-field', 'client-field',
                ],
            },
        })
        await flushPromises()
        expect(errorHandler).toHaveBeenCalled()
        w.unmount()
    })

    it('opens the Overview first, and old links land where their content is now', async () => {
        await flushPromises()
        expect(wrapper.vm.tabs.map(t => t.id)).toEqual(['overview', 'features', 'installations', 'billing'])
        expect(wrapper.vm.activeTab).toBe('overview')
        expect(wrapper.vm.pickTab('invoice')).toBe('billing')
        expect(wrapper.vm.pickTab('license')).toBe('overview')
        expect(wrapper.vm.pickTab('cloud')).toBe('overview') // not a cloud order
    })

    it('the menu follows what was bought: servers for self-hosted, none for cloud or a service', async () => {
        await flushPromises()
        wrapper.vm.order = { ...orderFixture, kind: 'self_hosted', whatsapp_enabled: true, installations_count: 2, installations: [], invoices_count: 3 }
        await wrapper.vm.$nextTick()
        expect(wrapper.vm.tabs.map(t => t.id)).toEqual(['overview', 'features', 'installations', 'billing', 'whatsapp'])
        expect(wrapper.vm.tabs.find(t => t.id === 'billing').count).toBe(3)

        wrapper.vm.order = { ...orderFixture, kind: 'cloud', can_manage_cloud: true }
        await wrapper.vm.$nextTick()
        expect(wrapper.vm.tabs.map(t => t.id)).toEqual(['overview', 'features', 'billing'])

        wrapper.vm.order = { ...orderFixture, kind: 'service', serial_key: null }
        await wrapper.vm.$nextTick()
        expect(wrapper.vm.tabs.map(t => t.id)).toEqual(['overview', 'features', 'billing'])
        await wrapper.find('#tab-billing').trigger('click')
        expect(wrapper.vm.activeTab).toBe('billing')
    })

    it('a service order shows what is included, never a license key', async () => {
        await flushPromises()
        wrapper.vm.order = { ...orderFixture, kind: 'service', serial_key: null, entitlements: [{ code: 'support', label: 'Priority support', type: 'boolean', value: true }] }
        wrapper.vm.openTab('overview')
        await wrapper.vm.$nextTick()
        expect(wrapper.find('#license-title').exists()).toBe(false)
        expect(wrapper.find('#included-title').exists()).toBe(true)
        expect(wrapper.find('.order-included').text()).toContain('Priority support')
    })

    it('the overview shows every end date once ("Never" when none) and why renewing isn\'t offered', async () => {
        await flushPromises()
        wrapper.vm.order = { ...orderFixture, can_renew: false, license_ends_at: null,
            dates: [{ code: 'updates', label: 'Updates', ends_at: '2027-11-20' }, { code: 'support', label: 'Support', ends_at: null }] }
        await wrapper.vm.$nextTick()
        const rows = wrapper.findAll('.order-dates > div').map(d => d.text())
        expect(rows).toEqual(['message.order_subscription_endsmessage.order_date_never', 'message.order_date_until2027-11-20', 'message.order_date_untilmessage.order_date_never'])
        expect(wrapper.text()).toContain('message.order_perpetual_no_renewal')
    })

    it('an offline license asks to activate first; once activated it lists the files to download', async () => {
        await new Promise(r => setTimeout(r, 0))
        wrapper.vm.order.license_domain = null
        wrapper.vm.order.license_machine_id = null
        wrapper.vm.openLicenseModal('files')
        expect(wrapper.vm.licenseModal).toBe('activate')

        // FLC1. + base64url({ domain, machine_id })
        const code = 'FLC1.' + btoa(JSON.stringify({ domain: 'https://desk.acme.test/sub/public', machine_id: 'm1' })).replace(/\+/g, '-').replace(/\//g, '_')
        axiosMock.onPost('/license-binding').reply(200, { message: 'ok' })
        wrapper.vm.bindingForm.activationCode = code
        await wrapper.vm.submitBinding()
        expect(wrapper.vm.licenseModal).toBe('files')
        expect(wrapper.vm.boundHost).toBe('desk.acme.test')
        expect(wrapper.vm.isLicenseBound()).toBe(true)
    })

    it('showCloudTab is false when order.is_cloud is false', async () => {
        await flushPromises()
        expect(wrapper.vm.showCloudTab).toBe(false)
    })

    it('showAutoRenewTab is false when autorenewal_enabled is false', async () => {
        await flushPromises()
        expect(wrapper.vm.showAutoRenewTab).toBe(false)
    })

    it('billTone gives invoice and payment statuses the same pill tones as the invoice list', async () => {
        await flushPromises()
        const tone = wrapper.vm.billTone
        expect(['Paid', 'success'].map(tone)).toEqual(['good', 'good'])
        expect(['Pending', 'unpaid', 'partially paid'].map(tone)).toEqual(['warn', 'warn', 'warn'])
        expect(['cancelled', 'overdue', 'failed'].map(tone)).toEqual(['bad', 'bad', 'bad'])
        expect(tone('unknown')).toBe('muted')
        expect(tone(null)).toBe('muted')
    })


    it('showRenewModal defaults to false', () => {
        expect(wrapper.vm.showRenewModal).toBe(false)
    })

    it('shows alert warning when order data is null', async () => {
        axiosMock.onGet('/get-my-order/1').reply(200, { data: null })

        const w = mount(OrderShow, {
            global: {
                plugins: [createTestingPinia()],
                stubs: [
                    'app-card', 'app-alert', 'app-modal', 'data-table',
                    'action-button', 'alert', 'router-link', 'loader',
                    'renew-modal', 'whatsapp-panel', 'modal',
                    'select-field', 'client-field',
                ],
            },
        })
        await flushPromises()
        expect(w.vm.order).toBeNull()
        w.unmount()
    })
})

// ── Additional coverage for uncovered functions ─────────────────────────────
describe('OrderShow.vue — modal and state helpers', () => {
    let wrapper
    let axiosMock

    const STUBS = [
        'app-card', 'app-alert', 'app-modal', 'data-table', 'action-button',
        'alert', 'router-link', 'loader', 'renew-modal', 'whatsapp-panel',
        'modal', 'select-field', 'client-field',
    ]

    beforeEach(async () => {
        axiosMock = new MockAdapter(http)
        axiosMock.onGet('/get-my-order/1').reply(200, { data: orderFixture })
        wrapper = mount(OrderShow, { global: { plugins: [createTestingPinia()], stubs: STUBS } })
        await flushPromises()
        wrapper.vm.order = { ...orderFixture }
    })

    afterEach(() => { axiosMock.restore(); jest.clearAllMocks() })

    // ── Computed properties ──────────────────────────────────────────
    it('gatewayOptions shows all gateways when order has no available_gateways', () => {
        wrapper.vm.order = { ...orderFixture, available_gateways: [] }
        expect(wrapper.vm.gatewayOptions.map(g => g.id)).toEqual(['stripe', 'razorpay'])
    })

    it('gatewayOptions filters to available_gateways when set', () => {
        wrapper.vm.order = { ...orderFixture, available_gateways: ['stripe'] }
        expect(wrapper.vm.gatewayOptions.map(g => g.id)).toEqual(['stripe'])
    })

    // The server decides (OrderPolicy::manageCloud) — the page only reads can_manage_cloud.
    it('showCloudTab follows can_manage_cloud from the server', () => {
        wrapper.vm.order = { ...orderFixture, is_cloud: true, status: 'Active', can_manage_cloud: true }
        expect(wrapper.vm.showCloudTab).toBe(true)
    })

    it('showCloudTab is false when the server says the cloud cannot be managed', () => {
        wrapper.vm.order = { ...orderFixture, is_cloud: true, status: 'Active', can_manage_cloud: false }
        expect(wrapper.vm.showCloudTab).toBe(false)
    })

    it('showAutoRenewTab is true when autorenewal_enabled is true', () => {
        wrapper.vm.order = { ...orderFixture, autorenewal_enabled: true }
        expect(wrapper.vm.showAutoRenewTab).toBe(true)
    })

    it('showAutoRenewTab is false when nothing on the order expires', () => {
        wrapper.vm.order = { ...orderFixture, autorenewal_enabled: true, can_renew: false }
        expect(wrapper.vm.showAutoRenewTab).toBe(false)
    })

    // ── Domain modal ─────────────────────────────────────────────────
    it('openDomainModal opens the domain modal and clears form', () => {
        wrapper.vm.domainForm.newDomain = 'old-domain'
        wrapper.vm.openDomainModal()
        expect(wrapper.vm.showDomainModal).toBe(true)
        expect(wrapper.vm.domainForm.newDomain).toBe('')
    })

    it('closeDomainModal closes the domain modal', () => {
        wrapper.vm.showDomainModal = true
        wrapper.vm.closeDomainModal()
        expect(wrapper.vm.showDomainModal).toBe(false)
    })

    it('submitDomain returns early when cloud is null', async () => {
        wrapper.vm.cloud = null
        await wrapper.vm.submitDomain()
        expect(axiosMock.history.post.length).toBe(0)
    })

    it('submitDomain posts to change/domain and closes modal on success', async () => {
        axiosMock.onPost('/change/domain').reply(200, { message: 'Changed' })
        wrapper.vm.cloud = { installation_path: 'old.com', serial_key: 'KEY', product_id: 1, order_id: 1 }
        wrapper.vm.domainForm.newDomain = 'new.com'
        await wrapper.vm.submitDomain()
        await flushPromises()
        expect(axiosMock.history.post.some(r => r.url.includes('/change/domain'))).toBe(true)
        expect(wrapper.vm.showDomainModal).toBe(false)
    })

    it('submitDomain calls errorHandler on failure', async () => {
        axiosMock.onPost('/change/domain').reply(500)
        wrapper.vm.cloud = { installation_path: 'old.com', serial_key: 'K', product_id: 1, order_id: 1 }
        wrapper.vm.domainForm.newDomain = 'new.com'
        await wrapper.vm.submitDomain()
        await flushPromises()
        expect(errorHandler).toHaveBeenCalled()
    })

    // ── Plan modal ───────────────────────────────────────────────────
    it('openPlanModal opens the modal and resets plan form', () => {
        wrapper.vm.planForm.planId = '5'
        wrapper.vm.openPlanModal()
        expect(wrapper.vm.showPlanModal).toBe(true)
        expect(wrapper.vm.planForm.planId).toBe('')
    })

    it('closePlanModal closes the plan modal', () => {
        wrapper.vm.showPlanModal = true
        wrapper.vm.closePlanModal()
        expect(wrapper.vm.showPlanModal).toBe(false)
    })

    it('onPlanChange updates planForm.planId', () => {
        wrapper.vm.onPlanChange({ id: 3 })
        expect(wrapper.vm.planForm.planId).toBe(3)
    })

    it('fetchPlanCost clears planCost when cloud is null', async () => {
        wrapper.vm.cloud = null
        await wrapper.vm.fetchPlanCost()
        expect(wrapper.vm.planCost).toBeNull()
    })

    it('fetchPlanCost fetches and sets planCost on success', async () => {
        axiosMock.onPost('/get-cloud-upgrade-cost').reply(200, { price_to_be_paid: '$20' })
        wrapper.vm.cloud = { order_id: 1 }
        wrapper.vm.planForm.planId = 2
        await wrapper.vm.fetchPlanCost()
        await flushPromises()
        expect(wrapper.vm.planCost).toEqual({ price_to_be_paid: '$20' })
    })

    it('submitPlan returns early when no planId', async () => {
        wrapper.vm.cloud = { order_id: 1 }
        wrapper.vm.planForm.planId = ''
        await wrapper.vm.submitPlan()
        expect(axiosMock.history.post.length).toBe(0)
    })

    it('submitPlan posts to upgradeDowngradeCloud and resets busy', async () => {
        axiosMock.onPost('/upgradeDowngradeCloud').reply(200, { data: {} })
        wrapper.vm.cloud = { order_id: 1 }
        wrapper.vm.planForm.planId = 2
        await wrapper.vm.submitPlan()
        await flushPromises()
        expect(wrapper.vm.planBusy).toBe(false)
    })

    // ── Copy license ─────────────────────────────────────────────────
    it('copyLicense returns early when serial_key is absent', async () => {
        wrapper.vm.order = { ...orderFixture, serial_key: '' }
        await wrapper.vm.copyLicense()
        expect(wrapper.vm.copied).toBe(false)
    })

    it('copyLicense sets copied=true on success then resets after timeout', async () => {
        jest.useFakeTimers()
        Object.assign(navigator, {
            clipboard: { writeText: jest.fn().mockResolvedValue(undefined) },
        })
        await wrapper.vm.copyLicense()
        expect(wrapper.vm.copied).toBe(true)
        jest.advanceTimersByTime(2001)
        expect(wrapper.vm.copied).toBe(false)
        jest.useRealTimers()
    })

    // ── Reissue license ──────────────────────────────────────────────
    it('reissueLicense patches reissue-license and clears the installations it freed', async () => {
        axiosMock.onPatch('/reissue-license').reply(200, { message: 'Reissued' })
        wrapper.vm.order = { ...orderFixture, installations: [{ id: 1, domain: 'a.test' }], installations_count: 1 }
        await wrapper.vm.reissueLicense()
        await flushPromises()
        expect(wrapper.vm.order.installations).toEqual([])
        expect(wrapper.vm.reissuing).toBe(false)
    })

    it('reissueLicense calls errorHandler on failure', async () => {
        axiosMock.onPatch('/reissue-license').reply(500)
        await wrapper.vm.reissueLicense()
        await flushPromises()
        expect(errorHandler).toHaveBeenCalled()
    })

    it('reissueLicense returns early when already reissuing', async () => {
        wrapper.vm.reissuing = true
        await wrapper.vm.reissueLicense()
        expect(axiosMock.history.patch.length).toBe(0)
    })

    // ── Auto-renewal modals ──────────────────────────────────────────
    it('closeRenewalModal closes the renewal modal and clears gateway', () => {
        wrapper.vm.showRenewalModal = true
        wrapper.vm.selectedGateway = 'stripe'
        wrapper.vm.closeRenewalModal()
        expect(wrapper.vm.showRenewalModal).toBe(false)
        expect(wrapper.vm.selectedGateway).toBe('')
    })

    it('closeStripeRenewalModal closes the Stripe renewal modal', () => {
        wrapper.vm.showStripeRenewalModal = true
        wrapper.vm.stripeRenewalBusy = true
        wrapper.vm.closeStripeRenewalModal()
        expect(wrapper.vm.showStripeRenewalModal).toBe(false)
        expect(wrapper.vm.stripeRenewalBusy).toBe(false)
    })

    it('closeDisableRenewalModal closes the disable renewal modal', () => {
        wrapper.vm.showDisableRenewalModal = true
        wrapper.vm.closeDisableRenewalModal()
        expect(wrapper.vm.showDisableRenewalModal).toBe(false)
    })

    it('confirmDisableRenewal posts to disable endpoint and updates order state', async () => {
        axiosMock.onPost('/auto-renewal/1/disable').reply(200, { message: 'Disabled' })
        wrapper.vm.order = { ...orderFixture, is_subscribed: true }
        await wrapper.vm.confirmDisableRenewal()
        await flushPromises()
        expect(wrapper.vm.order.is_subscribed).toBe(false)
        expect(wrapper.vm.renewalBusy).toBe(false)
    })

    it('confirmDisableRenewal calls errorHandler on failure', async () => {
        axiosMock.onPost('/auto-renewal/1/disable').reply(500)
        wrapper.vm.order = { ...orderFixture, is_subscribed: true }
        await wrapper.vm.confirmDisableRenewal()
        await flushPromises()
        expect(errorHandler).toHaveBeenCalled()
    })

    it('enableAutoRenewal returns early when no gateway selected', async () => {
        wrapper.vm.selectedGateway = ''
        await wrapper.vm.enableAutoRenewal()
        expect(axiosMock.history.post.length).toBe(0)
    })

    it('enableAutoRenewal posts the gateway and shows the new state when no approval is needed', async () => {
        axiosMock.onPost('/auto-renewal/1/enable').reply(200, { data: { approval: null, auto_renewal: { state: 'active' } } })
        wrapper.vm.selectedGateway = 'stripe'
        await wrapper.vm.enableAutoRenewal()
        await flushPromises()
        expect(JSON.parse(axiosMock.history.post[0].data)).toEqual({ gateway: 'stripe' })
        expect(wrapper.vm.order.is_subscribed).toBe(true)
        expect(wrapper.vm.renewalBusy).toBe(false)
    })

    it('enableAutoRenewal refused (422) keeps the modal open and offers renew with opt-in', async () => {
        axiosMock.onPost('/auto-renewal/1/enable').reply(422, { message: 'Too close to expiry' })
        wrapper.vm.selectedGateway = 'razorpay'
        await wrapper.vm.enableAutoRenewal()
        await flushPromises()
        expect(wrapper.vm.showRenewalModal).toBe(true)
        expect(wrapper.vm.offerRenewWithOptIn).toBe(true)
        expect(wrapper.vm.renewalBusy).toBe(false)
    })

    // ── payRenewalStripe — card validation ───────────────────────────
    it('payRenewalStripe sets errors on empty card fields and returns', async () => {
        wrapper.vm.renewalCard.complete.number = false
        wrapper.vm.renewalCard.complete.expiry = false
        wrapper.vm.renewalCard.complete.cvc    = false
        await wrapper.vm.payRenewalStripe()
        expect(wrapper.vm.renewalCardErrors.number).toBeTruthy()
        expect(wrapper.vm.renewalCardErrors.expiry).toBeTruthy()
        expect(wrapper.vm.renewalCardErrors.cvc).toBeTruthy()
    })

    it('payRenewalStripe does not confirm when card is incomplete', async () => {
        wrapper.vm.renewalCard.complete.number = false
        await wrapper.vm.payRenewalStripe()
        expect(axiosMock.history.post.length).toBe(0)
    })

    // ── finalizeV2 ───────────────────────────────────────────────────
    it('finalizeV2 confirms the setup and shows the new state', async () => {
        axiosMock.onPost('/auto-renewal/1/confirm').reply(200, { data: { auto_renewal: { state: 'active' } } })
        wrapper.vm.order = { ...orderFixture, is_subscribed: false }
        await wrapper.vm.finalizeV2({ setup_intent: 'seti_1' })
        await flushPromises()
        expect(JSON.parse(axiosMock.history.post[0].data)).toEqual({ setup_intent: 'seti_1' })
        expect(wrapper.vm.order.is_subscribed).toBe(true)
        expect(wrapper.vm.showStripeRenewalModal).toBe(false)
    })

    it('finalizeV2 closes the card modal on failure', async () => {
        axiosMock.onPost('/auto-renewal/1/confirm').reply(500)
        wrapper.vm.showStripeRenewalModal = true
        await wrapper.vm.finalizeV2({ setup_intent: 'seti_1' })
        await flushPromises()
        expect(wrapper.vm.showStripeRenewalModal).toBe(false)
        expect(errorHandler).toHaveBeenCalled()
    })

    // ── loadScript ───────────────────────────────────────────────────
    it('loadScript resolves immediately for already-loaded scripts', async () => {
        const src = 'https://checkout.razorpay.com/v1/checkout.js'
        const s = document.createElement('script')
        s.src = src
        document.head.appendChild(s)
        await expect(wrapper.vm.loadScript(src)).resolves.toBeUndefined()
    })

    // ── loadCloud ─────────────────────────────────────────────────────────
    it('loadCloud loads cloud data on success', async () => {
        const cloudData = { plan: 'starter', order_id: 1 }
        axiosMock.onGet('/get-cloud-settings/1').reply(200, { data: cloudData })
        await flushPromises()
        await wrapper.vm.loadCloud()
        await flushPromises()
        expect(wrapper.vm.cloud).toEqual(cloudData)
        expect(wrapper.vm.cloudLoading).toBe(false)
        expect(wrapper.vm.cloudLoaded).toBe(true)
    })

    it('loadCloud does not re-fetch when cloudLoaded is already true', async () => {
        axiosMock.resetHistory()
        wrapper.vm.cloudLoaded = true
        await wrapper.vm.loadCloud()
        await flushPromises()
        expect(axiosMock.history.get.filter(r => r.url && r.url.includes('cloud-settings')).length).toBe(0)
    })

    it('loadCloud sets cloudLoading to false on error', async () => {
        wrapper.vm.cloudLoaded = false
        axiosMock.onGet('/get-cloud-settings/1').reply(500)
        await wrapper.vm.loadCloud()
        await flushPromises()
        expect(wrapper.vm.cloudLoading).toBe(false)
    })

    // ── Domain modal ──────────────────────────────────────────────────────────
    it('openDomainModal sets showDomainModal=true', () => {
        wrapper.vm.openDomainModal()
        expect(wrapper.vm.showDomainModal).toBe(true)
    })

    it('closeDomainModal sets showDomainModal=false', () => {
        wrapper.vm.showDomainModal = true
        wrapper.vm.closeDomainModal()
        expect(wrapper.vm.showDomainModal).toBe(false)
    })

    it('submitDomain returns early when cloud is null', async () => {
        wrapper.vm.cloud = null
        axiosMock.resetHistory()
        await wrapper.vm.submitDomain()
        expect(axiosMock.history.post.length).toBe(0)
    })

    it('submitDomain posts new domain and closes modal on success', async () => {
        axiosMock.onPost('/change/domain').reply(200, { message: 'ok' })
        wrapper.vm.cloud = { installation_path: '/old', serial_key: 'KEY', product_id: 1, order_id: 1 }
        wrapper.vm.showDomainModal = true
        wrapper.vm.domainForm.newDomain = 'new.example.com'
        await wrapper.vm.submitDomain()
        await flushPromises()
        expect(wrapper.vm.showDomainModal).toBe(false)
        expect(wrapper.vm.domainBusy).toBe(false)
    })

    it('submitDomain handles API error', async () => {
        axiosMock.onPost('/change/domain').reply(422, { message: 'Invalid' })
        wrapper.vm.cloud = { installation_path: '/old', serial_key: 'KEY', product_id: 1, order_id: 1 }
        wrapper.vm.showDomainModal = true
        await wrapper.vm.submitDomain()
        await flushPromises()
        expect(wrapper.vm.domainBusy).toBe(false)
    })

    // ── Plan modal ────────────────────────────────────────────────────────────
    it('openPlanModal sets showPlanModal=true', () => {
        wrapper.vm.openPlanModal()
        expect(wrapper.vm.showPlanModal).toBe(true)
    })

    it('closePlanModal sets showPlanModal=false', () => {
        wrapper.vm.showPlanModal = true
        wrapper.vm.closePlanModal()
        expect(wrapper.vm.showPlanModal).toBe(false)
    })

    it('fetchPlanCost returns early when cloud is null', async () => {
        wrapper.vm.cloud = null
        wrapper.vm.planForm.planId = '5'
        axiosMock.resetHistory()
        await wrapper.vm.fetchPlanCost()
        expect(axiosMock.history.post.filter(r => r.url && r.url.includes('plan')).length).toBe(0)
    })

    it('fetchPlanCost calls cost API and sets planCost', async () => {
        axiosMock.onPost('/get-cloud-upgrade-cost').reply(200, { priceTotal: 100 })
        wrapper.vm.cloud = { order_id: 1 }
        wrapper.vm.planForm.planId = '5'
        await wrapper.vm.fetchPlanCost()
        await flushPromises()
        expect(wrapper.vm.planCost).not.toBeNull()
    })

    it('fetchPlanCost returns early when planId is empty', async () => {
        axiosMock.resetHistory()
        wrapper.vm.cloud = { order_id: 1 }
        wrapper.vm.planForm.planId = ''
        await wrapper.vm.fetchPlanCost()
        expect(axiosMock.history.post.filter(r => r.url && r.url.includes('plan')).length).toBe(0)
    })

    it('submitPlan returns early when cloud is null', async () => {
        wrapper.vm.cloud = null
        axiosMock.resetHistory()
        await wrapper.vm.submitPlan()
        expect(axiosMock.history.post.length).toBe(0)
    })

    it('submitPlan posts and sets planBusy=false on success', async () => {
        axiosMock.onPost('/upgradeDowngradeCloud').reply(200, { data: {} })
        wrapper.vm.cloud = { order_id: 1 }
        wrapper.vm.planForm.planId = '5'
        await wrapper.vm.submitPlan()
        await flushPromises()
        expect(wrapper.vm.planBusy).toBe(false)
    })

    it('submitPlan handles API error', async () => {
        axiosMock.onPost('/upgradeDowngradeCloud').reply(500)
        wrapper.vm.cloud = { order_id: 1 }
        wrapper.vm.planForm.planId = '5'
        await wrapper.vm.submitPlan()
        await flushPromises()
        expect(wrapper.vm.planBusy).toBe(false)
    })

    // ── Computed branches ─────────────────────────────────────────────────────
    it('showCloudTab is true when the server allows managing the cloud', async () => {
        await flushPromises()
        wrapper.vm.order = { ...orderFixture, is_cloud: true, status: 'Active', can_manage_cloud: true }
        await wrapper.vm.$nextTick()
        expect(wrapper.vm.showCloudTab).toBe(true)
    })

    it('showCloudTab is false when order status is Terminated', async () => {
        await flushPromises()
        wrapper.vm.order = { ...orderFixture, is_cloud: true, status: 'Terminated' }
        await wrapper.vm.$nextTick()
        expect(wrapper.vm.showCloudTab).toBe(false)
    })

    it('showAutoRenewTab is true when autorenewal_enabled', async () => {
        await flushPromises()
        wrapper.vm.order = { ...orderFixture, autorenewal_enabled: true }
        await wrapper.vm.$nextTick()
        expect(wrapper.vm.showAutoRenewTab).toBe(true)
    })

    it('gatewayOptions returns lowercase gateway list', async () => {
        await flushPromises()
        wrapper.vm.order = { ...orderFixture, available_gateways: ['Stripe', 'Razorpay'] }
        await wrapper.vm.$nextTick()
        expect(wrapper.vm.gatewayOptions).toContainEqual(expect.objectContaining({ id: 'stripe' }))
    })

    it('gatewayOptions returns all gateways when available_gateways is empty', async () => {
        await flushPromises()
        wrapper.vm.order = { ...orderFixture, available_gateways: [] }
        await wrapper.vm.$nextTick()
        expect(wrapper.vm.gatewayOptions.length).toBeGreaterThan(0)
    })

    it('onPlanChange sets planForm.planId from object with id', () => {
        wrapper.vm.onPlanChange({ id: '7' })
        expect(wrapper.vm.planForm.planId).toBe('7')
    })

    it('onPlanChange defaults to empty string when passed null', () => {
        wrapper.vm.onPlanChange(null)
        expect(wrapper.vm.planForm.planId).toBe('')
    })
})
