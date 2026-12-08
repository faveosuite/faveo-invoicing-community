jest.mock('@/helpers/extraLogics', () => ({ lang: (key) => key, getIdFromUrl: jest.fn(() => 0), boolean: (v) => !!v }))
jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { successHandler, errorHandler } from '@/helpers/responseHandler'
import EmailLayout from '@/pages/admin/settings/email/EmailLayout.vue'

describe('EmailLayout.vue', () => {
    let wrapper

    beforeEach(async () => {
        jest.useFakeTimers()
        globalThis.mockHttp.onGet('/settings/email-layout').reply(200, { data: { email_brand_color: '#112233', email_custom_layout: null } })
        globalThis.mockHttp.onPost('/settings/email-layout/preview').reply(200, { data: { html: '<p>preview</p>' } })
        wrapper = mount(EmailLayout, {
            global: { plugins: [createTestingPinia()], stubs: { AppAlert: true, loader: true, 'action-button': true } },
        })
        await flushPromises()
    })

    afterEach(() => jest.useRealTimers())

    const preview = async () => {
        jest.advanceTimersByTime(400)
        await flushPromises()
    }

    it('loads the saved layout and shows its preview', async () => {
        await preview()
        expect(wrapper.find('#email-brand-color').element.value).toBe('#112233')
        expect(wrapper.find('iframe').attributes('srcdoc')).toBe('<p>preview</p>')
        expect(wrapper.find('iframe').attributes('sandbox')).toBe('')
    })

    it('previews what is typed, before saving', async () => {
        await preview()
        await wrapper.find('#email-custom-layout').setValue('<main>{{body}}</main>')
        await preview()
        const sent = JSON.parse(globalThis.mockHttp.history.post.at(-1).data)
        expect(sent.email_custom_layout).toBe('<main>{{body}}</main>')
        expect(globalThis.mockHttp.history.patch).toHaveLength(0)
    })

    it('saves the form', async () => {
        globalThis.mockHttp.onPatch('/settings/email-layout').reply(200, { message: 'ok' })
        await wrapper.vm.save()
        await flushPromises()
        expect(JSON.parse(globalThis.mockHttp.history.patch[0].data)).toEqual({ email_brand_color: '#112233', email_custom_layout: '' })
        expect(successHandler).toHaveBeenCalled()
    })

    it('shows the error when saving fails', async () => {
        globalThis.mockHttp.onPatch('/settings/email-layout').reply(412, { message: 'bad' })
        await wrapper.vm.save()
        await flushPromises()
        expect(errorHandler).toHaveBeenCalled()
    })
})
