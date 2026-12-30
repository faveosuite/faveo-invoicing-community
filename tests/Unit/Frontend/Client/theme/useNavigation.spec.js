import { mount } from '@vue/test-utils'
import { createRouter, createMemoryHistory } from 'vue-router'
import { createTestingPinia } from '@pinia/testing'
import { useNavigation } from '@/themes/client/composables/useNavigation.js'

// Renders nothing; hands the composable's result to the test
let nav
const Probe = { setup() { nav = useNavigation(); return () => null } }

async function at(path, user = { id: 1 }) {
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:p(.*)*', component: { render: () => null } }] })
    router.push(path)
    await router.isReady()
    mount(Probe, { global: { plugins: [router, createTestingPinia({ initialState: { auth: { user } }, createSpy: jest.fn })] } })
    return nav
}
const activeKeys = (items) => items.filter(i => i.active?.()).map(i => i.key)

describe('useNavigation', () => {
    it('marks the owning account link active on list and detail pages', async () => {
        expect(activeKeys((await at('/my-orders')).accountLinks.value)).toEqual(['orders'])
        expect(activeKeys((await at('/my-order/5')).accountLinks.value)).toEqual(['orders'])
        expect(activeKeys((await at('/my-invoice/9')).accountLinks.value)).toEqual(['invoices'])
        expect(activeKeys((await at('/my-profile/2fa')).accountLinks.value)).toEqual(['settings'])
    })

    it('knows account pages from storefront pages', async () => {
        expect((await at('/client-dashboard')).isAccountPage.value).toBe(true)
        expect((await at('/store')).isAccountPage.value).toBe(false)
        expect((await at('/my-orders-archive')).isAccountPage.value).toBe(false)
    })

    it('has no account links for a guest', async () => {
        const guest = await at('/my-orders', null)
        expect(guest.accountLinks.value).toEqual([])
        expect(guest.isAccountPage.value).toBe(false)
    })

    it('feeds the profile tabs from the same list', async () => {
        const { profileLinks } = await at('/my-profile/change-password')
        expect(profileLinks.map(l => l.link.to)).toEqual(['/my-profile', '/my-profile/change-password', '/my-profile/2fa'])
        expect(activeKeys(profileLinks)).toEqual(['password'])
    })
})
