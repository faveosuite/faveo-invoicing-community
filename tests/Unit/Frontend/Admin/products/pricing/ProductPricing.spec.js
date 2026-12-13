const mockReplace = jest.fn()
jest.mock('vue-router', () => ({
    useRoute: () => ({ params: { id: 5 }, query: {} }),
    useRouter: () => ({ replace: mockReplace }),
    onBeforeRouteLeave: jest.fn(),
}))
import { mount, flushPromises } from '@vue/test-utils'
import ProductPricing from '@/pages/admin/products/pricing/ProductPricing'
import ActionButton from '@/components/Reusable/ActionButton.vue'

const pricing = {
    product: { id: 5, name: 'Desk', group_id: null },
    currencies: ['USD'],
    periods: [{ id: 10, name: '1 Month', days: 30 }],
    terms: [{ id: 31, name: '1 Month', period_id: 10, days: 30, is_trial: false, status: true, in_use: true, live_licenses: 0, price_description: '',
              prices: { USD: { add_price: '10', renew_price: '10', offer_price: null } }, dates: [] }],
    features: [{ id: 3, code: 'sla', label: 'SLA', type: 'boolean', mode: 'included', value: '1', is_active: true, sellable: true, prices: [[]] }],
    date_features: [], mixed: false, warnings: [],
}

async function page() {
    globalThis.mockHttp.onGet('/dependency/currencies').reply(200, { data: { currencies: [{ id: 'USD', name: 'USD' }, { id: 'EUR', name: 'EUR' }] } })
    globalThis.mockHttp.onGet('/pricing/product/5').reply(200, { data: pricing })
    const w = mount(ProductPricing, { global: { components: { 'action-button': ActionButton }, stubs: { AppAlert: true, loader: true, DeleteModal: true, FeaturePicker: true, ToolTip: true,
        AppModal: { props: ['showModal'], template: '<div v-if="showModal" class="modal-stub"><slot name="title"/><slot name="fields"/><slot name="controls"/></div>' } },
        directives: { tooltip: {} } } })
    await flushPromises()
    return w
}

describe('ProductPricing', () => {
    afterEach(() => { globalThis.mockHttp.reset(); mockReplace.mockClear() })

    it('asks before dropping a currency with prices, not an empty one', async () => {
        const w = await page()
        w.vm.p.addCurrency('EUR')
        await w.vm.$nextTick()
        await w.find('[aria-label="message.remove EUR"]').trigger('click')
        expect(w.vm.p.currencies.value).toEqual(['USD']) // nothing typed: gone at once

        await w.find('[aria-label="message.remove USD"]').exists() // only one left: no remove button
        w.vm.p.addCurrency('EUR')
        w.vm.p.priceOf(w.vm.p.terms.value[0], 'EUR').add_price = '9'
        await w.vm.$nextTick()
        await w.find('[aria-label="message.remove EUR"]').trigger('click')
        expect(w.find('.modal-stub').exists()).toBe(true)
        expect(w.vm.p.currencies.value).toEqual(['USD', 'EUR'])
        await w.find('.modal-stub button').trigger('click')
        expect(w.vm.p.currencies.value).toEqual(['USD'])
    })

    it('a removed feature can be undone, and the tab goes in the URL', async () => {
        const w = await page()
        await w.findAll('[role="tab"]')[1].trigger('click')
        await flushPromises()
        expect(mockReplace).toHaveBeenCalledWith({ query: { tab: 'features' } })

        await w.find('[aria-label="message.plan_feature_remove: SLA"]').trigger('click')
        expect(w.vm.p.features.value[0].mode).toBe('none')
        await w.find('[aria-live="polite"] button').trigger('click')
        expect(w.vm.p.features.value[0].mode).toBe('included')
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
