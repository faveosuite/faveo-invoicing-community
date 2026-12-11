import { mount, flushPromises } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { createRouter, createMemoryHistory } from 'vue-router'
import Navbar from '@/themes/porto/components/common/Navbar.vue'
import { useCartStore } from '@/core/stores/cart'

jest.mock('@/themes/porto/components/store/BookDemoModal.vue', () => ({ template: '<div/>' }))

let wrapper
let desktopQuery
const originalMatchMedia = window.matchMedia

beforeEach(() => {
    desktopQuery = new EventTarget()
    window.matchMedia = jest.fn(() => desktopQuery)
})

afterEach(() => {
    wrapper?.unmount()
    wrapper = undefined
    document.body.replaceChildren()
    window.matchMedia = originalMatchMedia
})

async function mountNavbar({ authenticated = false, path = '/' } = {}) {
    document.body.innerHTML = '<div id="app-client"></div>'
    Object.assign(document.getElementById('app-client').dataset, {
        authenticated: String(authenticated),
        cartCount: '2',
        productGroups: JSON.stringify({ 1: { name: 'Subscriptions' } }),
    })
    const router = createRouter({
        history: createMemoryHistory(),
        routes: [{ path: '/:pathMatch(.*)*', component: { template: '<div/>' } }],
    })
    await router.push(path)
    const pinia = createTestingPinia({ stubActions: true })
    wrapper = mount(Navbar, { global: { plugins: [pinia, router] }, attachTo: document.body })
    await flushPromises()
    return { wrapper, router, cart: useCartStore(pinia) }
}

const badge = (w) => w.find('.cart-qty-badge').text()

describe('Navbar cart badge', () => {
    it('shows the page-load count before the cart store loads', async () => {
        const { wrapper } = await mountNavbar()
        expect(badge(wrapper)).toBe('2')
    })

    it('hides the badge once the last item is removed, not the stale page-load count', async () => {
        const { wrapper, cart } = await mountNavbar()
        cart.cart = { items: [], item_count: 0 }
        await flushPromises()
        expect(wrapper.find('.cart-qty-badge').exists()).toBe(false)
    })
})


describe('Navbar menus', () => {
    const mobileToggle = (w) => w.get('[aria-controls="client-primary-navigation"]')
    const storeToggle = (w) => w.get('[aria-controls="client-store-menu"]')

    it('opens the Store menu on click (no navigation) and closes it with Escape', async () => {
        const { wrapper } = await mountNavbar()
        const toggle = storeToggle(wrapper)

        expect(toggle.element.tagName).toBe('BUTTON') // a dropdown item never navigates
        expect(wrapper.find('a[to="/store"]').exists()).toBe(false)
        await mobileToggle(wrapper).trigger('click')
        expect(document.activeElement).toBe(toggle.element)
        await toggle.trigger('click')
        expect(toggle.attributes('aria-expanded')).toBe('true')
        expect(wrapper.get('#client-store-menu').isVisible()).toBe(true)

        await wrapper.get('a[to="/store/1"]').trigger('keydown', { key: 'Escape' })
        expect(toggle.attributes('aria-expanded')).toBe('false')
        expect(document.activeElement).toBe(toggle.element)
        await toggle.trigger('keydown', { key: 'Escape' })
        expect(mobileToggle(wrapper).attributes('aria-expanded')).toBe('false')
        expect(document.activeElement).toBe(mobileToggle(wrapper).element)
    })

    it('closes navigation after a route change, an outside click, or crossing the desktop breakpoint', async () => {
        const { wrapper, router } = await mountNavbar()
        const toggle = mobileToggle(wrapper)
        await toggle.trigger('click')
        await storeToggle(wrapper).trigger('click')
        await router.push('/store/1')
        expect(toggle.attributes('aria-expanded')).toBe('false')
        expect(storeToggle(wrapper).attributes('aria-expanded')).toBe('false')

        await toggle.trigger('click')
        document.body.click()
        await flushPromises()
        expect(toggle.attributes('aria-expanded')).toBe('false')

        await toggle.trigger('click')
        desktopQuery.dispatchEvent(new Event('change'))
        await flushPromises()
        expect(toggle.attributes('aria-expanded')).toBe('false')
    })

    it('has one account menu and highlights the parent destination on a detail page', async () => {
        const { wrapper } = await mountNavbar({ authenticated: true, path: '/my-order/42' })
        expect(wrapper.findAll('[aria-controls="client-account-dropdown"]')).toHaveLength(1)
        expect(wrapper.get('#client-account-dropdown a[to="/my-orders"]').classes()).toContain('is-current')
    })
})
