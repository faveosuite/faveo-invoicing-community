import { planSchema, planPricesSchema, planBatchPriceSchema, planFeatureSchema } from '@/validations/admin/planValidations'

describe('planSchema', () => {
    const valid = {
        name:    'Pro Plan',
        product: { id: 1, name: 'My Product' },
    }

    it('passes with valid data', async () => {
        await expect(planSchema.validate(valid)).resolves.toBeTruthy()
    })

    it('fails when name is empty', async () => {
        await expect(planSchema.validate({ ...valid, name: '' })).rejects.toThrow()
    })

    it('fails when name is missing', async () => {
        const { name: _o, ...rest } = valid // NOSONAR
        await expect(planSchema.validate(rest)).rejects.toThrow()
    })

    it('fails when product is null', async () => {
        await expect(planSchema.validate({ ...valid, product: null })).rejects.toThrow()
    })

    it('fails when product is empty string', async () => {
        await expect(planSchema.validate({ ...valid, product: '' })).rejects.toThrow()
    })

    it('fails when product is an object with null id', async () => {
        await expect(planSchema.validate({ ...valid, product: { id: null } })).rejects.toThrow()
    })

    it('passes when product is a plain id string', async () => {
        await expect(planSchema.validate({ ...valid, product: '5' })).resolves.toBeTruthy()
    })
})

// The first message per field, as validateForm shows it.
const firstError = (schema, value) => {
    try {
        schema.validateSync(value, { abortEarly: false })
        return {}
    } catch (e) {
        return Object.fromEntries([...e.inner].reverse().map(i => [i.path, i.message]))
    }
}

describe('planPricesSchema', () => {
    const row = over => ({ currency: 'USD', add_price: '10', renew_price: '10', offer_price: '', ...over })
    const check = prices => firstError(planPricesSchema, { prices }).prices

    it('passes complete rows', () => expect(check([row(), row({ currency: 'INR', offer_price: '100' })])).toBeUndefined())
    it('needs currency, price and renewal price', () => {
        expect(check([row({ renew_price: '' })])).toBe('message.pricing_row_incomplete')
        expect(check([row({ currency: '' })])).toBe('message.pricing_row_incomplete')
    })
    it('refuses a currency twice', () => expect(check([row(), row()])).toBe('validation.plan_request.currency_duplicate'))
    it('refuses negatives', () => expect(check([row({ offer_price: '-1' })])).toBe('validation.plan_request.non_negative'))
    it('refuses an offer over 100', () => expect(check([row({ offer_price: '101' })])).toBe('validation.plan_request.offer_price'))
    it('says the first problem only, in order', () => expect(check([row({ add_price: '' }), row({ offer_price: '150' })])).toBe('message.pricing_row_incomplete'))
})

describe('planBatchPriceSchema', () => {
    const check = over => firstError(planBatchPriceSchema, { prices: {}, currencies: ['USD'], required: true, ...over })
    it('needs something ticked when asked', () => expect(check({ picked: [], prices: { USD: '1' } }).picked).toBe('message.plan_add_pick_one'))
    it('needs one price when required', () => expect(check({}).prices).toBe('message.plan_price_needs_one_currency'))
    it('needs no price when not required', () => expect(check({ required: false })).toEqual({}))
    it('refuses a negative price', () => expect(check({ prices: { USD: '-2' } }).prices).toBe('message.entitlement_offer_invalid'))
})

describe('planFeatureSchema', () => {
    const base = { mode: 'included', type: 'number', unlimited: false, value: '5', label: 'Storage', currencies: ['USD'], pricesShown: false, agentsAll: false, prices: {} }
    const check = over => firstError(planFeatureSchema, { ...base, ...over })
    const price = (unit_price, offer_percent = '') => ({ USD: { unit_price, renew_price: '', offer_percent } })

    it('a limit is required and whole', () => {
        expect(check({ value: '' }).value).toBe('message.entitlement_limit_required')
        expect(check({ value: '1.5' }).value).toBe('message.entitlement_number_invalid')
        expect(check({ value: null, unlimited: true })).toEqual({})
    })
    it('prices are checked only when shown', () => {
        expect(check({ prices: price('-1') })).toEqual({})
        expect(check({ pricesShown: true, prices: price('-1') }).prices).toBe('message.entitlement_offer_invalid')
        expect(check({ pricesShown: true, prices: price('2', '101') }).prices).toBe('message.entitlement_offer_invalid')
        expect(check({ pricesShown: true, prices: price('') }).prices).toBe('message.plan_price_needs_one')
        expect(check({ pricesShown: true, mode: 'optional', type: 'boolean', prices: price('') }).prices).toBe('message.entitlement_optional_needs_price')
        expect(check({ pricesShown: true, agentsAll: true, currencies: ['USD', 'INR'], prices: price('2') }).prices).toBe('message.plan_price_every_currency')
        expect(check({ pricesShown: true, prices: price('2') })).toEqual({})
    })
})
