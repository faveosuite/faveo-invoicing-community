import { mount } from '@vue/test-utils'
import SkeletonRows from '@/pages/client/components/SkeletonRows.vue'

const rows = (props) => mount({ components: { SkeletonRows }, data: () => ({ p: props }), template: '<table><tbody><SkeletonRows :props="p" /></tbody></table>' })

describe('SkeletonRows.vue', () => {
    it('shows placeholder rows, one bar per column, while loading', () => {
        const w = rows({ loading: true, colspan: 4, message: 'Loading…' })
        expect(w.findAll('tr.skel-row')).toHaveLength(5)
        expect(w.findAll('tr.skel-row')[0].findAll('.skel')).toHaveLength(4)
        expect(w.text()).toContain('Loading…') // for screen readers
    })

    it('shows the table message once loaded', () => {
        const w = rows({ loading: false, colspan: 4, message: 'No records found.', class: 'VueTables__no-results' })
        expect(w.find('.skel').exists()).toBe(false)
        expect(w.find('tr.VueTables__no-results td').attributes('colspan')).toBe('4')
        expect(w.text()).toBe('No records found.')
    })
})
