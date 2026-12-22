import { onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { usePageReload } from '@/core/composables/usePageReload.js'

// Open state for a top-bar popover (language, cart, profile, store menu):
// closes on a click outside `wrap`, on Escape, and on navigation.
export function useMenu() {
    const open = ref(false)
    const wrap = ref(null)
    const route = useRoute()
    const { reloadKey } = usePageReload()

    // composedPath, not contains(): a click that swaps the menu's content removes the
    // clicked node before this runs, and contains() would then call it "outside".
    const onDocClick = (e) => {
        if (open.value && wrap.value && !e.composedPath().includes(wrap.value)) open.value = false
    }
    const onKey = (e) => {
        if (e.key === 'Escape' && open.value) {
            open.value = false
            wrap.value?.querySelector('button')?.focus({ preventScroll: true })
        }
    }

    watch([() => route.fullPath, reloadKey], () => { open.value = false })
    onMounted(() => {
        document.addEventListener('click', onDocClick)
        document.addEventListener('keydown', onKey)
    })
    onUnmounted(() => {
        document.removeEventListener('click', onDocClick)
        document.removeEventListener('keydown', onKey)
    })

    return { open, wrap }
}
