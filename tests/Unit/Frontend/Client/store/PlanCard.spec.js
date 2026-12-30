jest.mock('vue-router', () => ({ useRouter: () => ({ push: jest.fn() }) }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import PlanCard from '@/pages/client/store/components/PlanCard.vue'

// The theme's select is a global; a stub with the props the card passes
const DynamicSelect = { name: 'dynamic-select', props: ['elements', 'value', 'onChange'], template: '<div />' } // the cloud modal's data-center select

const month = { id: 1, term: '1 Month', price: '10.00', original: null, offer_pct: 0, renew: '10.00', per_month: null, original_per_month: null, one_time: false, free: false, interval_months: 1 }
const year  = { id: 2, term: '1 Year', price: '96.00', original: '120.00', offer_pct: 20, renew: '110.00', per_month: '8.00', original_per_month: '10.00', one_time: false, free: false, interval_months: 12 }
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

    it('the cart billing cycle comes from what the plan is, not its name', () => {
        const cycle = card('1 Year').vm.$.setupState.resolveCycle
        expect([cycle({ term: 'Jahr', interval_months: 12 }), cycle({ term: '1 Month', interval_months: 1 }), cycle({ term: 'Lifetime', one_time: true })])
            .toEqual(['yearly', 'monthly', 'onetime'])
    })

    it('shows the admin\'s note under a paid price, and none without one', () => {
        expect(card('1 Year', { plans: [month, { ...year, note: 'Billed yearly' }] }).find('.store-card-note').text()).toBe('Billed yearly')
        expect(card('1 Month').find('.store-card-note').exists()).toBe(false)
    })

    it('with a page term, follows it and offers no choice of its own', () => {
        const w = card('1 Month')
        expect(w.find('.store-card-period').exists()).toBe(false)
        expect(w.find('.store-card-amount').text()).toBe('$10.00')
    })

    it('with no page term, starts on its cheapest paid plan and lets the customer pick another', async () => {
        const w = card(null)
        expect(w.find('.store-card-amount').text()).toBe('$10.00')
        const pills = w.findAll('.store-card-period button')
        expect(pills.map(b => b.text())).toEqual(['1 Month', '1 Year'])
        expect(pills[0].attributes('aria-pressed')).toBe('true')

        await pills[1].trigger('click')
        expect(w.find('.store-card-amount').text()).toBe('$8.00')
        expect(w.find('.store-card-today').text()).toContain('message.store_pay_today')
    })

    it('offers a free plan in its own choice too, next to the paid one', () => {
        const free = { ...month, id: 3, term: 'One Time', price: null, free: true, one_time: true }
        const w = card(null, { plans: [month, free], fallback_plan_id: 3 })
        expect(w.findAll('.store-card-period button').map(b => b.text())).toEqual(['1 Month', 'One Time'])
        expect(w.find('.store-card-amount').text()).toBe('message.free')
    })

    it('switches to a select when the periods would not fit on one line of pills', async () => {
        const plans = ['1 Month', '3 Months', '6 Months', '1 Year'].map((term, i) => ({ ...month, id: 10 + i, term, price: `${i + 1}0.00` }))
        const w = card(null, { plans, fallback_plan_id: 10 })
        expect(w.find('.store-card-period button').exists()).toBe(false)
        await w.find('select.store-card-period').setValue(13)
        expect(w.find('.store-card-amount').text()).toBe('$40.00')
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

    it('offers the product\'s free trial in the shared trial window, this product chosen', async () => {
        const { useOffers } = await import('@/themes/client/composables/useNavigation.js')
        const w = card('1 Month', { trial_days: 14, trial_used: false })
        await w.find('.store-card-trial').trigger('click')
        expect(useOffers().showTrial.value).toBe(true)
        expect(useOffers().trialProductId.value).toBe(9)
    })

    it('makes the popular plan the dark card with the one solid order button', () => {
        const popular = card('1 Month', { highlighted: true })
        expect(popular.find('.store-card-tags').text()).toContain('message.store_most_popular')
        expect(popular.find('article').classes()).toContain('bg-ink-1')
        expect(popular.find('article button').classes()).toContain('client-btn')
        expect(card('1 Month').find('article button').classes()).toContain('client-btn-outline')
    })

    it('has no trial button without a trial, or once it is used', () => {
        expect(card('1 Month').find('.store-card-trial').exists()).toBe(false)
        const used = card('1 Month', { trial_days: 14, trial_used: true })
        expect(used.find('.store-card-trial').exists()).toBe(false)
        expect(used.text()).toContain('message.store_trial_used')
    })

    it('has no order button when only a free trial is on sale', () => {
        const w = card(null, { plans: [], fallback_plan_id: null, trial_days: 14, trial_used: false })
        expect(w.findAll('article button').map(b => b.classes())).toEqual([expect.arrayContaining(['store-card-trial'])])
    })

    it('two plans of the same period are told apart, with a page term too', async () => {
        const plans = [month, { ...year, note: 'Basic' }, { ...year, id: 3, price: '150.00', per_month: '12.50' }]
        const w = card('1 Year', { plans })
        const pills = w.findAll('.store-card-period button')
        expect(pills.map(b => b.text())).toEqual(['1 Year · $96.00', '1 Year · $150.00'])
        expect(pills[0].attributes('aria-pressed')).toBe('true')
        await pills[1].trigger('click')
        expect(w.find('.store-card-amount').text()).toBe('$12.50')

        const same = card(null, { plans: [{ ...year, note: 'Basic' }, { ...year, id: 3, note: 'Plus' }], fallback_plan_id: 2 })
        expect(same.findAll('.store-card-period button').map(b => b.text())).toEqual(['1 Year · $96.00 · Basic', '1 Year · $96.00 · Plus'])
    })
})
