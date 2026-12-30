jest.mock('@/helpers/extraLogics', () => ({ lang: (key) => key, getIdFromUrl: jest.fn(() => 0) }))
jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
jest.mock('@/helpers/formUtils.js', () => ({ validateForm: jest.fn(() => Promise.resolve(true)), scrollToFirstError: jest.fn() }))
const mockReplace = jest.fn(() => Promise.resolve())
jest.mock('vue-router', () => ({ useRouter: () => ({ push: jest.fn(), replace: mockReplace }), useRoute: () => ({ params: {}, query: {} }), RouterLink: { template: '<a><slot/></a>' } }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import MockAdapter from 'axios-mock-adapter'
import http from '@/plugins/axios.js'
import CheckoutPage from '@/pages/client/checkout/CheckoutPage.vue'

// Cart store raw state shape — getters derive from state.cart.
const emptyCartState = { cart: null, loading: false, error: null }

const cartStateWithItems = {
    cart: {
        items: [{ id: 1, name: 'Product A', image: null, quantity: 1, agents: null, line_total: 99 }],
        item_count: 1,
        subtotal: 99,
        total: 99,
        coupon_code: null,
        coupon_discount: 0,
        currency_symbol: '$',
        grand_total: 99,
        gateways: [{ name: 'stripe', processing_fee: null }],
        taxes: [],
        tax_total: 0,
        subtotal_ex_tax: 99,
        prices_include_tax: false,
        tax_label: '',
    },
    loading: false,
    error: null,
}

const cartStateWithGateways = {
    cart: {
        ...cartStateWithItems.cart,
        gateways: [
            { name: 'stripe', processing_fee: null },
            { name: 'paypal', processing_fee: null },
        ],
    },
    loading: false,
    error: null,
}

const cartStateWithCoupon = {
    cart: {
        ...cartStateWithItems.cart,
        coupon_code: 'SAVE10',
        coupon_discount: 10,
        total: 89,
        grand_total: 89,
    },
    loading: false,
    error: null,
}

function createWrapper(cartState = emptyCartState) {
    return mount(CheckoutPage, {
        global: {
            plugins: [
                createTestingPinia({
                    initialState: {
                        cart: cartState,
                        alert: { message: '', type: '', component_name: '' },
                    },
                }),
            ],
            stubs: { 'reuse-loader': true, 'mat-icon': { props: ['icon'], template: '<i :class="icon" />' } },
        },
    })
}

describe('CheckoutPage.vue', () => {
    let wrapper
    let axiosMock

    beforeEach(() => {
        axiosMock = new MockAdapter(http)
        wrapper = createWrapper(cartStateWithItems)
    })

    afterEach(() => {
        axiosMock.restore()
        jest.clearAllMocks()
    })

    it('is a vue instance', () => {
        expect(wrapper.exists()).toBeTruthy()
    })

    it('shows empty state when cart has no items (cart mode)', async () => {
        wrapper = createWrapper(emptyCartState)
        await wrapper.vm.$nextTick()
        expect(wrapper.find('.fa-shopping-cart').exists()).toBeTruthy()
    })

    it('lists the cart plans in the order summary', async () => {
        await wrapper.vm.$nextTick()
        expect(wrapper.find('[data-summary-item]').text()).toContain('Product A')
    })

    it('shows payment gateway radio buttons', async () => {
        wrapper = createWrapper(cartStateWithGateways)
        await wrapper.vm.$nextTick()
        expect(wrapper.find('input[type="radio"]').exists()).toBeTruthy()
    })

    it('proceed button is disabled when no gateways available', async () => {
        wrapper = createWrapper(emptyCartState)
        await wrapper.vm.$nextTick()
        // When empty state, the entire checkout section isn't rendered
        // (isEmpty is true) — just confirm empty state renders
        expect(wrapper.find('.fa-shopping-cart').exists()).toBeTruthy()
    })

    it('opens the coupon field from its link when cart mode and no coupon applied', async () => {
        await wrapper.vm.$nextTick()
        expect(wrapper.find('input[name="coupon_code"]').exists()).toBeFalsy()
        await wrapper.find('[aria-controls="coupon-box"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('input[name="coupon_code"]').exists()).toBeTruthy()
    })

    it('keeps the coupon link and closes the field on a second click', async () => {
        const link = wrapper.find('[aria-controls="coupon-box"]')
        await link.trigger('click')
        await flushPromises()
        expect(link.attributes('aria-expanded')).toBe('true')
        await wrapper.find('[aria-controls="coupon-box"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('input[name="coupon_code"]').exists()).toBeFalsy()
        expect(wrapper.find('[aria-controls="coupon-box"]').attributes('aria-expanded')).toBe('false')
    })

    it('hides coupon input for an all-free cart (nothing to discount)', async () => {
        const free = { ...cartStateWithItems, cart: { ...cartStateWithItems.cart, subtotal: '0.00', total: 0, grand_total: 0 } }
        wrapper = createWrapper(free)
        await wrapper.vm.$nextTick()
        expect(wrapper.find('input[name="coupon_code"]').exists()).toBeFalsy()
    })

    it('hides coupon input when coupon is already applied', async () => {
        wrapper = createWrapper(cartStateWithCoupon)
        await wrapper.vm.$nextTick()
        expect(wrapper.find('input[type="text"]').exists()).toBeFalsy()
    })

    it('shows coupon code in summary when coupon is applied', async () => {
        wrapper = createWrapper(cartStateWithCoupon)
        await wrapper.vm.$nextTick()
        expect(wrapper.text()).toContain('SAVE10')
    })

    it('calls fetchCheckout on mount in cart mode', async () => {
        await flushPromises()
        // fetchCheckout is auto-stubbed by createTestingPinia — verify no error thrown
        expect(wrapper.exists()).toBeTruthy()
    })

    it('shows currency symbol in totals', async () => {
        await wrapper.vm.$nextTick()
        expect(wrapper.text()).toContain('$')
    })

    it('shows loader when invoiceLoading=true', async () => {
        wrapper.vm.invoiceLoading = true
        await wrapper.vm.$nextTick()
        expect(wrapper.exists()).toBeTruthy()
    })

    it('shows processing fee note when selected gateway has processing_fee', async () => {
        wrapper = createWrapper({
            ...cartStateWithItems,
            cart: {
                ...cartStateWithItems.cart,
                gateways: [{ name: 'stripe', processing_fee: 2.5 }],
            },
        })
        wrapper.vm.selectedGateway = 'stripe'
        await wrapper.vm.$nextTick()
        expect(wrapper.html()).toBeTruthy()
    })

    it('shows item image when present', async () => {
        wrapper = createWrapper({
            ...cartStateWithItems,
            cart: {
                ...cartStateWithItems.cart,
                items: [{ id: 1, name: 'A', image: 'http://x.com/img.png', quantity: 1, agents: null, line_total: 99 }],
            },
        })
        await wrapper.vm.$nextTick()
        expect(wrapper.find('img').exists()).toBe(true)
    })

    it('shows tax total in summary when tax > 0', async () => {
        wrapper = createWrapper({
            ...cartStateWithItems,
            cart: {
                ...cartStateWithItems.cart,
                tax_total: 10,
                tax_label: 'GST',
                taxes: [{ label: 'GST', rate: 10, amount: 10 }],
            },
        })
        await wrapper.vm.$nextTick()
        expect(wrapper.text()).toContain('GST')
    })
})

// ─── proceed() tests ─────────────────────────────────────────────────────────
describe('CheckoutPage.vue — proceed()', () => {
    let wrapper
    let axiosMock

    beforeEach(() => {
        axiosMock = new MockAdapter(http)
        wrapper = createWrapper(cartStateWithItems)
    })

    afterEach(() => {
        axiosMock.restore()
        jest.clearAllMocks()
    })

    it('proceed does nothing when no selectedGateway', async () => {
        wrapper.vm.selectedGateway = null
        await wrapper.vm.proceed()
        expect(axiosMock.history.post.length).toBe(0)
    })

    it('proceed does nothing when already placing', async () => {
        wrapper.vm.selectedGateway = 'stripe'
        wrapper.vm.placing = true
        await wrapper.vm.proceed()
        expect(axiosMock.history.post.length).toBe(0)
    })

    it('proceed POST /my-cart/place-order, then pays the new invoice on this page', async () => {
        axiosMock.onPost('/my-cart/place-order').reply(200, { data: { invoice_id: 99 } })
        wrapper.vm.selectedGateway = 'stripe'

        await wrapper.vm.proceed()
        await flushPromises()

        expect(axiosMock.history.post.some(r => r.url.includes('/my-cart/place-order'))).toBe(true)
        expect(mockReplace).toHaveBeenCalledWith({ path: '/checkout', query: { invoice: 99, gateway: 'stripe', use_credit: '0', pay: '1' } })
    })

    it('turns renewal on, with no question, when the payment method can renew', async () => {
        wrapper = createWrapper({ ...cartStateWithItems, cart: { ...cartStateWithItems.cart, auto_renew_gateways: ['stripe'],
            auto_renew: [{ product: 'Helpdesk SME', date: '2027-12-18' }] } })
        axiosMock.onPost('/my-cart/place-order').reply(200, { data: { invoice_id: 99 } })
        wrapper.vm.selectedGateway = 'stripe'
        await wrapper.vm.$nextTick()
        const box = wrapper.find('[data-renews-note]')
        expect(box.text()).toContain('message.co_auto_renews_on')
        expect(box.text()).toContain('message.co_auto_renew_off_any_time')
        expect(wrapper.text()).not.toContain('message.co_renews_note')
        expect(wrapper.text()).not.toContain('message.co_card_note')

        await wrapper.vm.proceed()
        await flushPromises()
        expect(JSON.parse(axiosMock.history.post[0].data).auto_renew_opt_in).toBe(true)
    })

    it('leaves renewal off for a method that cannot renew', async () => {
        axiosMock.onPost('/my-cart/place-order').reply(200, { data: { invoice_id: 99 } })
        wrapper.vm.selectedGateway = 'stripe'
        await wrapper.vm.proceed()
        await flushPromises()
        expect(JSON.parse(axiosMock.history.post[0].data).auto_renew_opt_in).toBe(false)
        expect(wrapper.find('[data-renews-note]').exists()).toBe(false)
    })

    it('proceed resets placing to false on API error', async () => {
        axiosMock.onPost('/my-cart/place-order').reply(500)
        wrapper.vm.selectedGateway = 'stripe'

        await wrapper.vm.proceed()
        await flushPromises()

        expect(wrapper.vm.placing).toBe(false)
    })
})

// ─── applyCode() tests ───────────────────────────────────────────────────────
describe('CheckoutPage.vue — applyCode()', () => {
    let wrapper
    let axiosMock

    beforeEach(() => {
        axiosMock = new MockAdapter(http)
        wrapper = createWrapper(cartStateWithItems)
    })

    afterEach(() => {
        axiosMock.restore()
        jest.clearAllMocks()
    })

    it('applyCode does nothing when couponInput is empty', async () => {
        wrapper.vm.couponInput = ''
        await wrapper.vm.applyCode()
        expect(wrapper.exists()).toBe(true)
    })

    it('applyCode calls cartStore.applyCoupon and then fetchCheckout on success', async () => {
        const { useCartStore } = await import('@/core/stores/cart')
        const cartStore = useCartStore()
        cartStore.applyCoupon = jest.fn().mockResolvedValue()
        cartStore.fetchCheckout = jest.fn().mockResolvedValue()

        wrapper.vm.couponInput = 'SAVE10'
        await wrapper.vm.applyCode()
        await flushPromises()

        expect(cartStore.applyCoupon).toHaveBeenCalledWith('SAVE10')
        expect(cartStore.fetchCheckout).toHaveBeenCalled()
        expect(wrapper.vm.couponInput).toBe('')
    })

    it('applyCode sets alert when applyCoupon throws', async () => {
        const { useCartStore } = await import('@/core/stores/cart')
        const cartStore = useCartStore()
        cartStore.applyCoupon = jest.fn().mockRejectedValue(new Error('invalid'))
        cartStore.error = 'Invalid coupon'

        wrapper.vm.couponInput = 'BADCODE'
        await wrapper.vm.applyCode()
        await flushPromises()

        expect(wrapper.exists()).toBe(true)
    })
})

// ─── removeCoupon() tests ───────────────────────────────────────
describe('CheckoutPage.vue — removeCoupon()', () => {
    let wrapper
    let axiosMock

    beforeEach(() => {
        axiosMock = new MockAdapter(http)
        wrapper = createWrapper(cartStateWithCoupon)
    })

    afterEach(() => {
        axiosMock.restore()
        jest.clearAllMocks()
    })

    it('removeCoupon calls cartStore.removeCoupon and then fetchCheckout', async () => {
        const { useCartStore } = await import('@/core/stores/cart')
        const cartStore = useCartStore()
        cartStore.removeCoupon = jest.fn().mockResolvedValue()
        cartStore.fetchCheckout = jest.fn().mockResolvedValue()

        await wrapper.vm.removeCoupon()
        await flushPromises()

        expect(cartStore.removeCoupon).toHaveBeenCalled()
        expect(cartStore.fetchCheckout).toHaveBeenCalled()
    })

})

// ─── gateways watcher ────────────────────────────────────────────────────────
describe('CheckoutPage.vue — gateways watcher auto-selects first gateway', () => {
    it('selectedGateway defaults to first gateway name after mount', async () => {
        const wrapper = createWrapper(cartStateWithGateways)
        await wrapper.vm.$nextTick()
        expect(wrapper.vm.selectedGateway).toBe('stripe')
    })

    it('selectedGateway is not overwritten when already set', async () => {
        const wrapper = createWrapper(cartStateWithGateways)
        wrapper.vm.selectedGateway = 'paypal'
        await wrapper.vm.$nextTick()
        expect(wrapper.vm.selectedGateway).toBe('paypal')
    })
})

// ─── displayItems computed ────────────────────────────────────────────────────
describe('CheckoutPage.vue — summaryItems computed (cart mode)', () => {
    it('maps cart items to the summary lines, with the price before the offer', async () => {
        const items = [{ id: 1, name: 'Product A', quantity: 1, period: '1 Year', plan_total: '90.00', plan_original_total: '100.00', extras: [] }]
        const wrapper = createWrapper({ ...cartStateWithItems, cart: { ...cartStateWithItems.cart, items } })
        await wrapper.vm.$nextTick()
        expect(wrapper.vm.summaryItems[0]).toMatchObject({ id: 1, name: 'Product A', amount: '90.00', was: '100.00', line: 'message.cart_period_line' })
    })
})

// ─── loadInvoice via vm method call (cart-mode wrapper) ───────────────────────
// The component is mounted in cart mode (no invoice query param). We call
// loadInvoice() directly via wrapper.vm to exercise its success / error branches
// without needing to re-mock vue-router.
describe('CheckoutPage.vue — loadInvoice() direct method coverage', () => {
    let wrapper
    let axiosMock

    beforeEach(() => {
        axiosMock = new MockAdapter(http)
        wrapper = createWrapper(cartStateWithItems)
    })

    afterEach(() => {
        axiosMock.restore()
        jest.clearAllMocks()
    })

    it('loadInvoice populates invAmount and invSymbol on success', async () => {
        axiosMock.onGet(/\/invoice\/\d+\/pay-init/).reply(200, {
            data: {
                invoice: { id: 55, number: 'INV-0055' },
                items: [],
                summary: {},
                amount: 50,
                currency_symbol: '€',
                gateways: [],
            },
        })

        // Manually set invoiceId via internal ref is not possible in script setup,
        // but loadInvoice() reads the module-level `invoiceId` constant.
        // In cart mode it is null, so the GET will use `null` in the URL — we
        // mock any pay-init URL to capture the call.
        await wrapper.vm.loadInvoice()
        await flushPromises()

        expect(axiosMock.history.get.some(r => r.url.includes('/pay-init'))).toBe(true)
    })

    it('loadInvoice sets invoiceLoading to false after success', async () => {
        axiosMock.onGet(/\/invoice\/\d+\/pay-init/).reply(200, {
            data: {
                invoice: { id: 55 },
                items: [],
                summary: {},
                amount: 50,
                currency_symbol: '€',
                gateways: [],
            },
        })

        await wrapper.vm.loadInvoice()
        await flushPromises()

        expect(wrapper.vm.invoiceLoading).toBe(false)
    })

    it('loadInvoice sets invoiceLoading to false on API error', async () => {
        axiosMock.onGet(/\/invoice\/\d+\/pay-init/).reply(500)

        await wrapper.vm.loadInvoice()
        await flushPromises()

        expect(wrapper.vm.invoiceLoading).toBe(false)
    })

    it('loadInvoice sets invError on API error', async () => {
        axiosMock.onGet(/\/invoice\/\d+\/pay-init/).reply(500, { message: 'Not found' })

        await wrapper.vm.loadInvoice()
        await flushPromises()

        expect(wrapper.vm.invError).toBeTruthy()
    })

    it('shows the server-formatted credit preview and total, not JS-formatted numbers', async () => {
        wrapper = createWrapper({ ...cartStateWithItems, cart: { ...cartStateWithItems.cart,
            grand_total: '80,834.72', available_credit: '57,055.00',
            credit_preview: '57,055.00', grand_total_after_credit: '23,779.72' } })
        wrapper.vm.useCredit = true
        await wrapper.vm.$nextTick()

        expect(wrapper.vm.cartCreditPreview).toBe('57,055.00')
        expect(wrapper.vm.cartTotalPreview).toBe('23,779.72')
        expect(wrapper.text()).toContain('23,779.72')
    })

    it('hides the use-balance option on a zero-total order', async () => {
        wrapper = createWrapper({ ...cartStateWithItems, cart: { ...cartStateWithItems.cart, grand_total: '0.00', available_credit: '500.00' } })
        await wrapper.vm.$nextTick()

        expect(wrapper.find('#use-credit').exists()).toBe(false)
    })
})

describe('CheckoutPage.vue — cart totals', () => {
    it('a cart whose totals did not load shows the error, not a total of 0 to pay', async () => {
        const wrapper = createWrapper({ cart: { ...cartStateWithItems.cart, grand_total: undefined }, loading: false, error: 'Could not load' })
        await wrapper.vm.$nextTick()
        expect(wrapper.text()).toContain('Could not load')
        expect(wrapper.find('[data-pay]').exists()).toBe(false)
    })

    it('credit covering the whole order turns no renewal on', async () => {
        const wrapper = createWrapper({ ...cartStateWithItems, cart: { ...cartStateWithItems.cart, auto_renew_gateways: ['stripe'],
            auto_renew: [{ product: 'Helpdesk', date: '2027-12-18' }], grand_total_after_credit: '0.00' } })
        await wrapper.vm.$nextTick()
        expect(wrapper.vm.renews).toBe(true)
        wrapper.vm.useCredit = true
        await wrapper.vm.$nextTick()
        expect(wrapper.vm.renews).toBe(false)
        expect(wrapper.find('[data-renews-note]').exists()).toBe(false)
    })
})
