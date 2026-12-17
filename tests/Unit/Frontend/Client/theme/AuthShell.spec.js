import { mount, flushPromises } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { createRouter, createMemoryHistory } from 'vue-router'
import AuthShell from '@/themes/client/layouts/AuthShell.vue'

// Brand panel settings come from client.blade's data-auth-brand; empty values fall back to defaults.
async function mountShell(brand) {
    const attr = brand === undefined ? '' : ` data-auth-brand='${JSON.stringify(brand)}'`
    document.body.innerHTML = `<div id="app-client" data-base-url="https://x.test"${attr}></div>`
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { template: '<div/>' } }] })
    await router.push('/')
    const wrapper = mount(AuthShell, {
        global: { plugins: [createTestingPinia(), router], stubs: { Logo: true, FooterBar: true, 'mat-icon': true } },
    })
    await flushPromises()
    return wrapper
}

describe('AuthShell brand panel', () => {
    it('uses the translated defaults and built-in image when nothing is saved', async () => {
        const w = await mountShell()
        expect(w.find('aside').text()).toContain('message.auth_brand_title')
        expect(w.find('aside img').attributes('src')).toContain('/images/auth-brand.svg')
    })

    it('falls back to the translated tagline when none is set', async () => {
        const w = await mountShell({ show: true, title: '', description: '', tagline: '', image: null })
        expect(w.findAll('aside p').map(p => p.text())).toEqual(['message.auth_brand_title', 'message.auth_brand_description', 'message.auth_brand_tagline'])
    })

    it('names the site in the page heading ("Log in to :app")', async () => {
        document.body.innerHTML = `<div id="app-client" data-base-url="https://x.test" data-app-title="Acme Billing"></div>`
        const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', meta: { titleKey: 'message.login_heading' }, component: { template: '<div/>' } }] })
        await router.push('/')
        const w = mount(AuthShell, { global: { plugins: [createTestingPinia(), router], stubs: { Logo: true, FooterBar: true, 'mat-icon': true },
            mocks: { __: (key, rep) => key + (rep?.app ? ':' + rep.app : '') } } })
        await flushPromises()
        expect(w.find('h1').text()).toBe('message.login_heading:Acme Billing')
    })

    it('uses saved text and image, falling back per empty field', async () => {
        const w = await mountShell({ show: true, title: 'Custom title', description: '', tagline: 'My tagline', image: 'https://cdn.test/b.png' })
        const panel = w.find('aside').text()
        expect(panel).toContain('Custom title')
        expect(panel).toContain('message.auth_brand_description')
        expect(panel).toContain('My tagline')
        expect(w.find('aside img').attributes('src')).toBe('https://cdn.test/b.png')
    })

    it('hides the panel and lets the form take the whole width when switched off', async () => {
        const w = await mountShell({ show: false })
        expect(w.find('aside').exists()).toBe(false)
        expect(w.find('main').classes()).toContain('lg:w-full')
    })
})

describe('AuthShell pictures', () => {
    afterEach(() => jest.useRealTimers())

    it('takes turns between the two built-in pictures, and a dot picks one and stops it', async () => {
        // Only the slideshow's interval is faked: mounting still waits on real timers
        jest.useFakeTimers({ doNotFake: ['setTimeout', 'setImmediate', 'nextTick', 'queueMicrotask'] })
        const w = await mountShell()
        const shown = () => w.findAll('aside img').findIndex(i => i.classes().includes('opacity-100'))
        expect(w.findAll('aside img').map(i => i.attributes('src').split('/').pop())).toEqual(['auth-brand.svg', 'auth-brand-2.svg'])
        expect(shown()).toBe(0)
        jest.advanceTimersByTime(6000)
        await w.vm.$nextTick()
        expect(shown()).toBe(1)

        await w.findAll('aside button')[0].trigger('click')
        jest.advanceTimersByTime(12000)
        await w.vm.$nextTick()
        expect(shown()).toBe(0) // stays on the one picked
    })

    it("shows only the admin's own image, with no dots", async () => {
        const w = await mountShell({ show: true, title: '', description: '', tagline: '', image: 'https://cdn.test/b.png' })
        expect(w.findAll('aside img').map(i => i.attributes('src'))).toEqual(['https://cdn.test/b.png'])
        expect(w.findAll('aside button')).toHaveLength(0)
    })
})
