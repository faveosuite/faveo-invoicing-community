import { computed, h, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { __ } from '@/plugins/i18n'
import { useAuthStore } from '@/core/stores/auth'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import { siteData } from './siteData.js'

// The trial / demo modals: opened from any menu or store card, rendered once by the layout.
const showTrial = ref(false)
const showDemo = ref(false)
const trialProductId = ref(null) // the store card's product, chosen already; null lets the customer pick
const openTrial = (productId = null) => { trialProductId.value = productId; showTrial.value = true }
export const useOffers = () => ({ showTrial, showDemo, trialProductId, openTrial, trialEnabled: siteData.trialEnabled, demoEnabled: siteData.demoEnabled })

const ucfirst = (s) => (s ? s.charAt(0).toUpperCase() + s.slice(1) : s)

/**
 * The one menu model. Every menu (top bar, mobile drawer, profile menu, account
 * menu, profile tabs) renders these lists, so a link is added in one place.
 * Item: { key, label, icon?, link?: { is, to | href, ... }, action?, active(), children? }
 */
export function useNavigation() {
    const route = useRoute()
    const router = useRouter()
    const baseUrl = useBaseUrl()
    const authStore = useAuthStore()

    const to = (path) => ({ is: RouterLink, to: path })
    const exact = (path) => () => route.path === path
    // '/my-orders' also owns '/my-order/5'
    const under = (...paths) => () => paths.some(p => route.path === p || route.path.startsWith(p.endsWith('/') ? p : p + '/'))

    // A CMS page with a URL is a link to that URL; same-origin URLs stay in the SPA.
    const pageLink = (page) => {
        if (!page.url) return to('/pages/' + page.slug)
        if (page.url.startsWith(baseUrl)) return to(page.url.slice(baseUrl.length) || '/')
        return { is: 'a', href: page.url, target: '_blank', rel: 'noopener' }
    }
    const isCurrentPage = (page) => {
        const link = pageLink(page)
        return link.to ? router.resolve(link.to).path === route.path : false
    }

    const profileLinks = [
        { key: 'profile', label: __('message.profile_information'), link: to('/my-profile'), active: exact('/my-profile') },
        { key: 'password', label: __('message.change_password'), link: to('/my-profile/change-password'), active: exact('/my-profile/change-password') },
        { key: 'two_fa', label: __('message.two_step_verification'), link: to('/my-profile/2fa'), active: exact('/my-profile/2fa') },
    ]

    const accountLinks = computed(() => (authStore.isAuthenticated ? [
        { key: 'dashboard', label: __('message.dashboard'), icon: 'fa-solid fa-gauge-high', link: to('/client-dashboard'), active: exact('/client-dashboard') },
        { key: 'orders', label: __('message.my_orders'), icon: 'fa-solid fa-box', link: to('/my-orders'), active: under('/my-orders', '/my-order/'), countKey: 'total_orders_count' },
        { key: 'invoices', label: __('message.my_invoices'), icon: 'fa-solid fa-file-invoice', link: to('/my-invoices'), active: under('/my-invoices', '/my-invoice/'), countKey: 'unpaid_invoices_count' },
        { key: 'payment-methods', label: __('message.billing_payment_methods'), icon: 'fa-regular fa-credit-card', link: to('/payment-methods'), active: under('/payment-methods') },
        { key: 'settings', label: __('message.account_settings'), icon: 'fa-solid fa-gear', link: to('/my-profile'), active: under('/my-profile'), children: profileLinks },
    ] : []))

    const { productGroups, pages } = siteData
    const topPages = pages.filter(p => !p.parent_page_id)
    const childPages = (id) => pages.filter(p => p.parent_page_id === id)

    const siteLinks = computed(() => {
        const items = [{
            key: 'store', label: __('message.store'), icon: 'fa-solid fa-store', link: to('/store'), active: under('/store'),
            children: productGroups.map(g => ({ key: `store_${g.id}`, label: g.name, link: to(`/store/${g.id}`), active: exact(`/store/${g.id}`) })),
        }]
        for (const p of topPages) {
            const kids = childPages(p.id)
            // A parent with children only opens its list, so it is repeated as the first item
            items.push({
                key: `page_${p.id}`, label: ucfirst(p.name), icon: 'fa-solid fa-file-lines', link: pageLink(p),
                active: () => [p, ...kids].some(isCurrentPage),
                children: kids.length ? [p, ...kids].map(c => ({ key: `page_${c.id}`, label: ucfirst(c.name), link: pageLink(c), active: () => isCurrentPage(c) })) : [],
            })
        }
        if (siteData.trialEnabled) items.push({ key: 'trial', label: __('message.start_free_trial'), icon: 'fa-solid fa-rocket', action: () => openTrial() })
        if (siteData.demoEnabled) items.push({ key: 'demo', label: __('message.request_for_demo'), icon: 'fa-solid fa-calendar-check', action: () => { showDemo.value = true } })
        return items
    })

    const isAccountPage = computed(() => accountLinks.value.some(l => l.active()))

    // Log in, coming back to this page afterwards (not from home or the sign-in pages themselves)
    const loginLink = computed(() => (route.path === '/' || ['/login', '/register', '/password', '/verify'].some(p => route.path.startsWith(p))
        ? '/login' : { path: '/login', query: { redirect: route.fullPath } }))

    return { accountLinks, siteLinks, profileLinks, isAccountPage, loginLink }
}

// <NavLink :item="item" class="…">label</NavLink>: a router link, a plain link, or a button for actions.
export const NavLink = (props, { slots }) => {
    const { item } = props
    if (item.action) return h('button', { type: 'button', onClick: item.action }, slots.default?.())
    const { is, ...attrs } = item.link
    const current = item.active?.() ? 'page' : undefined
    return h(is, { ...attrs, 'aria-current': current }, is === 'a' ? slots.default?.() : slots.default)
}
NavLink.props = ['item']
