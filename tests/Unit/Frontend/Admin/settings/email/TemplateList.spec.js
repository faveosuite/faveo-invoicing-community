jest.mock('@/helpers/extraLogics', () => ({ lang: (key) => key, getIdFromUrl: jest.fn(() => 0) }))
jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
jest.mock('vue-router', () => ({
    useRouter: () => ({ push: jest.fn() }),
    useRoute: () => ({ params: { setId: '4' }, query: {} }),
    RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' },
}))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import TemplateList from '@/pages/admin/settings/email/TemplateList.vue'

const CATEGORIES = [
    { category: 'account', lang_key: 'message.cat_account', desc_lang_key: 'x', templates: [{ id: 10, template: 'welcome_mail', subject: 'Welcome', desc_lang_key: 'message.d1' }] },
    { category: 'payments', lang_key: 'message.cat_payments', desc_lang_key: 'x', templates: [{ id: 11, template: 'plugin_mail', subject: 'Plugin subject', desc_lang_key: 'message.d2' }] },
]

describe('TemplateList.vue', () => {
    let wrapper

    beforeEach(async () => {
        globalThis.mockHttp.onGet('/notify/templates').reply(200, { data: CATEGORIES })
        wrapper = mount(TemplateList, { global: { plugins: [createTestingPinia()], stubs: ['AppAlert', 'loader'] } })
        await flushPromises()
    })

    it('loads the templates of the set in the route', () => {
        expect(globalThis.mockHttp.history.get[0].params).toEqual({ set_id: '4' })
    })

    it('shows one tab per category and the first category\'s templates', () => {
        expect(wrapper.findAll('.nav-link').map(a => a.text())).toEqual(['message.cat_account', 'message.cat_payments'])
        expect(wrapper.find('tbody a').attributes('href')).toBe('/settings/email/template-sets/4/templates/10/edit')
    })

    it('switches category on tab click and falls back to the subject for unnamed templates', async () => {
        await wrapper.findAll('.nav-link')[1].trigger('click')
        // __() returns the key in tests, so an untranslated name shows the subject
        expect(wrapper.find('tbody td').text()).toBe('Plugin subject')
    })

})
