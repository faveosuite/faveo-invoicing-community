jest.mock('@/helpers/responseHandler.js', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))

import { mount, flushPromises } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import RenewalSettings from '@/pages/admin/settings/settings/RenewalSettings.vue'
import { successHandler } from '@/helpers/responseHandler.js'

const settings = { autorenewal_status: true, billing_reminder_days: 7, billing_retry_days: '1,3,5', billing_max_attempts: 8, auto_renewal_grace_days: 8, billing_cancel_days: 14 }

describe('RenewalSettings.vue', () => {
    const mountPage = async () => {
        globalThis.mockHttp.onGet('/settings/renewals-data').reply(200, { data: settings })
        const wrapper = mount(RenewalSettings, { global: { plugins: [createTestingPinia()], stubs: ['AppAlert', 'loader', 'action-button', 'Switch'] } })
        await flushPromises()
        return wrapper
    }

    afterEach(() => { globalThis.mockHttp.reset(); jest.clearAllMocks() })

    it('loads the master switch and every schedule field', async () => {
        const wrapper = await mountPage()
        expect(wrapper.vm.form.autorenewal_status).toBe(true)
        expect(wrapper.find('#renewals-billing_retry_days').element.value).toBe('1,3,5')
        expect(wrapper.findAll('input')).toHaveLength(5)
    })

    it('shows the customer timeline from the numbers, and follows edits', async () => {
        const wrapper = await mountPage()
        expect(wrapper.findAll('[data-timeline] li')).toHaveLength(5)
        await wrapper.find('#renewals-billing_retry_days').setValue('')
        expect(wrapper.findAll('[data-timeline] li')).toHaveLength(4) // no retry step without retry days
    })

    it('saves to renewals-data', async () => {
        const wrapper = await mountPage()
        globalThis.mockHttp.onPatch('/settings/renewals-data').reply(200, { message: 'ok' })
        await wrapper.find('action-button-stub').trigger('click')
        await flushPromises()
        expect(JSON.parse(globalThis.mockHttp.history.patch[0].data)).toMatchObject({ autorenewal_status: 1, billing_retry_days: '1,3,5' })
        expect(successHandler).toHaveBeenCalled()
    })
})
