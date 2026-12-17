jest.mock('@/helpers/extraLogics', () => ({ lang: (key) => key, getIdFromUrl: jest.fn(() => 0) }))
jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
const mockRoute = { params: {}, query: {} }
const mockReplace = jest.fn()
jest.mock('vue-router', () => ({
    useRouter: () => ({ push: jest.fn(), replace: mockReplace }),
    useRoute: () => mockRoute,
    RouterLink: { template: '<a><slot /></a>' },
}))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { successHandler } from '@/helpers/responseHandler'
import Templates from '@/pages/admin/settings/email/Templates.vue'

const mountPage = () => mount(Templates, {
    global: {
        plugins: [createTestingPinia()],
        stubs: ['EmailLayout', 'AppAlert', 'DataTable', 'AppModal', 'TextField', 'DynamicSelect', 'DeleteModal', 'action-button'],
    },
})

describe('Templates.vue (template sets)', () => {
    beforeEach(() => {
        globalThis.mockHttp.onGet('/notify/template-sets/options').reply(200, {
            data: {
                languages: [{ locale: 'de', name: 'German ' }],
                sets: [{ id: 1, name: 'Default', template_language: 'en' }, { id: 2, name: 'German', template_language: 'de' }],
            },
        })
        globalThis.mockHttp.onPost('/notify/template-sets').reply(200, { message: 'ok', data: { id: 3 } })
        globalThis.mockHttp.onPatch('/notify/template-sets/2/change-status').reply(200, { message: 'ok' })
    })

    it('shows template sets first; the layout loads only when its tab is opened', async () => {
        const wrapper = mountPage()
        expect(wrapper.findAll('.nav-link')).toHaveLength(2)
        expect(wrapper.find('email-layout-stub').exists()).toBe(false)
        await wrapper.findAll('.nav-link')[1].trigger('click')
        expect(mockReplace).toHaveBeenCalledWith({ query: { tab: 'layout' } })
        expect(wrapper.find('email-layout-stub').exists()).toBe(true)
    })

    it('opens straight on the layout from ?tab=layout (old layout links)', () => {
        mockRoute.query = { tab: 'layout' }
        const wrapper = mountPage()
        mockRoute.query = {}
        expect(wrapper.find('.nav-link.active').text()).toContain('message.email_layout')
        expect(wrapper.find('email-layout-stub').exists()).toBe(true)
    })

    it('points the table at the template sets endpoint', () => {
        const wrapper = mountPage()
        expect(wrapper.findComponent({ name: 'DataTable' }).attributes('url')).toBe('/notify/template-sets')
    })

    it('loads the form options when creating, defaulting the copy to the first set', async () => {
        const wrapper = mountPage()
        await wrapper.vm.openCreate()
        await flushPromises()

        expect(wrapper.vm.options.languages).toEqual([{ id: 'de', name: 'German (de)' }])
        expect(wrapper.vm.form.parent).toEqual({ id: 1, name: 'Default (en)' })
    })

    it('creates a set from name, language and parent', async () => {
        const wrapper = mountPage()
        await wrapper.vm.openCreate()
        await flushPromises()
        wrapper.vm.form.name = 'German informal'
        wrapper.vm.form.language = { id: 'de', name: 'German (de)' }

        await wrapper.vm.createSet()
        await flushPromises()

        expect(JSON.parse(globalThis.mockHttp.history.post[0].data))
            .toEqual({ name: 'German informal', template_language: 'de', parent_template_set: 1 })
        expect(successHandler).toHaveBeenCalled()
        expect(wrapper.vm.creating).toBe(false)
    })

    it('toggles a set through change-status', async () => {
        const wrapper = mountPage()
        await wrapper.vm.toggle({ id: 2, active: true })
        await flushPromises()

        expect(globalThis.mockHttp.history.patch[0].url).toBe('/notify/template-sets/2/change-status')
    })
})
