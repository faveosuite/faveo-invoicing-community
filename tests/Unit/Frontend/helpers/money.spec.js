import { formatMoney } from '@/helpers/money.js'

describe('formatMoney', () => {
    it('uses the currency symbol and separators of the locale', () => {
        expect(formatMoney('20516.00', 'USD', 'en-US')).toBe('$20,516.00')
        expect(formatMoney('1500.00', 'INR', 'en-US')).toBe('₹1,500.00')
        expect(formatMoney(12.5, 'USD')).toBe(new Intl.NumberFormat(undefined, { style: 'currency', currency: 'USD' }).format(12.5))
    })

    it('shows a missing amount as zero', () => {
        expect(formatMoney(null, 'USD', 'en-US')).toBe('$0.00')
    })

    it('shows the plain amount without a currency, or with a code Intl does not know', () => {
        expect(formatMoney('12.5', '')).toBe('12.50')
        expect(formatMoney('12.5', undefined)).toBe('12.50')
        expect(formatMoney('12.5', 'NOT-A-CODE')).toBe('NOT-A-CODE 12.50')
    })
})
