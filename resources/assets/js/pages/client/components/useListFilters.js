import { computed, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'

// A list's filter panel, kept in the page address (?key=value) so a reload or a shared
// link opens the same view. `keys` are the panel's fields; the panel edits a draft copy
// that only reaches the address on Apply.
export function useListFilters(keys) {
    const route  = useRoute()
    const router = useRouter()

    const applied = computed(() => Object.fromEntries(keys.map(k => [k, String(route.query[k] ?? '')])))
    const draft   = reactive({ ...applied.value })
    const open    = ref(false)
    watch(applied, (v) => Object.assign(draft, v))

    const activeCount = computed(() => keys.filter(k => applied.value[k]).length)

    function setQuery(values) {
        const query = { ...route.query }
        delete query.page // a new filter starts on page 1
        for (const k of keys) {
            if (values[k]) query[k] = values[k]
            else delete query[k]
        }
        router.replace({ query })
    }

    return {
        applied, draft, open, activeCount,
        apply: () => { setQuery(draft); open.value = false },
        clear: () => { setQuery({}); open.value = false },
        reset: () => { for (const k of keys) draft[k] = '' },
    }
}

// The option a DynamicSelect should show for a stored id ('' = none)
export const pick = (options, id) => options.find(o => String(o.id) === String(id)) ?? null

// A DatePicker range value from two stored dates
export const dateRange = (from, to) => (from && to ? [from, to] : null)
