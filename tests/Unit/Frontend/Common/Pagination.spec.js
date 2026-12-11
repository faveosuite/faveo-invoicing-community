import { mount } from '@vue/test-utils'
import Pagination from '@/components/Reusable/Pagination.vue'

const pager = (currentPage, totalPages) => mount(Pagination, { props: { currentPage, totalPages, compact: true } })

describe('Pagination.vue (compact)', () => {
    it('shows only the two arrow buttons and emits the next / previous page', async () => {
        const w = pager(4, 9)
        const [prev, next] = w.findAll('.arrow-pager button')
        await prev.trigger('click')
        await next.trigger('click')
        expect(w.emitted('change')).toEqual([[3], [5]])
    })

    it('disables the arrows at the ends', () => {
        expect(pager(1, 9).findAll('button')[0].attributes('disabled')).toBeDefined()
        expect(pager(9, 9).findAll('button')[1].attributes('disabled')).toBeDefined()
    })
})
