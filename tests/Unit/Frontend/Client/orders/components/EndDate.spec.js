import { mount } from '@vue/test-utils'

jest.mock('@/core/composables/useDateTime', () => ({ useDateTime: () => ({ formatDate: (v) => `F(${v})` }) }))

import EndDate from '@/pages/client/orders/components/EndDate.vue'

const inDays = (n) => new Date(Date.now() + n * 86400000).toISOString()
const tone = (date) => mount(EndDate, { props: { date } }).classes().find(c => c.startsWith('end-date-')) ?? 'plain'

describe('EndDate.vue', () => {
    it('colours an end date by what it means', () => {
        expect(tone(null)).toBe('end-date-never')
        expect(tone(inDays(-3))).toBe('end-date-ended')
        expect(tone(inDays(10))).toBe('end-date-soon')
        expect(tone(inDays(120))).toBe('plain')
    })

    it('shows the formatted date, or the never label', () => {
        expect(mount(EndDate, { props: { date: '2027-01-01' } }).text()).toBe('F(2027-01-01)')
        expect(mount(EndDate, { props: { date: null, neverLabel: 'Never ends' } }).text()).toBe('Never ends')
    })
})
