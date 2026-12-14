const mockReplace = jest.fn()
jest.mock('vue-router', () => ({
    useRoute: () => ({ params: { id: 5 }, query: {} }),
    useRouter: () => ({ replace: mockReplace }),
    onBeforeRouteLeave: jest.fn(),
}))
import { mount, flushPromises } from '@vue/test-utils'
import ProductPricing from '@/pages/admin/products/pricing/ProductPricing'
import ActionButton from '@/components/Reusable/ActionButton.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import Switch from '@/components/Reusable/FormField/Switch.vue'

const pricing = {
    product: { id: 5, name: 'Desk', group_id: null },
    currencies: ['USD'],
    periods: [{ id: 10, name: '1 Month', days: 30 }],
    terms: [{ id: 31, name: '1 Month', period_id: 10, days: 30, is_trial: false, status: true, in_use: true, live_licenses: 0, price_description: '',
              prices: { USD: { add_price: '10', renew_price: '10', offer_price: null } }, dates: [] }],
    features: [{ id: 3, code: 'sla', label: 'SLA', type: 'boolean', mode: 'included', value: '1', is_active: true, sellable: true, prices: [[]] }],
    date_features: [], mixed: false, warnings: [],
}

async function page(data = pricing) {
    globalThis.mockHttp.onGet('/dependency/currencies').reply(200, { data: { currencies: [{ id: 'USD', name: 'USD' }, { id: 'EUR', name: 'EUR' }] } })
    globalThis.mockHttp.onGet('/pricing/product/5').reply(200, { data })
    const w = mount(ProductPricing, { global: { components: { 'action-button': ActionButton }, stubs: { AppAlert: true, loader: true, DeleteModal: true, FeaturePicker: true, ToolTip: true,
        AppModal: { props: ['showModal'], template: '<div v-if="showModal" class="modal-stub"><slot name="title"/><slot name="fields"/><slot name="controls"/></div>' } },
        directives: { tooltip: {} } } })
    await flushPromises()
    return w
}

