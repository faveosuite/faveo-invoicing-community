jest.mock('@/helpers/extraLogics', () => ({ lang: (key) => key, getIdFromUrl: jest.fn(() => 0), boolean: (v) => !!v, getSubStringValue: (v) => v }))
jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
jest.mock('vue-router', () => ({ onBeforeRouteLeave: jest.fn() }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { onBeforeRouteLeave } from 'vue-router'
import { successHandler, errorHandler } from '@/helpers/responseHandler'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import EmailLayout from '@/pages/admin/settings/email/EmailLayout.vue'

const SAVED = { email_style: 'light', email_brand_color: '#112233', email_footer_text: null, email_custom_layout: null }

const mountPage = async (data = SAVED) => {
    globalThis.mockHttp.onGet('/settings/email-layout').reply(200, { data })
    const w = mount(EmailLayout, {
        attachTo: document.body,
        global: {
            plugins: [createTestingPinia()],
            components: { TextField },
            stubs: { AppAlert: true, loader: true, 'action-button': true, ToolTip: true, DynamicSelect: { props: ['value', 'onChange', 'elements'], template: '<div class="style-select" />' } },
        },
    })
    await flushPromises()
    return w
}

describe('EmailLayout.vue', () => {
    let wrapper

    beforeEach(async () => {
        jest.useFakeTimers()
        globalThis.mockHttp.onPost('/settings/email-layout/preview').reply(200, { data: { html: '<p>preview</p>' } })
        wrapper = await mountPage()
    })

    afterEach(() => {
        wrapper.unmount()
        jest.useRealTimers()
    })

    const preview = async () => {
        jest.advanceTimersByTime(400)
        await flushPromises()
    }
    const select = () => wrapper.findComponent('.style-select')
    const pick = async (id) => {
        select().props('onChange')({ id })
        await flushPromises()
    }
    const field = (name) => wrapper.find(`[name="${name}"]`)
    const lastPost = () => JSON.parse(globalThis.mockHttp.history.post.at(-1).data)

    it('loads the saved design and colour into the shared form fields, and shows the preview without any change', () => {
        expect(select().props('value')).toEqual({ id: 'light', name: 'message.email_style_light' })
        expect(select().props('elements').map(o => o.id)).toEqual(['plain', 'light', 'dark', 'custom'])
        expect(wrapper.text()).toContain('message.email_style_light_help')
        expect(field('email_brand_color').element.value).toBe('#112233')
        expect(wrapper.find('iframe').attributes('srcdoc')).toBe('<p>preview</p>')
        expect(wrapper.find('iframe').attributes('sandbox')).toBe('')
    })

    it('previews another design before saving', async () => {
        await pick('dark')
        await field('email_footer_text').setValue('12 High Street')
        await preview()
        expect(lastPost()).toMatchObject({ email_style: 'dark', email_footer_text: '12 High Street' })
        expect(globalThis.mockHttp.history.patch).toHaveLength(0)
    })

    it('the colour picker and the text field stay in step', async () => {
        await wrapper.find('input[type="color"]').setValue('#445566')
        expect(field('email_brand_color').element.value).toBe('#445566')
    })

    it('shows the custom HTML box only for custom, starting valid, and keeps the HTML when switching away', async () => {
        expect(field('email_custom_layout').exists()).toBe(false)
        await pick('custom')
        expect(field('email_custom_layout').element.value).toContain('{{body}}')
        await field('email_custom_layout').setValue('<main>{{body}}</main>')
        await pick('light')
        await pick('custom')
        expect(field('email_custom_layout').element.value).toBe('<main>{{body}}</main>')
    })

    it('opens on custom HTML when it is saved', async () => {
        const custom = await mountPage({ ...SAVED, email_style: 'custom', email_custom_layout: '<main>{{body}}</main>' })
        expect(custom.find('[name="email_custom_layout"]').element.value).toBe('<main>{{body}}</main>')
        custom.unmount()
    })

    it('shows the field errors, skips the preview and does not save while invalid', async () => {
        Element.prototype.scrollIntoView = jest.fn() // jsdom has none; validateForm scrolls to the first error
        await pick('custom')
        await field('email_custom_layout').setValue('<main></main>')
        await field('email_brand_color').setValue('blue')
        const posts = globalThis.mockHttp.history.post.length
        await preview()
        expect(globalThis.mockHttp.history.post).toHaveLength(posts)
        await wrapper.vm.save()
        await flushPromises()
        expect(wrapper.findAll('.invalid-feedback').map(e => e.text())).toEqual(['message.email_custom_layout_needs_body', 'message.email_color_invalid'])
        expect(globalThis.mockHttp.history.patch).toHaveLength(0)
    })

    it('saves, then clears the unsaved-changes marker', async () => {
        globalThis.mockHttp.onPatch('/settings/email-layout').reply(200, { message: 'ok' })
        expect(wrapper.text()).not.toContain('message.email_layout_unsaved')
        await pick('plain')
        expect(wrapper.text()).toContain('message.email_layout_unsaved')
        await wrapper.vm.save()
        await flushPromises()
        expect(JSON.parse(globalThis.mockHttp.history.patch[0].data)).toEqual({ email_style: 'plain', email_brand_color: '#112233', email_footer_text: '', email_custom_layout: '' })
        expect(successHandler).toHaveBeenCalled()
        expect(wrapper.text()).not.toContain('message.email_layout_unsaved')
    })

    it('asks before leaving with unsaved changes', async () => {
        const guard = onBeforeRouteLeave.mock.calls.at(-1)[0]
        expect(guard()).toBe(true)
        await pick('dark')
        globalThis.confirm = jest.fn(() => false)
        expect(guard()).toBe(false)
    })

    it('shows the error when saving fails', async () => {
        globalThis.mockHttp.onPatch('/settings/email-layout').reply(412, { message: 'bad' })
        await wrapper.vm.save()
        await flushPromises()
        expect(errorHandler).toHaveBeenCalled()
    })
})
