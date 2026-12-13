jest.mock('vue-router', () => ({ useRouter: () => ({ push: jest.fn() }) }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import PlanCard from '@/pages/client/store/components/PlanCard.vue'

// The theme's select is a global; a stub with the props the card passes
const DynamicSelect = { name: 'dynamic-select', props: ['elements', 'value', 'onChange'], template: '<div class="store-card-period" />' }

const month = { id: 1, term: '1 Month', price: '10.00', original: null, offer_pct: 0, renew: '10.00', per_month: null, original_per_month: null, one_time: false, free: false }
const year  = { id: 2, term: '1 Year', price: '96.00', original: '120.00', offer_pct: 20, renew: '110.00', per_month: '8.00', original_per_month: '10.00', one_time: false, free: false }
const product = (over = {}) => ({ id: 9, name: 'Pro', short_description: '', description: '', highlighted: false, is_cloud: false,
    plans: [month, year], fallback_plan_id: 1, button: { type: 'order', label: 'Order Now', product_id: 9 }, ...over })
const card = (term, over) => mount(PlanCard, { props: { product: product(over), term, currencySymbol: '$' }, global: { plugins: [createTestingPinia()], stubs: { modal: true, 'mat-icon': true, CloudDomainField: true, 'dynamic-select': DynamicSelect } } })

describe('PlanCard.vue', () => {
    it('shows the plan for the page term: a monthly price for a year, the offer and what is paid today', () => {
        const w = card('1 Year')
        expect(w.find('.store-card-amount').text()).toBe('$8.00')
        expect(w.find('.store-card-was').text()).toBe('$10.00')
        expect(w.find('.store-card-tag-offer').exists()).toBe(true)
        expect(w.find('.store-card-today').text()).toBe('message.store_pay_today message.store_renews_at')
    })

    it('with a page term, follows it and offers no choice of its own', () => {
        const w = card('1 Month')
        expect(w.find('.store-card-period').exists()).toBe(false)
        expect(w.find('.store-card-amount').text()).toBe('$10.00')
    })

    it('with no page term, starts on its cheapest paid plan and lets the customer pick another', async () => {
        const w = card(null)
        expect(w.find('.store-card-amount').text()).toBe('$10.00')
        const select = w.findComponent(DynamicSelect)
        expect(select.props('elements').map(o => o.name)).toEqual(['1 Month', '1 Year'])

        select.props('onChange')({ id: 2, name: '1 Year' })
        await w.vm.$nextTick()
        expect(w.find('.store-card-amount').text()).toBe('$8.00')
        expect(w.find('.store-card-today').text()).toContain('message.store_pay_today')
    })

    it('has no choice to offer when it sells a single period', () => {
        expect(card(null, { plans: [year], fallback_plan_id: 2 }).find('.store-card-period').exists()).toBe(false)
    })

    it('shows Custom pricing and no offer for a contact-sales product', () => {
        const w = card('1 Year', { button: { type: 'contact', label: 'Contact Sales', url: '/contact-us' } })
        expect(w.find('.store-card-amount').text()).toBe('message.custom_pricing')
        expect(w.find('.store-card-tag-offer').exists()).toBe(false)
        expect(w.find('.store-card-today').text()).toBe('message.store_contact_today')
    })

    it('says nothing is paid today on a free plan, so the card has no empty line', () => {
        const w = card('1 Month', { plans: [{ ...month, price: null, free: true }] })
        expect(w.find('.store-card-amount').text()).toBe('message.free')
        expect(w.find('.store-card-today').text()).toBe('message.store_free_today')
        expect(w.find('.store-card-tags').exists()).toBe(false)
    })
})
