import { dateHint } from '@/pages/admin/orders/dateHint.js'

describe('dateHint', () => {
    beforeEach(() => jest.useFakeTimers().setSystemTime(new Date(2026, 11, 29, 15, 0)))
    afterEach(() => jest.useRealTimers())

    it.each([
        ['2026-12-28', 'message.order_date_ended'],
        ['2026-12-29', 'message.today'],
        ['2026-12-30', 'message.order_date_in_one_day'],
        ['2026-12-31', 'message.order_date_in_days'],
    ])('%s reads %s', (ends_at, text) => expect(dateHint({ ends_at }).text).toBe(text))

    it('says nothing without a date or over a year away', () => {
        expect([dateHint({}), dateHint({ ends_at: '2028-01-01' })]).toEqual([null, null])
    })
})
