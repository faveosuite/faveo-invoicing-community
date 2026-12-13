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
