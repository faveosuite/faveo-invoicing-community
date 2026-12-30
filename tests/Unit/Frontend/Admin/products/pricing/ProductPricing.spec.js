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
    periods: [{ id: 10, name: '1 Month', days: 30, kind: 'recurring' }],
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
        periods: [{ id: 15, name: '14 days', days: 14, kind: 'trial' }, { id: 10, name: '1 Month', days: 30, kind: 'recurring' }, { id: 1, name: '1 Year', days: 366, kind: 'recurring' }, { id: 14, name: 'One Time', days: 365, kind: 'one_time' }],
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

    const tab = (w, i) => w.findAll('.nav-tabs button')[i].trigger('click') // Pricing, Features & limits, Add-ons, Free trial
    const view = (w, i) => w.findAll('.pp-toolbar .pp-segment button')[i].trigger('click') // base prices, offers, renewals
    const manage = (w, what) => w.find(`.pp-prices [aria-label="message.pricing_manage: ${what}"]`).trigger('click')
    // Picks from the pop-up's searchable list, then adds
    const addNew = async (w, id) => {
        const list = select(w, 'pick_new')
        list.props('onChange')(list.props('elements').filter(o => o.id === id))
        await w.vm.$nextTick()
        await inModal(w, 'message.add').trigger('click')
    }
    const inModal = (w, text) => w.findAll('.modal-stub button').find(b => b.text().includes(text))

    // Flips one of the page's switches (the shared Switch component)
    const flip = async (w, name, on) => {
        w.findAllComponents(Switch).find(c => c.props('name') === name).props('onChange')(on)
        await w.vm.$nextTick()
    }
    const button = (w, text) => w.findAll('button').find(b => b.text().includes(text))

    it('a currency is a column: added from its pop-up; taking one out with prices asks first, and the last one stays', async () => {
        const w = await page()
        await manage(w, 'USD')
        expect(inModal(w, 'message.remove')).toBeUndefined() // the last one stays
        await button(w, 'message.pricing_currencies').trigger('click')
        await addNew(w, 'EUR')
        expect(w.vm.p.currencies.value).toEqual(['USD', 'EUR'])
        expect(w.find('input[name="option_price_p10_EUR"]').exists()).toBe(true)
        expect(w.find('.pp-savebar').text()).toContain('message.pricing_blocking') // EUR has no price yet
        await manage(w, 'EUR')
        await inModal(w, 'message.remove').trigger('click')
        expect(w.vm.p.currencies.value).toEqual(['USD']) // nothing typed: gone at once

        w.vm.p.addCurrency('EUR')
        w.vm.p.priceOf(w.vm.p.terms.value[0], 'EUR').add_price = '9'
        await w.vm.$nextTick()
        await manage(w, 'EUR')
        await inModal(w, 'message.remove').trigger('click')
        expect(w.findAll('.modal-stub').length).toBe(1) // the question takes its place
        await w.find('.modal-stub button').trigger('click')
        expect(w.vm.p.currencies.value).toEqual(['USD'])
    })

    it('a currency\'s empty prices are filled from the main one at the rate typed', async () => {
        const w = await page(full())
        await manage(w, 'EUR')
        await w.find('#fill_rate').setValue('0.5')
        await w.find('.pp-fill').trigger('submit')
        expect(w.vm.p.priceOf(w.vm.p.terms.value[1], 'EUR').add_price).toBe('60') // was empty
        expect(w.vm.p.priceOf(w.vm.p.terms.value[0], 'EUR').add_price).toBe('9')  // typed: kept
        expect(w.vm.p.features.value[1].prices[w.vm.p.terms.value[0].key].EUR.unit_price).toBe('3') // the add-on too
        expect(w.find('.pp-toast').text()).toContain('message.pricing_filled')
    })

    it('offers and renewals are views of the table; an option orders use goes off sale and can be restored', async () => {
        const w = await page()
        await view(w, 2)
        const renew = () => w.find('input[name="option_renew_p10_USD"]')
        expect(renew().element.value).toBe('') // renews at the price
        await view(w, 0)
        await w.find('input[name="option_price_p10_USD"]').setValue('12')
        expect(w.find('.pp-money').classes()).toContain('pp-changed')
        expect(w.vm.p.payload().terms[0].prices.USD).toMatchObject({ add_price: '12', renew_price: null })
        await view(w, 2)
        await renew().setValue('15')
        await manage(w, '1 Month')
        await w.find('textarea[name="option_note_p10"]').setValue('Billed monthly')
        expect(w.vm.p.payload().terms[0]).toMatchObject({ price_description: 'Billed monthly', prices: { USD: { add_price: '12', renew_price: '15' } } })

        await inModal(w, 'message.pricing_take_off_sale').trigger('click')
        expect(w.vm.p.terms.value[0].status).toBe(false)
        expect(w.find('.pp-inactive').text()).toContain('1 Month')
        await button(w, 'message.pricing_restore').trigger('click')
        expect(w.vm.p.terms.value[0].status).toBe(true)
    })

    it('a renamed one-time period is still one-time: no renewal price asked', async () => {
        const data = full()
        data.periods = data.periods.map(x => (x.kind === 'one_time' ? { ...x, name: 'Lifetime' } : x))
        const w = await page(data)
        await view(w, 2)
        expect(w.text()).toContain('message.pricing_no_renew')
    })

    it('one time never renews, "14 days" is not offered, and a removed option comes back with Discard', async () => {
        const w = await page(full())
        await view(w, 2)
        expect(w.text()).toContain('message.pricing_no_renew')
        await view(w, 0)
        await button(w, 'message.pricing_billing_options').trigger('click')
        expect(w.findAll('.modal-stub .pp-item').map(x => x.find('b').text())).toEqual(['1 Month', 'One Time'])
        expect(select(w, 'pick_new').props('elements').map(o => o.name)).toEqual(['1 Year'])
        await addNew(w, 'p1')
        expect(w.vm.p.pricedRows.value.map(r => r.label)).toContain('1 Year')

        await manage(w, '1 Month') // no order uses it: removed, not taken off sale
        await inModal(w, 'message.remove').trigger('click')
        expect(w.find('#price-p10-USD').exists()).toBe(false)
        expect(w.find('.pp-toast').exists()).toBe(false) // no note: it's plain to see
        w.vm.p.discard()
        await w.vm.$nextTick()
        expect(w.find('#price-p10-USD').element.value).toBe('10')
    })

    it('features are set per option and priced in the add-ons tab; a removed one comes back with Undo', async () => {
        const w = await page(full())
        await tab(w, 1)
        const choices = name => select(w, name).props('elements').map(o => o.id)
        expect(select(w, 'mode_4_p14').props('value').id).toBe('none')
        expect(choices('mode_4_p14')).toEqual(['included', 'optional', 'none'])
        select(w, 'mode_4_p14').props('onChange')({ id: 'included' })
        await w.vm.$nextTick()
        expect(w.vm.p.payload().features.find(f => f.id === 4).terms[1]).toEqual({ mode: 'included', value: '1' })
        expect(choices('mode_1_p14')).toEqual(['included', 'none']) // agents: never an add-on
        expect(w.find('input[name="amount_1_p14"]').element.value).toBe('') // agents unlimited on One Time: empty

        await tab(w, 2)
        expect(w.find('input[name="price_1_p14_USD"]').exists()).toBe(false) // unlimited: no extra units to sell
        expect(w.find('input[name="price_1_p10_EUR"]').exists()).toBe(true)  // a limit: an extra unit's price per currency
        expect(w.find('input[name="price_4_p10_USD"]').element.value).toBe('5')
        expect(w.findAll('.pp-addon b').map(x => x.text())).toEqual(['Agents', 'Chat']) // a group for each, with the options that sell it
        await w.find('input[name="price_1_p10_USD"]').setValue('3')
        expect(w.vm.p.payload().features.find(f => f.id === 1).prices[0].USD.unit_price).toBe('3')

        // Emptying a limit makes it unlimited
        await tab(w, 1)
        await w.find('input[name="amount_1_p10"]').setValue('')
        expect(w.vm.p.payload().features.find(f => f.id === 1).terms[0]).toEqual({ mode: 'included', value: null })

        await w.find('[aria-label="message.plan_feature_remove: Chat"]').trigger('click')
        expect(w.vm.p.payload().features.find(f => f.id === 4).mode).toBe('none')
        await w.find('.pp-toast button').trigger('click')
        expect(w.vm.p.payload().features.find(f => f.id === 4).mode).toBe('included')
    })

    it('a feature with set choices lists them in place of "Included"', async () => {
        const data = full()
        data.features.push({ id: 8, code: 'level', label: 'Level', type: 'select', options: ['Basic', 'Priority'], mode: 'included', value: 'Basic', is_active: true, sellable: false,
            prices: [[], []], terms: [{ mode: 'included', value: 'Basic' }, { mode: 'none', value: null }] })
        const w = await page(data)
        await tab(w, 1)
        expect(select(w, 'mode_8_p10').props('value').name).toBe('Basic')
        select(w, 'mode_8_p14').props('onChange')(select(w, 'mode_8_p14').props('elements')[1])
        expect(w.vm.p.payload().features.find(f => f.id === 8).terms[1]).toEqual({ mode: 'included', value: 'Priority' })
    })

    it('the customer preview shows what each option includes and sells', async () => {
        const w = await page(full())
        await button(w, 'message.pricing_customer_preview').trigger('click')
        expect(w.find('.modal-stub').text()).toContain('USD 5') // Chat, the 1 Month add-on
        expect(w.find('.modal-stub').text()).toContain('+ Chat')
    })

    it('the free trial is switched on in its tab and sets each feature itself', async () => {
        const w = await page(full())
        await tab(w, 3)
        expect(w.find('input[name="trial_days"]').exists()).toBe(false)
        await flip(w, 'trial_on', true)
        expect(w.find('input[name="trial_days"]').element.value).toBe('14')
        expect(select(w, 'mode_4_trial').props('elements').map(o => o.id)).toEqual(['included', 'none']) // no add-on there
        expect(select(w, 'mode_4_p10')).toBeUndefined() // the trial's column alone
        await w.find('input[name="amount_1_trial"]').setValue('2')
        expect(w.vm.p.payload().features.find(f => f.id === 1).terms[2]).toEqual({ mode: 'included', value: '2' })
        await flip(w, 'trial_on', false)
        expect(w.vm.p.trial.value).toBeNull() // never saved: dropped
    })

    it('the trial copies one option\'s features once, an add-on there off on it, and Undo puts back what it had', async () => {
        const w = await page(full())
        await tab(w, 3)
        await flip(w, 'trial_on', true)
        const trialOf = id => w.vm.p.payload().features.find(f => f.id === id).terms[2]
        await w.find('input[name="amount_1_trial"]').setValue('2')

        await button(w, 'message.pricing_trial_copy').trigger('click')
        await w.find('input[name="copy_from"][value="p10"]').setValue(true) // 1 Month, in its pop-up
        await button(w, 'message.pricing_trial_copy_button').trigger('click')
        expect(trialOf(1)).toEqual({ mode: 'included', value: '5' }) // 1 Month's agents
        expect(trialOf(4)).toEqual({ mode: 'none', value: null })    // chat is an add-on there: off on the trial

        await w.find('.pp-toast button').trigger('click')
        expect(trialOf(1)).toEqual({ mode: 'included', value: '2' })
    })

    it('features are added from a pop-up, several at once, included or as add-ons', async () => {
        const data = full()
        const off = (id, label) => ({ id, code: label.toLowerCase(), label, type: 'boolean', mode: 'none', value: null, is_active: true, sellable: true,
            prices: [[], []], terms: [{ mode: 'none', value: null }, { mode: 'none', value: null }] })
        data.features.push(off(6, 'Kb'), off(7, 'Sso'))
        const w = await page(data)
        await tab(w, 1)
        const feature = () => w.find('.pp-section').findAll('button').find(b => b.text() === 'message.pricing_feature').trigger('click')
        const modeOf = id => w.vm.p.payload().features.find(f => f.id === id).mode

        await feature()
        await w.find('input[name="pick_6"]').setValue(true)
        await button(w, 'message.pricing_add_features_count').trigger('click') // "Included in the price" to start
        expect(w.find('.modal-stub').exists()).toBe(false)
        expect(modeOf(6)).toBe('included')

        await feature()
        await w.find('input[name="pick_how"][value="addon"]').setValue(true)
        await w.find('input[name="pick_7"]').setValue(true)
        await button(w, 'message.pricing_add_features_count').trigger('click')
        expect(modeOf(7)).toBe('optional')
    })

    it('a refused save lists every problem, sends nothing, and each one opens its box', async () => {
        const w = await page(full())
        w.vm.p.priceOf(w.vm.p.terms.value[0], 'USD').offer_price = '150'
        await w.vm.$nextTick()
        expect(w.find('#price-p14-EUR').classes()).not.toContain('is-invalid') // left empty: not marked before a save

        await w.vm.save()
        await flushPromises()
        expect(globalThis.mockHttp.history.put.length).toBe(0)
        expect(w.find('#price-p14-EUR').classes()).toContain('is-invalid')
        const problem = text => w.findAll('.pp-fixes button').find(b => b.text().includes(text))
        expect(problem('message.pricing_price_required')).toBeDefined()

        await problem('message.pricing_offer_range').trigger('click')
        await flushPromises()
        expect(w.find('.modal-stub').exists()).toBe(false)
        expect(w.find('#offer-p10-USD').classes()).toContain('is-invalid') // its view opened

        await w.vm.save()
        await problem('message.pricing_addon_price_required').trigger('click')
        await flushPromises()
        expect(w.find('#addon-4-p10-EUR').classes()).toContain('is-invalid') // its tab opened
    })

    it('what the server refuses is listed and opens its box, and goes once edited', async () => {
        const w = await page()
        globalThis.mockHttp.onPut('/pricing/product/5').reply(412, { success: false, message: { 'terms.0.price_description': 'Too long' } })
        await w.vm.save()
        await flushPromises()
        await w.findAll('.pp-fixes button').find(b => b.text() === 'Too long').trigger('click')
        await flushPromises()
        const note = w.find('textarea[name="option_note_p10"]')
        expect(note.classes()).toContain('is-invalid')
        await note.setValue('Billed monthly')
        expect(w.find('.pp-savebar').text()).not.toContain('message.pricing_blocking')
    })

    it('an untouched page says nothing is wrong; what is left to fix shows once something is edited', async () => {
        const w = await page({ ...pricing, terms: [], features: [] })
        const bar = () => w.find('.pp-savebar').text()
        expect(bar()).toContain('message.pricing_all_saved')
        expect(bar()).not.toContain('message.pricing_review')
        expect(w.find('.pp-count').exists()).toBe(false)
        expect(button(w, 'message.pricing_apply_short')).toBeUndefined() // no live orders to apply to
        await tab(w, 3)
        await flip(w, 'trial_on', true)
        expect(bar()).toContain('message.pricing_blocking')
        expect(w.find('.pp-count').text()).toBe('1')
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
