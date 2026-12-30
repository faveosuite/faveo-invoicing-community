jest.mock('vue-router', () => ({ useRoute: () => ({ params: {}, query: {} }), RouterLink: { template: '<a><slot /></a>' } }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import PlanIndex from '@/pages/admin/products/plans/PlanIndex'

describe('PlanIndex.vue', () => {
    const wrapper = () => mount(PlanIndex, { global: { plugins: [createTestingPinia()], stubs: ['DataTable', 'AppAlert', 'ToolTip'] } })

    it('lists products from the pricing endpoint', () => {
        expect(wrapper().find('data-table-stub').attributes('url')).toBe('/pricing/products')
    })

    it('shows each billing option as a badge, off-sale ones muted', () => {
        const cell = wrapper().vm.tableOptions.templates.terms(null, { terms: [
            { name: '1 Month', status: true, is_trial: false },
            { name: 'Free Trial', status: false, is_trial: true },
        ] })
        expect(cell.children.map(b => b.children)).toEqual(['1 Month', 'Free Trial'])
        expect(cell.children[0].props.class).toContain('bg-success')
        expect(cell.children[1].props.class).toContain('text-muted')
    })

    it('opens the product\'s pricing page', () => {
        const link = wrapper().vm.tableOptions.templates.action(null, { id: 7 })
        expect(link.props.to).toBe('/products/7/pricing')
    })
})
