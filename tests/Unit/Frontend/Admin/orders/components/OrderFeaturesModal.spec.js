jest.mock('@/plugins/axios', () => ({
    get: jest.fn(() => Promise.resolve({ data: { data: {
        categories: ['Limits', 'Dates', 'Plugins'],
        entitlements: [
            { code: 'chat', label: 'Chat', type: 'boolean', category: 'Plugins', value: true },
            { code: 'off', label: 'Off one', type: 'boolean', category: 'Plugins', value: false },
            { code: 'agents', label: 'Agents', type: 'number', category: 'Limits', value: 10 },
            { code: 'storage', label: 'Storage', type: 'number', category: 'Limits', value: null },
            { code: 'zero', label: 'Zero', type: 'number', category: 'Limits', value: 0 },
            { code: 'region', label: 'Region', type: 'text', category: null, value: 'EU' },
        ],
        dates: [{ code: 'license', label: 'Subscription', ends_at: null }, { code: 'updates', label: 'Updates', ends_at: '2020-01-31' }, { code: 'support', label: 'Support', ends_at: null }],
    } } })),
}))
jest.mock('@/core/composables/useDateTime', () => ({ useDateTime: () => ({ formatDate: (d) => `D(${d})` }) }))

import { mount, flushPromises } from '@vue/test-utils'
import OrderFeaturesModal from '@/pages/admin/orders/components/OrderFeaturesModal.vue'
import http from '@/plugins/axios'

describe('OrderFeaturesModal.vue', () => {
    const make = () => mount(OrderFeaturesModal, {
        props: { order: { id: 7, number: 'ORD-7' } },
        global: { stubs: { teleport: true, RouterLink: true, loader: true } },
    })

    it('reads the order\'s features and splits values from switched-on features', async () => {
        const wrapper = make()
        await flushPromises()
        expect(http.get).toHaveBeenCalledWith('/order/7/entitlements')
        // Limits, choices and dates (not the license end) as value cards; the ended date flagged
        expect(wrapper.vm.facts.map(f => `${f.label}=${f.value}`)).toEqual([
            'Agents=10', 'Storage=message.unlimited', 'Region=EU', 'Updates=D(2020-01-31)', 'Support=message.order_feature_no_end',
        ])
        expect(wrapper.vm.facts.find(f => f.label === 'Updates').ended).toBe(true)
        // Switched-on features as chips, by category (off ones left out)
        expect(wrapper.vm.groups.map(g => [g.name, g.rows.map(r => r.label)])).toEqual([['Plugins', ['Chat']]])
    })

    it('closes from the button', async () => {
        const wrapper = make()
        await flushPromises()
        await wrapper.find('.btn-close').trigger('click')
        expect(wrapper.emitted('close')).toBeTruthy()
    })
})
