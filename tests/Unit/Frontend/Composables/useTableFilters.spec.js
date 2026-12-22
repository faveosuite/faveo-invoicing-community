import { ref } from 'vue'
import { useTableFilters } from '@/core/composables/useTableFilters'

describe('useTableFilters', () => {
    it('sends the picked ids (a country by its code), skips empty fields and goes to page 1', () => {
        const paginate = jest.fn()
        const { form, filters, applyFilters, resetFilters } = useTableFilters(ref({ paginate }), ['country', 'group', 'from', 'till'])

        form.country = { id: 99, code: 'IN', name: 'India' }
        form.group = { id: 3, name: 'Helpdesk' }
        form.from = '2026-12-01'
        applyFilters()

        expect(filters.value).toEqual({ country: 'IN', group: 3, from: '2026-12-01' })
        expect(paginate).toHaveBeenCalledWith(1)

        resetFilters()
        expect(form.country).toBeNull()
        expect(filters.value).toEqual({})
        expect(paginate).toHaveBeenCalledTimes(2)
    })
})
