import * as yup from 'yup'
import { reqSelect } from '../shared/helpers'

const isEmpty = v => v === '' || v === null || v === undefined

// Mirrors PlanRequest. Agents included in a plan are set in the plan's Features table.
export const planSchema = yup.object({
    name:    yup.string().required(() => __('validation.plan_request.name_required')),
    product: reqSelect(() => __('validation.plan_request.pro_req')),
})

// The plan's Price table (create and edit). One message for the whole table, the first that applies.
export const planPricesSchema = yup.object({
    prices: yup.array()
        .test('complete', () => __('message.pricing_row_incomplete'),
            rows => rows.every(p => p.currency && !isEmpty(p.add_price) && !isEmpty(p.renew_price)))
        .test('unique', () => __('validation.plan_request.currency_duplicate'), rows => {
            const picked = rows.map(p => p.currency).filter(Boolean)
            return new Set(picked).size === picked.length
        })
        .test('non-negative', () => __('validation.plan_request.non_negative'),
            rows => !rows.some(p => Number(p.add_price) < 0 || Number(p.renew_price) < 0 || (!isEmpty(p.offer_price) && Number(p.offer_price) < 0)))
        .test('offer', () => __('validation.plan_request.offer_price'),
            rows => !rows.some(p => !isEmpty(p.offer_price) && Number(p.offer_price) > 100)),
})

// One price typed for several features at once (Add features, bulk "make add-on").
// Validates { picked?, prices: { CUR: price }, currencies, required }.
export const planBatchPriceSchema = yup.object({
    picked: yup.array().min(1, () => __('message.plan_add_pick_one')),
    prices: yup.object().test('batch', '', function (prices) {
        const { currencies = [], required } = this.parent
        const priced = currencies.filter(c => !isEmpty(prices?.[c]))
        if (required && !priced.length) return this.createError({ message: __('message.plan_price_needs_one_currency') })
        if (priced.some(c => Number(prices[c]) < 0)) return this.createError({ message: __('message.entitlement_offer_invalid') })
        return true
    }),
})

// The feature editor's copy, with what the editor derives from it:
// { mode, type, unlimited, value, label, prices, currencies, pricesShown, agentsAll }.
export const planFeatureSchema = yup.object({
    value: yup.mixed().nullable().when(['mode', 'type', 'unlimited'], ([mode, type, unlimited], s) => (mode === 'included' && type === 'number' && !unlimited
        ? s.test('required', () => __('message.entitlement_limit_required'), v => !isEmpty(v))
            .test('whole', () => __('message.entitlement_number_invalid'), v => isEmpty(v) || (Number.isInteger(Number(v)) && Number(v) >= 0))
        : s)),
    prices: yup.object().test('prices', '', function (prices) {
        const { pricesShown, agentsAll, currencies = [], mode, label } = this.parent
        if (!pricesShown) return true // nothing to sell: the prices are dropped
        const rows = currencies.map(c => prices?.[c]).filter(Boolean)
        const bad = rows.some(p => (!isEmpty(p.unit_price) && Number(p.unit_price) < 0)
            || (!isEmpty(p.offer_percent) && (Number(p.offer_percent) < 0 || Number(p.offer_percent) > 100)))
        const priced = currencies.filter(c => !isEmpty(prices?.[c]?.unit_price)).length
        const error = bad ? __('message.entitlement_offer_invalid')
            : agentsAll && priced < currencies.length ? __('message.plan_price_every_currency')
            // Sold with no price anywhere would be sold nowhere.
            : mode === 'optional' && !priced ? __('message.entitlement_optional_needs_price', { key: label })
            : !priced ? __('message.plan_price_needs_one') : ''
        return error ? this.createError({ message: error }) : true
    }),
})
