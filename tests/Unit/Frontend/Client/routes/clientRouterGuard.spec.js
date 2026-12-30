let mockAuthenticated = false
jest.mock('@/core/stores/auth', () => ({ useAuthStore: () => ({ isAuthenticated: mockAuthenticated }) }))

// Capture the beforeEach guard clientRouter.js registers, so it can be called directly.
// Stored on globalThis: the import below runs before any local binding would exist.
jest.mock('vue-router', () => {
    const actual = jest.requireActual('vue-router')
    return {
        ...actual,
        createRouter: opts => {
            const router = actual.createRouter(opts)
            const add = router.beforeEach.bind(router)
            router.beforeEach = fn => { globalThis.clientRouterGuard = fn; return add(fn) }
            return router
        },
    }
})

import router from '@/routes/client/clientRouter.js'

/** Where the guard sends a navigation to `path`: a redirect target, or true to let it through. */
const guard = path => globalThis.clientRouterGuard(router.resolve(path))

describe('client router guard', () => {
    it('sends guests from protected pages to login, keeping where they were going', () => {
        mockAuthenticated = false
        expect(guard('/client-dashboard')).toEqual({ path: '/login', query: { redirect: '/client-dashboard' } })
    })

    it('lets guests open guest-only and public pages', () => {
        mockAuthenticated = false
        expect(guard('/login')).toBe(true)
        expect(guard('/404')).toBe(true)
    })

    it('sends signed-in users away from guest-only pages', () => {
        mockAuthenticated = true
        expect(guard('/login')).toEqual({ path: '/client-dashboard' })
    })

    it('lets signed-in users open protected pages', () => {
        mockAuthenticated = true
        expect(guard('/client-dashboard')).toBe(true)
    })

    it('sends signed-in clients without billing details to account setup first', () => {
        mockAuthenticated = true
        document.body.innerHTML = '<div id="app-client" data-needs-setup="true"></div>'
        expect(guard('/client-dashboard')).toEqual({ path: '/account-setup' })
        expect(guard('/checkout')).toEqual({ path: '/account-setup' })
        expect(guard('/account-setup')).toBe(true)
        expect(guard('/store')).toBe(true) // public pages stay open
        document.body.innerHTML = ''
    })
})

describe('client router scrolling', () => {
    it('opens a new page at the top and goes Back to where the user was', async () => {
        // jsdom has no scrollRestoration; the router keeps positions only when it is manual, as in browsers
        globalThis.history.scrollRestoration = 'manual'
        document.body.innerHTML = '<main id="main-content"></main>'
        const main = document.getElementById('main-content')
        const settle = () => new Promise(r => setTimeout(r, 50))
        jest.spyOn(window, 'scrollTo').mockImplementation(() => {})

        await router.push('/404')
        await settle()
        main.scrollTop = 420
        await router.push('/403')
        await settle()
        expect(main.scrollTop).toBe(0)

        main.scrollTop = 90
        await router.push('/403?tab=2') // same page: stay put
        await settle()
        expect(main.scrollTop).toBe(90)

        router.go(-2)
        await settle()
        expect(router.currentRoute.value.path).toBe('/404')
        expect(main.scrollTop).toBe(420)
        document.body.innerHTML = ''
    })
})
