import { ref } from 'vue'
import { useRouter } from 'vue-router'

// Shared by the layout, which puts it in the page's key: a new number draws the page again
const reloadKey = ref(0)

/**
 * A menu link to the page you are already on loads that page again; the router alone ignores it.
 * Put onMenuClick on a menu as `@click.capture`, so it runs before the link's own click.
 */
export function usePageReload() {
    const router = useRouter()

    async function onMenuClick(event) {
        const link = event.target.closest?.('a[href]')
        const newTab = event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || link?.target === '_blank'
        // "#" only opens a menu group
        if (!link || newTab || link.getAttribute('href').startsWith('#')) return

        const { path } = router.currentRoute.value
        if (link.origin !== globalThis.location.origin || link.pathname !== router.resolve(path).href) return

        event.preventDefault()
        // The address first: the list reads its search and page from it
        await router.push(path + link.search + link.hash)
        reloadKey.value++
    }

    return { reloadKey, onMenuClick }
}
