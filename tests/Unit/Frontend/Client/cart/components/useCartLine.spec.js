jest.mock('@/helpers/extraLogics', () => ({ lang: (key) => key, getIdFromUrl: jest.fn(() => 0) }))

import { addonText, cartSummaryLine } from '@/pages/client/cart/components/useCartLine'

describe('useCartLine', () => {
    it('says 1 add-on, not 1 add-ons', () => {
        expect(addonText({ extras: [] })).toBe('message.cart_plan_only')
        expect(addonText({ extras: [{ quantity: 1 }, { quantity: 0 }] })).toBe('message.cart_plan_with_addon')
        expect(addonText({ extras: [{ quantity: 1 }, { quantity: 2 }] })).toBe('message.cart_plan_with_addons')
    })

    it('turns a cart line into a summary line, with an add-ons line only when it has some', () => {
        const item = { id: 1, name: 'A', quantity: 2, period: '1 Year', plan_total: '90.00', plan_original_total: '100.00', extras_total: '5.00' }
        expect(cartSummaryLine({ ...item, extras: [] })).toEqual({
            id: 1, name: 'A', quantity: 2, line: 'message.cart_period_line', amount: '90.00', was: '100.00', extras: [],
        })
        expect(cartSummaryLine({ ...item, extras: [{ quantity: 1 }] }).extras).toEqual([{ label: 'message.cart_plan_with_addon', amount: '5.00' }])
    })
})
