jest.mock('@/helpers/extraLogics', () => ({ lang: (key) => key, getIdFromUrl: jest.fn(() => 0) }))
jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
jest.mock('@/helpers/formUtils.js', () => ({ validateForm: jest.fn(() => Promise.resolve(true)), scrollToFirstError: jest.fn() }))
jest.mock('vue-router', () => ({ useRouter: () => ({ push: jest.fn() }), useRoute: () => ({ params: {}, query: {} }), RouterLink: { template: '<a><slot/></a>' } }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import OrderFilter from '@/pages/admin/orders/components/OrderFilter.vue'

describe('OrderFilter.vue', () => {
    let wrapper

    beforeEach(() => {
        wrapper = mount(OrderFilter, {
            props: { show: true, baseUrl: '' },
            global: {
                plugins: [createTestingPinia()],
                stubs: ['TextField', 'DynamicSelect', 'DatePicker', 'action-button'],
            },
        })
    })

    it('is a vue instance', () => {
        expect(wrapper.exists()).toBeTruthy()
    })

    it('renders the filter card when show is true', () => {
        expect(wrapper.find('.card').exists()).toBe(true)
    })

    it('does not render the filter card when show is false', async () => {
        await wrapper.setProps({ show: false })
        expect(wrapper.find('.card').exists()).toBe(false)
    })

    it('initialises form fields as empty/null', () => {
        expect(wrapper.vm.form.order_no).toBe('')
        expect(wrapper.vm.form.product_id).toBeNull()
        expect(wrapper.vm.form.from).toBeNull()
        expect(wrapper.vm.form.till).toBeNull()
        expect(wrapper.vm.form.domain).toBe('')
        expect(wrapper.vm.form.act_ins).toBeNull()
        expect(wrapper.vm.form.state).toBeNull()
        expect(wrapper.vm.form.kind).toBeNull()
        expect(wrapper.vm.form.only).toBeNull()
        expect(wrapper.vm.form.version).toBeNull()
    })

    it('emits "apply" with non-empty params when apply() is called', () => {
        wrapper.vm.form.order_no = 'ORD-001'
        wrapper.vm.apply()
        expect(wrapper.emitted('apply')).toBeTruthy()
        expect(wrapper.emitted('apply')[0][0]).toMatchObject({ order_no: 'ORD-001' })
    })

    it('a new product drops the plan and a version number, but keeps Latest / Outdated', () => {
        wrapper.vm.form.plan_id = { id: 3 }
        wrapper.vm.form.version = { id: '9.2.0', name: '9.2.0' }
        wrapper.vm.onProduct({ id: 8 })
        expect(wrapper.vm.form.plan_id).toBeNull()
        expect(wrapper.vm.form.version).toBeNull()
        wrapper.vm.form.version = { id: 'Outdated', name: 'Outdated' }
        wrapper.vm.onProduct({ id: 9 })
        expect(wrapper.vm.form.version.id).toBe('Outdated')
    })

    it('strips empty/null values from apply() payload', () => {
        wrapper.vm.form.order_no = 'ORD-002'
        wrapper.vm.form.domain = ''
        wrapper.vm.form.product_id = null
        wrapper.vm.apply()
        const payload = wrapper.emitted('apply')[0][0]
        expect(payload).not.toHaveProperty('domain')
        expect(payload).not.toHaveProperty('product_id')
    })

    it('reduces object values to their .id in apply() payload', () => {
        wrapper.vm.form.act_ins = { id: 'installed', name: 'Installed' }
        wrapper.vm.apply()
        const payload = wrapper.emitted('apply')[0][0]
        expect(payload.act_ins).toBe('installed')
    })

    it('filters by renewal, gateway, state and flags, and opens with the ones already applied', () => {
        wrapper.vm.form.auto_renewal = { id: 'paused', name: 'Auto (paused)' }
        wrapper.vm.form.auto_renewal_gateway = { id: 'stripe', name: 'Stripe' }
        wrapper.vm.form.state = { id: 'past_due', name: 'Past due' }
        wrapper.vm.form.only = { id: 'trial', name: 'Trials' }
        wrapper.vm.apply()
        expect(wrapper.emitted('apply')[0][0]).toEqual({ auto_renewal: 'paused', auto_renewal_gateway: 'stripe', state: 'past_due', trial: 1 })

        const reopened = mount(OrderFilter, {
            props: { show: true, initialValues: { auto_renewal: 'manual', auto_renewal_gateway: 'razorpay', state: 'expired', cancelling: '1' } },
            global: { plugins: [createTestingPinia()], stubs: ['TextField', 'DynamicSelect', 'DatePicker', 'action-button'] },
        })
        expect(reopened.vm.form.auto_renewal.id).toBe('manual')
        expect(reopened.vm.form.auto_renewal_gateway.id).toBe('razorpay')
        expect(reopened.vm.form.state.id).toBe('expired')
        expect(reopened.vm.form.only.id).toBe('cancelling')
    })

    it('filters by several features, each by its type', () => {
        wrapper.vm.features = [
            { code: 'agents', label: 'Agents', type: 'number' },
            { code: 'chat', label: 'Chat', type: 'boolean' },
            { code: 'updates', label: 'Updates', type: 'date' },
            { code: 'tier', label: 'Tier', type: 'select', options: ['basic', 'pro'] },
            { code: 'region', label: 'Region', type: 'text' },
        ]
        const blank = (code) => ({ code, has: 'yes', min: '', max: '', in: [], contains: '', from: '', till: '' })
        wrapper.vm.form.features.push(
            { ...blank('agents'), min: '6', max: '20' },
            { ...blank('chat'), min: '10' }, // ignored: on/off has nothing to narrow
            { ...blank('updates'), from: '2027-01-01' },
            { ...blank('tier'), in: ['pro'] },
            { ...blank('region'), has: 'no', contains: 'west' }, // "doesn't have it" ignores conditions
        )
        wrapper.vm.apply()
        expect(wrapper.emitted('apply')[0][0]).toEqual({ feature_filter: {
            agents: { min: '6', max: '20' }, chat: 'yes', updates: { from: '2027-01-01' }, tier: { in: ['pro'] }, region: 'no',
        } })

        wrapper.vm.form.features.splice(0)
        wrapper.vm.apply()
        expect(wrapper.emitted('apply')[1][0]).toEqual({}) // no rows, no feature filter
    })

    it('opens with the feature filter already applied', () => {
        const reopened = mount(OrderFilter, {
            props: { show: false, initialValues: { feature_filter: { agents: { min: '5' }, chat: 'no', tier: { in: ['pro'] } } } },
            global: { plugins: [createTestingPinia()], stubs: ['TextField', 'DynamicSelect', 'DatePicker', 'action-button'] },
        })
        expect(reopened.vm.form.features.map(r => [r.code, r.has, r.min, r.in])).toEqual([
            ['agents', 'yes', '5', []], ['chat', 'no', '', []], ['tier', 'yes', '', ['pro']],
        ])
    })

    it('hides the license filters, and drops them, for cloud and service orders', async () => {
        wrapper.vm.form.act_ins = { id: 'all_used' }
        wrapper.vm.form.kind = { id: 'cloud' }
        await wrapper.vm.$nextTick()
        expect(wrapper.find('dynamic-select-stub[name="act_ins"]').exists()).toBe(false)
        wrapper.vm.apply()
        expect(wrapper.emitted('apply')[0][0]).toEqual({ kind: 'cloud' })
    })

    it('resets form fields and emits "reset" when reset() is called', () => {
        wrapper.vm.form.order_no = 'ORD-003'
        wrapper.vm.reset()
        expect(wrapper.vm.form.order_no).toBe('')
        expect(wrapper.emitted('reset')).toBeTruthy()
    })

    it('offers a plan only once a real product is chosen, and clears it when the product changes', async () => {
        expect(wrapper.find('dynamic-select-stub[name="plan_id"]').exists()).toBe(false)
        wrapper.vm.form.product_id = { id: 8, name: 'Helpdesk' }
        await wrapper.vm.$nextTick()
        const plan = wrapper.find('dynamic-select-stub[name="plan_id"]')
        expect(plan.attributes('apiendpoint')).toBe('/dependency/product-plans?product_id=8')

        wrapper.vm.form.plan_id = { id: 13, name: 'Pro' }
        wrapper.vm.apply()
        expect(wrapper.emitted('apply').at(-1)[0]).toMatchObject({ product_id: 8, plan_id: 13 })

        wrapper.vm.form.product_id = 'paid' // not a product with plans
        await wrapper.vm.$nextTick()
        expect(wrapper.find('dynamic-select-stub[name="plan_id"]').exists()).toBe(false)
    })

    it('emits "close" when cancel action-button is clicked', async () => {
        const buttons = wrapper.findAll('action-button-stub')
        const cancelBtn = buttons.find(b => b.attributes('action') === 'cancel')
        await cancelBtn.trigger('click')
        expect(wrapper.emitted('close')).toBeTruthy()
    })
})
