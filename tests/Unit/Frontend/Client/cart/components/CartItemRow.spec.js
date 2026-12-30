jest.mock('@/helpers/extraLogics', () => ({ lang: (key) => key, getIdFromUrl: jest.fn(() => 0) }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import CartItemRow from '@/pages/client/cart/components/CartItemRow.vue'

// The theme's period picker, reduced to its props
const DynamicSelect = { name: 'DynamicSelect', props: ['elements', 'value', 'onChange', 'name', 'label', 'clearable', 'searchable'], template: '<div />' }
const MatIcon = { props: ['icon'], template: '<i :class="icon" />' }

const baseItem = {
    id: 1,
    name: 'Product A',
    image: null,
    unit_price: '99.00',
    plan_price: '99.00',
    plan_total: '99.00',
    line_total: '99.00',
    extras_total: '0.00',
    currency_symbol: '$',
    quantity: 1,
    period: '1 Year',
    can_modify_quantity: true,
    extras: [],
}

const makeWrapper = (overrides = {}) => mount(CartItemRow, {
    props: { item: { ...baseItem, ...overrides } },
    global: { plugins: [createTestingPinia()], stubs: { 'dynamic-select': DynamicSelect, 'mat-icon': MatIcon } },
})


describe('CartItemRow.vue', () => {
    it('shows the product, its period and its price', () => {
        const w = makeWrapper()
        expect(w.find('[data-item-name]').text()).toBe('Product A')
        expect(w.text()).toContain('1 Year')
        expect(w.find('[data-item-price]').text()).toBe('$99.00')
    })

    it('renders a placeholder when there is no image', () => {
        expect(makeWrapper().find('.fa-box').exists()).toBe(true)
        expect(makeWrapper({ image: 'http://example.com/a.png' }).find('img').exists()).toBe(true)
    })

    it('has no agents chip: agents show as an extra line like any other', () => {
        expect(makeWrapper().text()).not.toContain('agent')
    })


    it('says how many when there are several (the card shows the price of one)', () => {
        expect(makeWrapper({ quantity: 2 }).find('[data-item-qty]').text()).toBe('message.cart_qty')
    })

    it('remove button emits "remove" with the item id', async () => {
        const w = makeWrapper()
        await w.find('[data-item-remove]').trigger('click')
        expect(w.emitted('remove')[0][0]).toBe(1)
    })

    it('lets the period be switched and shows the price a month, the saving and the renewal', async () => {
        const plans = [{ id: 7, term: '1 Month', price: '10.00', free: false }, { id: 8, term: '1 Year', price: '96.00', free: false }]
        const offer = { id: 8, term: '1 Year', price: '96.00', per_month: '8.00', original_per_month: '10.00', offer_pct: 10, renew: '110.00' }
        const w = makeWrapper({ plan_id: 8, plans, plan_offer: offer })
        const select = w.findComponent(DynamicSelect)
        expect(select.props('elements').map(o => o.name)).toEqual(['1 Month', '1 Year'])
        expect(select.props('value')).toEqual({ id: 8, name: '1 Year' })
        expect(w.find('[data-item-price]').text()).toBe('$8.00message.store_per_mo')
        expect(w.find('[data-item-was]').text()).toBe('$10.00message.store_per_mo')
        expect(w.find('[data-item-save]').text()).toBe('message.store_save')
        expect(w.text()).toContain('message.store_renews_at')

        select.props('onChange')({ id: 7, name: '1 Month' })
        expect(w.emitted('plan')[0][0]).toEqual({ id: 1, plan_id: 7 })
    })

    it('shows the period as text when there is only one plan', () => {
        const w = makeWrapper({ plans: [{ id: 8, term: '1 Year', price: '100.00' }] })
        expect(w.findComponent(DynamicSelect).exists()).toBe(false)
        expect(w.text()).toContain('1 Year')
    })

    it('shows the plan options in the card only when something can change, and passes changes on', async () => {
        expect(makeWrapper({ can_modify_quantity: false }).find('fieldset').exists()).toBe(false)

        const w = makeWrapper()
        await w.findComponent({ name: 'CartItemOptions' }).vm.$emit('update', { id: 1, quantity: 2 })
        expect(w.emitted('update')[0][0]).toEqual({ id: 1, quantity: 2 })
    })

    it('shows a single term greyed in the picker box, with why it cannot change', () => {
        const w = makeWrapper()
        expect(w.find('[data-item-fixed]').text()).toBe('1 Year')
        expect(w.text()).toContain('message.cart_only_term')
    })
})
