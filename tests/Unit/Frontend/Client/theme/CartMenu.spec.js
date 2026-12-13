import { mount, flushPromises } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { createRouter, createMemoryHistory } from 'vue-router'
import { useCartStore } from '@/core/stores/cart'
import CartMenu from '@/themes/client/components/layout/CartMenu.vue'

let wrapper
afterEach(() => { wrapper?.unmount(); document.body.replaceChildren() })

async function mountMenu() {
    document.body.innerHTML = '<div id="app-client" data-cart-count="2"></div>'
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:p(.*)*', component: { render: () => null } }] })
    await router.push('/')
    const pinia = createTestingPinia({ stubActions: true, createSpy: jest.fn })
    wrapper = mount(CartMenu, { global: { plugins: [pinia, router], stubs: { 'mat-icon': true }, directives: { tooltip: {} } } })
    await flushPromises()
    return { wrapper, cart: useCartStore(pinia) }
}
const badge = (w) => w.find('button span.rounded-full')

describe('CartMenu badge', () => {
    it('shows the page-load count before the cart store loads', async () => {
        const { wrapper } = await mountMenu()
        expect(badge(wrapper).text()).toBe('2')
    })

    it('hides the badge once the last item is removed, not the stale page-load count', async () => {
        const { wrapper, cart } = await mountMenu()
        cart.cart = { items: [], item_count: 0 }
        await flushPromises()
        expect(badge(wrapper).exists()).toBe(false)
    })
})
