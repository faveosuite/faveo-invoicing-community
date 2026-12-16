jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
import { toRaw } from 'vue'
import { mount, flushPromises } from '@vue/test-utils'
import OrderEntitlements from '@/pages/admin/orders/components/OrderEntitlements.vue'
import ActionButton from '@/components/Reusable/ActionButton.vue'

const row = (over) => ({ category: null, type: 'boolean', plan_value: true, in_plan: true, extra: 0, overridden: false, override: null, until: null, value: true, from_code: false, ...over })
const items = [
    row({ id: 0, code: 'agents', label: 'Agents', type: 'number', value: null, from_code: true }), // from the license code: 0000, unlimited
    row({ id: 1, code: 'sla', label: 'SLA' }),
    row({ id: 2, code: 'chat', label: 'Chat', plan_value: false, extra: 1 }),
    row({ id: 3, code: 'storage', label: 'Storage', type: 'number', plan_value: null, in_plan: false, extra: 2, value: 2 }),
    row({ id: 4, code: 'sso', label: 'SSO', overridden: true, override: '1', until: '2027-01-31' }),
    ...Array.from({ length: 9 }, (_, i) => row({ id: 10 + i, code: `plugin_${i}`, label: `Plugin ${i}`, category: 'Plugins' })),
]

function make() {
    return mount(OrderEntitlements, {
        props: { orderId: 7, items, categories: ['Plugins'], available: [{ id: 99, code: 'telephony', category: 'Channels', label: 'Telephony', type: 'boolean', options: null }] },
        global: { stubs: ['AppModal', 'AppAlert', 'DeleteModal'], components: { 'action-button': ActionButton } },
    })
}

describe('OrderEntitlements.vue', () => {
    it('lists usage limits first and dates last, hands date edits to the page, and edits agents like any feature', async () => {
        const agents = row({ id: 0, code: 'agents', label: 'Agents', type: 'number', plan_value: 5, value: 25, from_code: true })
        const wrapper = mount(OrderEntitlements, {
            props: { orderId: 7, items: [agents], dates: [{ code: 'updates', label: 'Updates', ends_at: '2027-01-01', hint: 'in 20 days', tone: 'warn' }] },
            global: { stubs: ['AppModal', 'AppAlert', 'DeleteModal'], components: { 'action-button': ActionButton } },
        })
        expect(wrapper.findAll('tbody th').map(th => th.text())).toEqual(['message.pricing_group_limits', 'message.pricing_group_dates'])
        const trs = wrapper.findAll('tbody tr').filter(tr => tr.find('td').exists())
        expect(trs.map(tr => tr.find('td').text())).toEqual(['Agents', 'Updates'])
        await trs[1].find('button').trigger('click')
        expect(wrapper.emitted('edit-date')[0][0].code).toBe('updates')
        await trs[0].find('button').trigger('click')
        expect(wrapper.vm.editing.code).toBe('agents')
    })

    it('a number is set to a value or to Unlimited, never left blank', async () => {
        const Modal = { template: '<div><slot name="fields" /></div>' }
        const agents = row({ id: 0, code: 'agents', label: 'Agents', type: 'number', plan_value: 5, value: 5, from_code: true })
        const storage = row({ id: 3, code: 'storage', label: 'Storage', type: 'number', plan_value: null, value: null }) // unlimited on the plan
        const wrapper = mount(OrderEntitlements, {
            props: { orderId: 7, items: [agents, storage] },
            global: { stubs: { AppModal: Modal, AppAlert: true, DeleteModal: true, DatePicker: true }, components: { 'action-button': ActionButton } },
        })
        const trs = () => wrapper.findAll('tbody tr').filter(tr => tr.find('td').exists())
        expect(trs()[1].findAll('td')[1].text()).toBe('message.unlimited')

        await trs()[0].find('button').trigger('click')
        expect(wrapper.find('input[name="value_kind"][value="unlimited"]').exists()).toBe(true)
        expect(wrapper.vm.editing.unlimited).toBe(false)
        wrapper.vm.editing.value = ''
        await wrapper.vm.save()
        expect(globalThis.mockHttp.history.put).toHaveLength(0) // blank refused
        await flushPromises()
        expect(wrapper.text()).toContain('message.entitlement_limit_required')

        await wrapper.find('input[name="value_kind"][value="unlimited"]').setValue(true)
        globalThis.mockHttp.onPut('/order/7/entitlements/0').reply(200, { message: 'ok' })
        await wrapper.vm.save()
        expect(JSON.parse(globalThis.mockHttp.history.put[0].data)).toEqual({ unlimited: true, until: null })

        await trs()[1].find('button').trigger('click')
        expect(wrapper.vm.editing.unlimited).toBe(true) // the plan's unlimited
        globalThis.mockHttp.reset()
    })

    it('groups features: usage limits, then categories in the admin\'s order', () => {
        const wrapper = make()
        expect(wrapper.vm.groups.map(g => [g.name, g.rows.length])).toEqual([
            ['message.pricing_group_limits', 2], ['Plugins', 9], ['message.order_features', 3],
        ])
    })

    it('a search matches name or code as you type', async () => {
        const wrapper = make()
        await wrapper.find('input.globe-search').setValue('plugin_3')
        expect(wrapper.vm.groups.flatMap(g => g.rows.map(r => r.code))).toEqual(['plugin_3'])
        await wrapper.find('input.globe-search').setValue('nothing-here')
        expect(wrapper.text()).toContain('message.entitlement_no_match')
    })

    it('marks an archived feature', () => {
        const wrapper = mount(OrderEntitlements, {
            props: { orderId: 7, items: [row({ id: 1, code: 'old', label: 'Old', is_active: false })] },
            global: { stubs: ['AppModal', 'AppAlert', 'DeleteModal'], components: { 'action-button': ActionButton } },
        })
        expect(wrapper.text()).toContain('message.entitlement_archived')
    })

    it('reset asks about that feature', async () => {
        const wrapper = make()
        const sso = wrapper.findAll('tbody tr').find(tr => tr.text().includes('SSO'))
        await sso.findAll('button')[1].trigger('click')
        expect(toRaw(wrapper.vm.resetting)).toStrictEqual(items.find(i => i.code === 'sso'))
    })

    it('says where each value comes from', () => {
        const wrapper = make()
        const texts = (code) => wrapper.vm.sources(items.find(i => i.code === code)).map(p => p.text)
        expect(texts('sla')).toEqual(['message.entitlement_source_plan'])
        expect(texts('chat')).toEqual(['message.entitlement_source_bought'])
        expect(texts('storage')).toEqual(['message.entitlement_source_bought_units'])
        expect(texts('sso')).toEqual(['message.entitlement_source_override_until'])
    })

    it('"Give a feature" asks which feature, starts it switched on, and a save tells the page to reload', async () => {
        const wrapper = make()
        await wrapper.findAll('button').find(b => b.text().includes('message.entitlement_give')).trigger('click')
        expect(wrapper.vm.editing).toEqual({ giving: true, id: null })
        wrapper.vm.give('99')
        expect(wrapper.vm.editing).toMatchObject({ id: 99, value: '1', plan_value: null })

        globalThis.mockHttp.onPut('/order/7/entitlements/99').reply(200, { message: 'ok' })
        await wrapper.vm.save()
        expect(wrapper.emitted('changed')).toHaveLength(1)
    })
})
