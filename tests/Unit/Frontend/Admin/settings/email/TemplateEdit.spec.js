jest.mock('@/helpers/extraLogics', () => ({ lang: (key) => key, getIdFromUrl: jest.fn(() => 0) }))
jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
jest.mock('@/helpers/formUtils.js', () => ({ validateForm: jest.fn(() => Promise.resolve(true)), scrollToFirstError: jest.fn() }))
jest.mock('vue-router', () => ({ useRouter: () => ({ push: jest.fn() }), useRoute: () => ({ params: { id: '7', setId: '2' }, query: {} }) }))
jest.mock('@/validations/admin/emailValidations', () => ({ templateEditSchema: {} }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { successHandler, errorHandler } from '@/helpers/responseHandler'
import TemplateEdit from '@/pages/admin/settings/email/TemplateEdit.vue'

const STUBS = ['AppAlert', 'TextField', 'TinyMCE', 'action-button', 'loader']

describe('TemplateEdit.vue', () => {
    let wrapper

    beforeEach(async () => {
        globalThis.mockHttp.onGet('/notify/templates/7').reply(200, {
            data: {
                template: { id: 7, subject: 'Willkommen', content: '<p>Hallo</p>', reply_to: '', set_id: 2, template: 'welcome_mail' },
                set: { id: 2, name: 'German', template_language: 'de' },
                shortcodes: [{ shortcode: '{{name}}', desc_lang_key: 'message.shortcode_name' }],
                default: { subject: 'Welcome', content: '<p>Hello</p>' },
            },
        })
        globalThis.mockHttp.onPatch('/notify/templates/7').reply(200, { message: 'Saved' })
        wrapper = mount(TemplateEdit, { global: { plugins: [createTestingPinia()], stubs: STUBS } })
        await flushPromises()
    })

    it('shows the set and the shortcodes with their descriptions', () => {
        expect(wrapper.find('.card-title').text()).toContain('German · de')
        expect(wrapper.text()).toContain('{{name}}')
        expect(wrapper.text()).toContain('message.shortcode_name')
    })

    it('resets subject and content to the default text', () => {
        wrapper.vm.resetToDefault()
        expect(wrapper.vm.form.subject).toBe('Welcome')
        expect(wrapper.vm.form.content).toBe('<p>Hello</p>')
    })

    it('saves subject, reply-to and content', async () => {
        await wrapper.vm.save()
        await flushPromises()

        expect(JSON.parse(globalThis.mockHttp.history.patch[0].data)).toEqual({ subject: 'Willkommen', reply_to: '', content: '<p>Hallo</p>' })
        expect(successHandler).toHaveBeenCalled()
    })

    it('reports a failed load', async () => {
        globalThis.mockHttp.onGet('/notify/templates/7').reply(500)
        mount(TemplateEdit, { global: { plugins: [createTestingPinia()], stubs: STUBS } })
        await flushPromises()
        expect(errorHandler).toHaveBeenCalled()
    })
})
