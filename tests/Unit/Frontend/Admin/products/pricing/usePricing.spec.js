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
        { id: 1, code: 'agents', label: 'Agents', type: 'number', mode: 'included', value: '5', is_active: true, sellable: true, prices: [{ USD: { unit_price: 2 } }, []],
          terms: [{ mode: 'included', value: '5' }, { mode: 'included', value: '3' }] }, // the trial sets its own: 3
        { id: 2, code: 'chat', label: 'Chat', type: 'boolean', mode: 'optional', value: null, is_active: true, sellable: true, prices: [{ USD: { unit_price: 4 } }, []] },
        { id: 3, code: 'sla', label: 'SLA', type: 'boolean', mode: 'none', value: null, is_active: true, sellable: true, prices: [[], []] },
    ],
    date_features: [{ id: 9, code: 'support', label: 'Support', is_active: true }, { id: 8, code: 'updates', label: 'Updates', is_active: true }],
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

    it('date features are picked like features and cleared everywhere when removed', async () => {
        const p = await loaded()
        expect(p.listedDates.value.map(d => d.id)).toEqual([9])
        expect(p.addable.value.map(f => f.id)).toEqual([3, 8])

        p.addPicked({ ids: [8], asAddon: false })
        expect(p.payload().terms.map(t => t.dates[8])).toEqual([{ ends: 'subscription' }, { ends: 'subscription' }]) // the trial's ends with the trial

        p.remove(p.dateFeatures.value.find(d => d.id === 9))
        expect(p.payload().terms.map(t => t.dates[9])).toEqual([null, null])
        expect(p.addable.value.map(f => f.id)).toEqual([3, 9])
    })

    it('sends the options, the trial and per-option add-on prices', async () => {
        const p = await loaded()
        const body = p.payload()

        expect(body.terms.map(t => [t.id, t.is_trial, t.period_id, t.days])).toEqual([[31, false, 10, null], [32, true, null, 14]])
        expect(body.terms[1]).toMatchObject({ prices: { USD: { renew_price: '15' } } })
        const chat = body.features.find(f => f.id === 2)
        expect(chat).toMatchObject({ mode: 'optional', value: null })
        expect(chat.prices).toEqual([{ USD: { unit_price: 4 } }, {}]) // the trial sells nothing
        expect(body.features.find(f => f.id === 1)).toMatchObject({ mode: 'included', value: '5', prices: [{ USD: { unit_price: 2 } }, {}],
            terms: [{ mode: 'included', value: '5' }, { mode: 'included', value: '3' }] })
        // An add-on is not on the trial: it sells nothing
        expect(chat.terms[1]).toEqual({ mode: 'none', value: null })
        expect(p.dirty.value).toBe(false)
    })

    it('each option sets a feature its own way, and a new option copies the first', async () => {
        const p = await loaded()
        const monthly = p.paidTerms.value[0]
        const sla = p.features.value.find(f => f.id === 3)
        p.include(sla)
        expect(p.cellOf(sla, monthly)).toMatchObject({ mode: 'included', value: '1' })

        // Agents: 5 on monthly; a new yearly option starts as monthly, then gets its own amount and drops SLA
        p.setOption(p.optionRows.value.find(r => r.periodId === 1), true)
        const yearly = p.paidTerms.value[1]
        const agents = p.features.value.find(f => f.id === 1)
        expect(p.cellOf(agents, yearly)).toMatchObject({ mode: 'included', value: '5' })
        p.cellOf(agents, yearly).value = '10'
        p.setCell(sla, yearly, 'none')
        p.setCellUnlimited(agents, monthly, true)

        const body = p.payload()
        expect(body.features.find(f => f.id === 1).terms).toEqual([{ mode: 'included', value: null }, { mode: 'included', value: '10' }, { mode: 'included', value: '3' }])
        expect(body.features.find(f => f.id === 3)).toMatchObject({ mode: 'included', terms: [{ mode: 'included', value: '1' }, { mode: 'none', value: null }, { mode: 'included', value: '1' }] }) // added: on the trial too

        // Off on every option and the trial: off on the product; taken off the product: off everywhere
        p.setAll(sla, 'none')
        expect(p.payload().features.find(f => f.id === 3).mode).toBe('included') // still on the trial
        p.setCell(sla, p.trial.value, 'none')
        expect(p.payload().features.find(f => f.id === 3).mode).toBe('none')
        p.remove(agents)
        expect(p.payload().features.find(f => f.id === 1).terms).toEqual([{ mode: 'none', value: null }, { mode: 'none', value: null }, { mode: 'none', value: null }])
    })

    it('reads each option\'s own setting from the server', async () => {
        const data = JSON.parse(JSON.stringify(pricing))
        data.features[1].terms = [{ mode: 'included', value: '1' }, null]
        globalThis.mockHttp.onGet('/pricing/product/5').reply(200, { data })
        const p = usePricing(5)
        await p.load()
        expect(p.cellOf(p.features.value[1], p.paidTerms.value[0]).mode).toBe('included')
        expect(p.included.value.map(f => f.id)).toEqual([1, 2])
        expect(p.dirty.value).toBe(false)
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
        expect(p.problems.value.filter(x => x.id.startsWith('price-')).map(x => [x.key, x.cur])).toEqual([[monthly.key, 'INR']])
        // chat is an add-on: it needs an INR price too, on its box
        expect(p.problems.value.map(x => x.id)).toContain(`addon-2-${monthly.key}-INR`)
        expect(p.missingPrice(monthly, 'INR')).toBe(true)
        expect(p.missingPrice(monthly, 'USD')).toBe(false)

        p.priceOf(monthly.term, 'INR').add_price = '800'
        p.trial.value.days = ''
        expect(p.problems.value.filter(x => !x.id.startsWith('addon-')).map(x => x.key)).toEqual(['trial']) // (chat's INR add-on price is still open)
    })

    it('lists what changed since the last save: a removed currency is one line, prices typed for a new one are listed', async () => {
        const p = await loaded()
        expect(p.changes.value).toEqual([])
        const row = p.optionRows.value.find(r => r.periodId === 10)
        const was = p.boxValue(row.term, 'USD', 'add_price')
        p.setBox(row.term, 'USD', 'add_price', '77')
        expect(p.changes.value).toMatchObject([{ id: `price-${row.key}-USD`, before: was, after: '77' }])
        expect(p.isChanged(`price-${row.key}-USD`)).toBe(true)
        p.setBox(row.term, 'USD', 'add_price', was)
        expect(p.changes.value).toEqual([]) // typed back

        p.addCurrency('INR')
        p.setBox(row.term, 'INR', 'add_price', '800')
        expect(p.changes.value.map(c => c.id)).toEqual(['cur-INR', `price-${row.key}-INR`])
        p.discard()
        p.removeCurrency('USD')
        expect(p.changes.value.map(c => c.id)).toEqual(['cur-USD'])
    })

    it('a renewal price survives typing the price, and can itself be typed past the price', async () => {
        const p = await loaded()
        const term = p.paidTerms.value[0]
        const type = (field, ...values) => values.map(v => { p.setBox(term, 'USD', field, v); return p.boxValue(term, 'USD', field) })
        expect(p.boxValue(term, 'USD', 'renew_price')).toBe('') // loaded equal to the price: "same as the price"
        expect(p.dirty.value).toBe(false)

        type('add_price', '500')
        type('renew_price', '100')
        type('add_price', '1', '10', '100', '1000')
        expect(p.payload().terms[0].prices.USD).toMatchObject({ add_price: '1000', renew_price: '100' })

        type('add_price', '100')
        expect(type('renew_price', '1', '10', '100', '1000')).toEqual(['1', '10', '100', '1000'])
        expect(p.payload().terms[0].prices.USD).toMatchObject({ add_price: '100', renew_price: '1000' })
    })
})