describe('ProductPricing', () => {
    afterEach(() => { globalThis.mockHttp.reset(); mockReplace.mockClear() })

    const select = (w, name) => w.findAllComponents(DynamicSelect).find(c => c.props('name') === name)

    // A product with an add-on, a limit, a date feature, a one-time option and the "14 days" term
    const full = () => ({
        ...pricing,
        currencies: ['USD', 'EUR'],
        periods: [{ id: 15, name: '14 days', days: 14 }, { id: 10, name: '1 Month', days: 30 }, { id: 1, name: '1 Year', days: 366 }, { id: 14, name: 'One Time', days: 365 }],
        terms: [
            { ...pricing.terms[0], in_use: false, live_licenses: 4, prices: { USD: { add_price: '10', renew_price: '10', offer_price: null }, EUR: { add_price: '9', renew_price: '9', offer_price: null } } },
            { id: 32, name: 'One Time', period_id: 14, days: 365, is_trial: false, status: true, in_use: true, live_licenses: 2, price_description: '',
              prices: { USD: { add_price: '120', renew_price: '120', offer_price: null } }, dates: [] },
        ],
        features: [
            { id: 1, code: 'agents', label: 'Agents', type: 'number', mode: 'included', value: '5', is_active: true, sellable: true, prices: [[], []], terms: [{ mode: 'included', value: '5' }, { mode: 'included', value: null }] },
            { id: 4, code: 'chat', label: 'Chat', type: 'boolean', mode: 'optional', value: null, is_active: true, sellable: true, prices: [{ USD: { unit_price: '5' } }, []], terms: [{ mode: 'optional', value: null }, { mode: 'none', value: null }] },
        ],
        date_features: [{ id: 115, code: 'updates', label: 'Updates' }],
    })

    // Flips one of the page's switches (the shared Switch component)
    const flip = async (w, name, on) => {
        w.findAllComponents(Switch).find(c => c.props('name') === name).props('onChange')(on)
        await w.vm.$nextTick()
    }
    const button = (w, text) => w.findAll('button').find(b => b.text().includes(text))

    it('a currency is a column: added from its menu; taking one out with prices asks first, and the last one stays', async () => {
        const w = await page()
        const removeEUR = () => w.findAll('[aria-label="message.pricing_remove_currency"]').at(-1) ?? { exists: () => false }
        expect(removeEUR().exists()).toBe(false) // the last one stays
        await button(w, 'message.pricing_currency').trigger('click')
        await w.find('input[name="pick_EUR"]').setValue(true) // from its pop-up, several at once
        await button(w, 'message.pricing_add_currencies_count').trigger('click')
        expect(w.vm.p.currencies.value).toEqual(['USD', 'EUR'])
        expect(w.find('input[name="option_price_p10_EUR"]').exists()).toBe(true)
        expect(w.find('.pp-warnbar').text()).toContain('message.pricing_price_required') // EUR has no price yet
        expect(button(w, 'message.pricing_currency')).toBeUndefined() // nothing left to add
        await removeEUR().trigger('click')
        expect(w.vm.p.currencies.value).toEqual(['USD']) // nothing typed: gone at once

        w.vm.p.addCurrency('EUR')
        w.vm.p.priceOf(w.vm.p.terms.value[0], 'EUR').add_price = '9'
        await w.vm.$nextTick()
        await removeEUR().trigger('click')
        expect(w.find('.modal-stub').exists()).toBe(true)
        await w.find('.modal-stub button').trigger('click')
        expect(w.vm.p.currencies.value).toEqual(['USD'])
    })

    it('Fill on a currency fills its empty prices from the main one at the rate typed', async () => {
        const w = await page(full())
        await w.find('[aria-label="message.pricing_fill_title"]').trigger('click')
        await w.find('#fill_rate').setValue('0.5')
        await w.find('.pp-fill').trigger('submit')
        expect(w.vm.p.priceOf(w.vm.p.terms.value[1], 'EUR').add_price).toBe('60') // was empty
        expect(w.vm.p.priceOf(w.vm.p.terms.value[0], 'EUR').add_price).toBe('9')  // typed: kept
        expect(w.vm.p.features.value[1].prices[w.vm.p.terms.value[0].key].EUR.unit_price).toBe('3') // the add-on too
        expect(w.find('.pp-toast').text()).toContain('message.pricing_filled')
    })

    it('save with a price missing marks the box and says how many to fix', async () => {
        const w = await page()
        w.vm.p.addCurrency('EUR')
        await w.vm.$nextTick()
        await w.vm.save()
        await flushPromises()
        expect(w.find('#price-p10-EUR').classes()).toContain('is-invalid')
        expect(w.find('.pp-savebar').text()).toContain('message.pricing_blocking')
    })

    it('offer and renewal open from a switch; a cycle that orders use goes off sale and can be restored', async () => {
        const w = await page()
        expect(w.find('input[name="option_renew_p10_USD"]').exists()).toBe(false) // hidden until asked for
        await flip(w, 'show_extra', true)
        const renew = w.find('input[name="option_renew_p10_USD"]')
        expect(renew.element.value).toBe('') // renews at the price
        await w.find('input[name="option_price_p10_USD"]').setValue('12')
        expect(w.vm.p.payload().terms[0].prices.USD).toMatchObject({ add_price: '12', renew_price: null })
        await renew.setValue('15')
        await w.find('input[name="option_note_p10"]').setValue('Billed monthly')
        expect(w.vm.p.payload().terms[0]).toMatchObject({ price_description: 'Billed monthly', prices: { USD: { add_price: '12', renew_price: '15' } } })

        await w.find('[aria-label="message.pricing_take_off_sale: 1 Month"]').trigger('click')
        expect(w.vm.p.terms.value[0].status).toBe(false)
        expect(w.find('input[name="option_price_p10_USD"]').exists()).toBe(false)
        await button(w, 'message.pricing_restore').trigger('click')
        expect(w.vm.p.terms.value[0].status).toBe(true)
    })

    it('one time never renews, "14 days" is not offered, and a removed cycle comes back with Undo', async () => {
        const w = await page(full())
        await flip(w, 'show_extra', true)
        expect(w.text()).toContain('message.pricing_no_renew')
        expect(w.vm.$.setupState.addableOptions.map(o => o.name)).toEqual(['1 Year'])

        w.vm.$.setupState.removeOption(w.vm.p.optionRows.value.find(r => r.key === 'p10'))
        await w.vm.$nextTick()
        expect(w.find('input[name="option_price_p10_USD"]').exists()).toBe(false)
        await w.find('[aria-live="polite"] button').trigger('click')
        expect(w.find('input[name="option_price_p10_USD"]').element.value).toBe('10')
    })

    it('the matrix sets each feature per cycle, and a removed feature comes back with Undo', async () => {
        const w = await page(full())
        // Each cell's choice is the app's DynamicSelect
        const choices = name => select(w, name).props('elements').map(o => o.id)
        expect(select(w, 'mode_4_p14').props('value').id).toBe('none')
        expect(choices('mode_4_p14')).toEqual(['included', 'optional', 'none'])
        select(w, 'mode_4_p14').props('onChange')({ id: 'included' })
        await w.vm.$nextTick()
        expect(w.vm.p.payload().features.find(f => f.id === 4).terms[1]).toEqual({ mode: 'included', value: '1' })
        expect(choices('mode_1_p14')).toEqual(['included', 'none']) // agents: never an add-on
        expect(w.find('input[name="amount_1_p14"]').element.value).toBe('') // agents unlimited on One Time: empty
        expect(w.find('input[name="price_1_p14_USD"]').exists()).toBe(false)     // so no extra units to sell
        expect(w.find('input[name="amount_1_p10"]').element.value).toBe('5')
        expect(w.find('input[name="price_1_p10_EUR"]').exists()).toBe(true)  // a limit: an extra unit's price per currency
        // An add-on's price is typed in its own cell, a box per currency
        expect(w.find('input[name="price_4_p10_USD"]').element.value).toBe('5')
        expect(w.find('input[name="price_4_p10_EUR"]').classes()).toContain('pp-warn') // not priced yet
        expect(w.find('.pp-warnbar').text()).toContain('message.pricing_addon_price_required')

        // Emptying a limit makes it unlimited
        await w.find('input[name="amount_1_p10"]').setValue('')
        expect(w.vm.p.payload().features.find(f => f.id === 1).terms[0]).toEqual({ mode: 'included', value: null })

        await w.find('[aria-label="message.plan_feature_remove: Chat"]').trigger('click')
        expect(w.vm.p.payload().features.find(f => f.id === 4).mode).toBe('none')
        await w.find('[aria-live="polite"] button').trigger('click')
        expect(w.vm.p.payload().features.find(f => f.id === 4).mode).toBe('included')
    })

    it('the preview shows what each cycle includes and sells', async () => {
        const w = await page(full())
        expect(w.text()).toContain('message.pricing_store_preview')
        expect(w.text()).toContain('USD 5') // Chat, the 1 Month add-on
        expect(w.text()).toContain('+ Chat')
    })

    it('the free trial is switched on in the prices footer and gets its own feature column', async () => {
        const w = await page(full())
        expect(w.find('input[name="trial_days"]').exists()).toBe(false)
        await flip(w, 'trial_on', true)
        expect(w.find('input[name="trial_days"]').element.value).toBe('14')
        // The trial sets each feature itself: no add-on there, a limit of its own
        expect(select(w, 'mode_4_trial').props('elements').map(o => o.id)).toEqual(['included', 'none'])
        await w.find('input[name="amount_1_trial"]').setValue('2')
        expect(w.vm.p.payload().features.find(f => f.id === 1).terms[2]).toEqual({ mode: 'included', value: '2' })
        await flip(w, 'trial_on', false)
        expect(w.vm.p.trial.value).toBeNull() // never saved: dropped
        expect(w.find('input[name="trial_days"]').exists()).toBe(false)
    })

    it('the trial copies one option\'s features once, an add-on there off on it, and Undo puts back what it had', async () => {
        const w = await page(full())
        await flip(w, 'trial_on', true)
        const trialOf = id => w.vm.p.payload().features.find(f => f.id === id).terms[2]
        await w.find('input[name="amount_1_trial"]').setValue('2')

        await button(w, 'message.pricing_trial_copy').trigger('click')
        await w.find('input[name="copy_from"][value="p10"]').setValue(true) // 1 Month, in its pop-up
        await button(w, 'message.pricing_trial_copy_button').trigger('click')
        expect(trialOf(1)).toEqual({ mode: 'included', value: '5' }) // 1 Month's agents
        expect(trialOf(4)).toEqual({ mode: 'none', value: null })    // chat is an add-on there: off on the trial
        expect(w.find('.pp-toast').text()).toContain('message.pricing_trial_copied')

        await w.find('[aria-live="polite"] button').trigger('click')
        expect(trialOf(1)).toEqual({ mode: 'included', value: '2' })
    })

    it('billing options and features are added from a pop-up, several at once', async () => {
        const data = full()
        const off = (id, label) => ({ id, code: label.toLowerCase(), label, type: 'boolean', mode: 'none', value: null, is_active: true, sellable: true,
            prices: [[], []], terms: [{ mode: 'none', value: null }, { mode: 'none', value: null }] })
        data.features.push(off(6, 'Kb'), off(7, 'Sso'))
        const w = await page(data)

        await button(w, 'message.pricing_feature').trigger('click')
        await w.find('input[name="pick_6"]').setValue(true)
        expect(w.find('.modal-stub').text()).toContain('message.pricing_how_title') // how customers get them, said first
        expect(w.find('.modal-stub').text()).toContain('message.plan_selected')
        await button(w, 'message.pricing_add_features_count').trigger('click') // "Included in the price" to start
        expect(w.find('.modal-stub').exists()).toBe(false)
        const modeOf = id => w.vm.p.payload().features.find(f => f.id === id).mode
        expect(modeOf(6)).toBe('included')

        // As a paid add-on: sold on the options, not on the trial
        await button(w, 'message.pricing_feature').trigger('click')
        await w.find('input[name="pick_how"][value="addon"]').setValue(true)
        await w.find('input[name="pick_7"]').setValue(true)
        await button(w, 'message.pricing_add_features_count').trigger('click')
        expect(modeOf(7)).toBe('optional')

        await button(w, 'message.pricing_billing_option').trigger('click')
        await w.find('input[name="pick_p1"]').setValue(true)
        await button(w, 'message.pricing_add_options_count').trigger('click')
        expect(w.vm.p.pricedRows.value.map(r => r.label)).toContain('1 Year')
    })

    it('every problem is listed at once; a wrong value is marked at once, an empty box once a save was tried', async () => {
        const w = await page()
        w.vm.p.addCurrency('EUR')
        w.vm.p.priceOf(w.vm.p.terms.value[0], 'USD').offer_price = '150'
        await w.vm.$nextTick()
        // The offer opens its boxes by itself, marked; the missing EUR price is listed, its box not red yet
        expect(w.find('#offer-p10-USD').classes()).toContain('is-invalid')
        expect(w.find('.pp-warnbar').text()).toContain('message.pricing_offer_range')
        expect(w.find('.pp-warnbar').text()).toContain('message.pricing_price_required')
        expect(w.find('#price-p10-EUR').classes()).not.toContain('is-invalid')

        await w.vm.save()
        await flushPromises()
        expect(globalThis.mockHttp.history.put.length).toBe(0) // nothing sent
        expect(w.find('.pp-warnbar').classes()).toContain('alert-danger')
        expect(w.find('#price-p10-EUR').classes()).toContain('is-invalid')
    })

    it('what the server refuses shows on its box and in the list, and goes once edited', async () => {
        const w = await page()
        globalThis.mockHttp.onPut('/pricing/product/5').reply(412, { success: false, message: { 'terms.0.price_description': 'Too long' } })
        await w.vm.save()
        await flushPromises()
        expect(w.find('.pp-warnbar').text()).toContain('Too long')
        expect(w.find('.pp-warnbar').classes()).toContain('alert-danger')
        expect(w.find('input[name="option_note_p10"]').classes()).toContain('is-invalid')

        await w.find('input[name="option_note_p10"]').setValue('Billed monthly')
        expect(w.find('.pp-warnbar').exists()).toBe(false)
    })

    it('discard asks first', async () => {
        const w = await page()
        w.vm.p.terms.value[0].price_description = 'changed'
        await w.vm.$nextTick()
        const discard = w.findAll('button').find(b => b.text().includes('message.pricing_discard'))
        await discard.trigger('click')
        expect(w.vm.p.dirty.value).toBe(true)
        await w.find('.modal-stub button').trigger('click')
        expect(w.vm.p.dirty.value).toBe(false)
    })
})
