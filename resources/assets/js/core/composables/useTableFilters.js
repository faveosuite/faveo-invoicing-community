import { reactive, ref } from 'vue'

/**
 * A list's filter panel: what is typed in it (form) and what the list is filtered by (filters, for
 * makeRequestAdapter). Applying goes back to page 1, as the current page may not exist any more.
 *
 * @param {Ref}      dtRef  - the page's DataTable
 * @param {string[]} fields - the filter names, as the endpoint expects them
 */
export function useTableFilters(dtRef, fields) {
    const empty = () => Object.fromEntries(fields.map(field => [field, null]))
    const showFilter = ref(false)
    const form = reactive(empty())
    const filters = ref({})

    function applyFilters() {
        filters.value = Object.fromEntries(Object.entries(form)
            .map(([key, value]) => [key, value?.code ?? value?.id ?? value]) // a country is stored by its code
            .filter(([, value]) => value))
        dtRef.value?.paginate(1)
    }

    function resetFilters() {
        Object.assign(form, empty())
        applyFilters()
    }

    return { showFilter, form, filters, applyFilters, resetFilters }
}
