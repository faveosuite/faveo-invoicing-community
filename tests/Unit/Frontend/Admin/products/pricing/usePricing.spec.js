import { usePricing } from '@/pages/admin/products/pricing/usePricing'

const pricing = {
    product: { id: 5, name: 'Desk', group_id: 2 },
    currencies: ['USD'],
    periods: [{ id: 10, name: '1 Month', days: 30 }, { id: 1, name: '1 Year', days: 366 }],
    terms: [
        { id: 31, name: '1 Month', period_id: 10, days: 30, is_trial: false, status: true, in_use: true, live_licenses: 4, price_description: '',
          prices: { USD: { add_price: '10', renew_price: '10', offer_price: null } }, dates: { 9: { ends: 'subscription' } } },
        { id: 32, name: 'Free Trial', period_id: null, days: 14, is_trial: true, status: true, in_use: false, live_licenses: 0, price_description: '',
          prices: { USD: { add_price: '0', renew_price: '15', offer_price: null } }, dates: [] },
    ],
    features: [
        { id: 1, code: 'agents', label: 'Agents', type: 'number', mode: 'included', value: '5', trial_value: '3', is_active: true, sellable: true, prices: [{ USD: { unit_price: 2 } }, []] },
        { id: 2, code: 'chat', label: 'Chat', type: 'boolean', mode: 'optional', value: null, is_active: true, sellable: true, prices: [{ USD: { unit_price: 4 } }, []] },
        { id: 3, code: 'sla', label: 'SLA', type: 'boolean', mode: 'none', value: null, is_active: true, sellable: true, prices: [[], []] },
    ],
    date_features: [{ id: 9, code: 'support', label: 'Support' }],
    mixed: false,
    warnings: [],
}

async function loaded() {
    globalThis.mockHttp.onGet('/pricing/product/5').reply(200, { data: pricing })
    const p = usePricing(5)
    await p.load()
    return p
}

describe('usePricing', () => {
    afterEach(() => globalThis.mockHttp.reset())

    it('sends the options, the trial and per-option add-on prices', async () => {
        const p = await loaded()
        const body = p.payload()

        expect(body.terms.map(t => [t.id, t.is_trial, t.period_id, t.days])).toEqual([[31, false, 10, null], [32, true, null, 14]])
        expect(body.terms[1]).toMatchObject({ prices: { USD: { renew_price: '15' } } })
        const chat = body.features.find(f => f.id === 2)
        expect(chat).toMatchObject({ mode: 'optional', value: null })
        expect(chat.prices).toEqual([{ USD: { unit_price: 4 } }, {}]) // the trial sells nothing
        expect(body.features.find(f => f.id === 1)).toMatchObject({ mode: 'included', value: '5', trial_value: '3', prices: [{ USD: { unit_price: 2 } }, {}] })
        expect(p.dirty.value).toBe(false)
    })

    it('on/off features are chips per category, the rest rows', async () => {
        const p = await loaded()
        p.include(p.features.value.find(f => f.id === 3))
        expect(p.valued.value.map(f => f.id)).toEqual([1])
        expect(p.switchGroups.value.flatMap(g => g.items.map(f => f.id))).toEqual([3])
        expect(p.payload().features.find(f => f.id === 3)).toMatchObject({ mode: 'included', value: '1' })
    })

    it('ticking a term adds an option with the first one\'s dates; unticking keeps used ones off sale', async () => {
        const p = await loaded()
        const yearly = p.optionRows.value.find(r => r.periodId === 1)
        expect(yearly).toMatchObject({ label: '1 Year', on: false, term: null })
        p.setOption(yearly, true)

        expect(p.dirty.value).toBe(true)
        expect(p.payload().terms.find(t => t.period_id === 1)).toMatchObject({ id: null, status: true, dates: { 9: { ends: 'subscription' } } })
        expect(p.pricedRows.value.map(r => r.label)).toEqual(['1 Month', '1 Year'])

        // Monthly has orders: switched off, it stays (off sale); a new one simply goes.
        p.setOption(p.optionRows.value[0], false)
        expect(p.optionRows.value[0]).toMatchObject({ on: false, offText: 'message.pricing_off_in_use' })
        p.setOption(p.optionRows.value.find(r => r.periodId === 1), false)
        expect(p.payload().terms.map(t => t.period_id)).toEqual([10, null])

        p.setTrial(false)
        expect(p.payload().terms.some(t => t.is_trial)).toBe(false)
    })

    it('saves with PUT and reloads from the answer', async () => {
        const p = await loaded()
        globalThis.mockHttp.onPut('/pricing/product/5').reply(200, { message: 'Saved', data: pricing })
        p.removeCurrency('USD')
        await p.save()
        expect(JSON.parse(globalThis.mockHttp.history.put[0].data).currencies).toEqual([])
        expect(p.dirty.value).toBe(false)
    })

    it('previews a currency, knows which are fully priced, and discards edits', async () => {
        const p = await loaded()
        p.addCurrency('INR')
        expect(p.shown.value).toBe('USD')
        p.active.value = 'INR'
        expect(p.shown.value).toBe('INR')
        expect([p.isPriced('USD'), p.isPriced('INR')]).toEqual([true, false])

        p.discard()
        expect(p.currencies.value).toEqual(['USD'])
        expect(p.shown.value).toBe('USD') // INR is gone, so the first one shows
        expect(p.dirty.value).toBe(false)
    })

    it('lists what would stop a save: a price missing on an option on sale, bad trial days', async () => {
        const p = await loaded()
        expect(p.problems.value).toEqual([])

        p.addCurrency('INR')
        const monthly = p.optionRows.value.find(r => r.periodId === 10)
        expect(p.problems.value.map(x => [x.key, x.cur])).toEqual([[monthly.key, 'INR']])
        expect(p.missingPrice(monthly, 'INR')).toBe(true)
        expect(p.missingPrice(monthly, 'USD')).toBe(false)

        p.priceOf(monthly.term, 'INR').add_price = '800'
        p.trial.value.days = ''
        expect(p.problems.value.map(x => x.key)).toEqual(['trial'])
    })
})
