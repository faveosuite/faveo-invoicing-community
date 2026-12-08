jest.mock('@/helpers/extraLogics', () => ({ lang: (key) => key, getIdFromUrl: jest.fn(() => 0), boolean: (v) => !!v }))
jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { successHandler, errorHandler } from '@/helpers/responseHandler'
import Alerts from '@/pages/admin/settings/email/Alerts.vue'

const categories = () => [
    { category: 'payments', lang_key: 'message.cat_payments', alerts: [
        { id: 3, template: 'payment_receipt', subject: 'Paid', desc_lang_key: 'message.d1', audience: 'customer', active: true },
        { id: 4, template: 'admin_payment_alert', subject: 'Paid', desc_lang_key: 'message.d2', audience: 'admin', active: true },
    ] },
    { category: 'contact', lang_key: 'message.cat_contact', alerts: [
        { id: 5, template: 'contact_us', subject: 'Contact', desc_lang_key: 'message.d3', audience: 'admin', active: false },
    ] },
]

describe('Alerts.vue', () => {
    let wrapper

    beforeEach(async () => {
        globalThis.mockHttp.onGet('/notify/alerts').reply(200, { data: categories() })
        wrapper = mount(Alerts, {
            global: { plugins: [createTestingPinia()], stubs: { AppAlert: true, loader: true, Switch: true, 'action-button': true } },
        })
        await flushPromises()
    })

    const boxes = () => wrapper.findAll('input[type="checkbox"]')

    it('shows one checkbox per email with who receives it and its description', () => {
        expect(boxes().map(b => b.element.checked)).toEqual([true, true, false])
        expect(wrapper.findAll('.badge').map(b => b.text())).toEqual(['message.alert_client', 'message.audience_admin', 'message.audience_admin'])
        expect(wrapper.text()).toContain('message.d1')
    })

    it('a group can be collapsed', async () => {
        await wrapper.find('button[aria-expanded]').trigger('click')
        expect(boxes()).toHaveLength(1)
    })

    it('the group switch turns all its emails on or off', () => {
        const [cat] = wrapper.vm.categories
        wrapper.vm.setGroup(cat, false)
        expect(cat.alerts.map(a => a.active)).toEqual([false, false])
        expect(wrapper.vm.groupOn(cat)).toBe(false)
        wrapper.vm.setGroup(cat, true)
        expect(cat.alerts.map(a => a.active)).toEqual([true, true])
    })

    it('a required email is marked and can not be switched off', async () => {
        const [cat] = wrapper.vm.categories
        cat.alerts[0].required = true
        await flushPromises()
        expect(boxes()[0].attributes('disabled')).toBeDefined()
        expect(wrapper.findAll('.badge').map(b => b.text())).toContain('message.email_required')
        wrapper.vm.setGroup(cat, false)
        expect(cat.alerts.map(a => a.active)).toEqual([true, false])
    })

    it('Save sends every email once, nothing before', async () => {
        globalThis.mockHttp.onPatch('/notify/alerts').reply(200, { message: 'ok' })
        await boxes()[1].setValue(false)
        expect(globalThis.mockHttp.history.patch).toHaveLength(0)
        await wrapper.vm.save()
        await flushPromises()
        expect(JSON.parse(globalThis.mockHttp.history.patch[0].data).alerts).toEqual([{ id: 3, active: true }, { id: 4, active: false }, { id: 5, active: false }])
        expect(successHandler).toHaveBeenCalled()
    })

    it('shows the error when saving fails', async () => {
        globalThis.mockHttp.onPatch('/notify/alerts').reply(500)
        await wrapper.vm.save()
        await flushPromises()
        expect(errorHandler).toHaveBeenCalled()
    })
})
