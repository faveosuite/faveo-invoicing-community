jest.mock('@/helpers/responseHandler.js', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
jest.mock('vue-router', () => ({ onBeforeRouteLeave: jest.fn() }))

import { mount, flushPromises } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import PortalBranding from '@/pages/admin/settings/portal/PortalBranding.vue'
import PortalAsset from '@/pages/admin/settings/portal/PortalAsset.vue'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'

const mountPage = async () => {
    const wrapper = mount(PortalBranding, { global: {
        plugins: [createTestingPinia()],
        stubs: ['AppAlert', 'loader', 'action-button', 'Switch', 'Tooltip', 'TextField', 'ImageUpload', 'IconPicker'],
    } })
    await flushPromises()
    return wrapper
}

describe('PortalBranding.vue', () => {
    beforeEach(() => {
        globalThis.mockHttp.onGet('/portal-branding/brand').reply(200, { data: { title: 'ABC', client_brand_color: '#123abc', logo: 'https://cdn/l.png', admin_logo: 'https://x/default.png', fav_icon: 'https://x/fav.png',
            custom: { logo: true, 'admin-logo': false, 'fav-icon': false } } })
        globalThis.mockHttp.onGet('/portal-branding/login').reply(200, { data: { show: true, form_position: 'right', title: '', description: '', tagline: '', image: null } })
        globalThis.mockHttp.onGet('/portal-branding/home').reply(200, { data: { show: false, title: 'Hi', subtitle: '', image: null, quote_show: false, plans_title: 'Our plans' } })
    })
    afterEach(() => { globalThis.mockHttp.reset(); jest.clearAllMocks() })

    it('loads all three parts; only uploaded logos offer "Use default"', async () => {
        const wrapper = await mountPage()
        expect(wrapper.vm.state.brand).toEqual({ title: 'ABC', client_brand_color: '#123abc' })
        const box = key => wrapper.find(`[data-asset="${key}"] input[type="checkbox"]`).element
        expect(box('logo').checked).toBe(false)                                            // own logo uploaded
        expect([box('admin-logo').checked, box('admin-logo').disabled]).toEqual([true, true]) // default, nothing to go back to
        expect(wrapper.find('[data-asset="admin-logo"] image-upload-stub').attributes('value')).toContain('/images/faveo_invoicing.png') // the built-in default
        expect(wrapper.vm.dirty).toBe(false)
    })

    it('the preview follows the tab and the unsaved settings', async () => {
        const wrapper = await mountPage()
        await wrapper.findAll('.nav-link')[2].trigger('click')
        expect(wrapper.vm.view).toBe('home')
        expect(wrapper.find('[data-view="home"]').text()).toContain('message.portal_preview_home_off') // home page is off

        wrapper.vm.state.home.show = true
        wrapper.vm.state.home.title = 'Licenses for teams'
        await flushPromises()
        expect(wrapper.find('[data-view="home"]').text()).toContain('Licenses for teams')
    })

    it('tracks unsaved changes and Discard puts the saved values back', async () => {
        const wrapper = await mountPage()
        await wrapper.find('[data-asset="logo"] input[type="checkbox"]').setValue(true) // Use default
        expect(wrapper.vm.dirty).toBe(true)
        expect(wrapper.text()).toContain('message.unsaved_changes')

        wrapper.vm.discard()
        await flushPromises()
        expect(wrapper.vm.dirty).toBe(false)
        expect(wrapper.vm.state.images.logo.custom).toBe(true)
    })

    it('one Save sends each part its own fields and default flags', async () => {
        globalThis.mockHttp.onPost(/portal-branding/).reply(200, { message: 'ok' })
        const wrapper = await mountPage()
        await wrapper.vm.save()
        await flushPromises()

        const sent = Object.fromEntries(globalThis.mockHttp.history.post.map(r => [r.url, Object.fromEntries(r.data.entries())]))
        expect(sent['/portal-branding/brand']).toMatchObject({ title: 'ABC', client_brand_color: '#123abc', defaultclientlogo: '0', defaultlogo: '1', defaulticon: '1' })
        expect(sent['/portal-branding/login']).toMatchObject({ show: '1', form_position: 'right', use_default_image: '1' })
        expect(sent['/portal-branding/home']).toMatchObject({ show: '0', title: 'Hi', plans_title: 'Our plans', plans_show: '1', quote_show: '0', account_text: '' })
        expect(sent['/portal-branding/home']).not.toHaveProperty('form_position')
        expect(successHandler).toHaveBeenCalledTimes(1)
    })

    it('a refused part shows its error on its own field and no success', async () => {
        globalThis.mockHttp.onPost('/portal-branding/brand').reply(412, { message: { client_brand_color: 'bad' } })
        globalThis.mockHttp.onPost(/portal-branding\/(login|home)/).reply(200, { message: 'ok' })
        errorHandler.mockImplementation((e, c, { setErrors }) => setErrors(e.response.data.message))
        const wrapper = await mountPage()
        await wrapper.vm.save()
        await flushPromises()
        expect(wrapper.find('text-field-stub[name="client_brand_color"]').attributes('error')).toBe('bad')
        expect(successHandler).not.toHaveBeenCalled()
    })

    it('home page cards: each can be switched off or reworded, and the preview follows', async () => {
        const wrapper = await mountPage()
        await wrapper.findAll('.nav-link')[2].trigger('click')
        wrapper.vm.state.home.show = true
        await flushPromises()
        const preview = () => wrapper.find('[data-view="home"]').text()
        expect(preview()).toContain('Our plans')
        expect(preview()).not.toContain('message.home_quote_title') // switched off
        expect(wrapper.find('[data-card="quote"] fieldset').attributes('disabled')).toBeDefined()

        wrapper.vm.state.home.quote_show = true
        wrapper.vm.state.home.account_title = 'Sign in'
        await flushPromises()
        expect(preview()).toContain('message.home_quote_title')
        expect(preview()).toContain('Sign in')
    })

    it('an image picked (and cropped) in the usual picker is previewed, then sent on Save with its name', async () => {
        globalThis.mockHttp.onPost(/portal-branding/).reply(200, { message: 'ok' })
        const wrapper = await mountPage()
        const banner = wrapper.findAllComponents(PortalAsset).find(a => a.props('name') === 'login')
        banner.findComponent({ name: 'ImageUpload' }).props('onChange')({ image: 'data:image/png;base64,AAA', file: new Blob(['x'], { type: 'image/png' }), name: 'banner.png' })
        await flushPromises()
        expect(wrapper.vm.dirty).toBe(true)
        expect(wrapper.find('[data-view="login"] img[src="data:image/png;base64,AAA"]').exists()).toBe(true)

        await wrapper.vm.save()
        await flushPromises()
        const sent = globalThis.mockHttp.history.post.find(r => r.url === '/portal-branding/login').data
        expect(sent.get('image').name).toBe('banner.png')
        expect(sent.get('use_default_image')).toBe('0')
    })

    it('ticking "Use default" shows the default; unticking brings the own image back', async () => {
        const wrapper = await mountPage()
        const box = () => wrapper.find('[data-asset="logo"] input[type="checkbox"]')
        await box().setValue(true)
        expect(wrapper.vm.state.images.logo.custom).toBe(false)
        expect(wrapper.find('[data-view="login"] img[src="https://cdn/l.png"]').exists()).toBe(false)

        await box().setValue(false)
        expect(wrapper.vm.state.images.logo).toMatchObject({ custom: true, url: 'https://cdn/l.png' })
        expect(wrapper.vm.dirty).toBe(false) // back to exactly what was saved
    })

    it('home page cards are one line each; a click opens one to edit, and a refused card opens itself', async () => {
        const wrapper = await mountPage()
        await wrapper.findAll('.nav-link')[2].trigger('click') // Home page tab
        const body = key => wrapper.find(`#card-${key}-body`)
        expect(['plans', 'quote', 'account'].every(k => body(k).isVisible() === false)).toBe(true)
        expect(wrapper.find('[data-card="plans"]').text()).toContain('Our plans') // its own title on the line

        await wrapper.find('[data-card="quote"] button[aria-expanded]').trigger('click')
        expect(body('quote').isVisible()).toBe(true)
        await wrapper.find('[data-card="account"] button[aria-expanded]').trigger('click')
        expect([body('quote').isVisible(), body('account').isVisible()]).toEqual([false, true]) // one at a time

        globalThis.mockHttp.onPost('/portal-branding/home').reply(412, { message: { plans_url: 'bad link' } })
        globalThis.mockHttp.onPost(/portal-branding\/(brand|login)/).reply(200, { message: 'ok' })
        errorHandler.mockImplementation((e, c, { setErrors }) => setErrors(e.response.data.message))
        await wrapper.vm.save()
        await flushPromises()
        expect(body('plans').isVisible()).toBe(true)
        expect(wrapper.find('[data-card="plans"]').classes()).toContain('border-danger')
    })

    it('a refused image is shown in the page alert, as it has no field of its own', async () => {
        globalThis.mockHttp.onPost(/portal-branding/).reply(412, { message: { logo: 'too big' } })
        const wrapper = await mountPage()
        errorHandler.mockImplementation(() => {})
        await wrapper.vm.save()
        expect(errorHandler.mock.calls[0][2].excludeFields).toEqual(expect.arrayContaining(['image', 'logo', 'admin-logo', 'fav-icon']))
    })
})
