jest.mock('@/helpers/responseHandler.js', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))

import { mount, flushPromises } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import RenewalSettings from '@/pages/admin/settings/settings/RenewalSettings.vue'
import { successHandler } from '@/helpers/responseHandler.js'

const settings = { autorenewal_status: true, billing_reminder_days: 7, billing_retry_days: '1,3,5', billing_max_attempts: 8, auto_renewal_grace_days: 9, billing_cancel_days: 14,
    tasks: {
        expiryMail: { active: true, days: [30, 7] }, postExpirymail: { active: true, days: [7] }, invoiceReminder: { active: true, days: [3] },
        cloud: { active: false, days: 7 }, invoice: { active: true, days: 7 },
    } }

describe('RenewalSettings.vue', () => {
    const mountPage = async () => {
        globalThis.mockHttp.onGet('/settings/renewals-data').reply(200, { data: settings })
        const wrapper = mount(RenewalSettings, { global: { plugins: [createTestingPinia()], stubs: ['AppAlert', 'loader', 'action-button', 'Switch', 'Tooltip'] } })
        await flushPromises()
        return wrapper
    }

    afterEach(() => { globalThis.mockHttp.reset(); jest.clearAllMocks() })

    it('loads the switch, the renewal schedule (retry days as a list) and each task', async () => {
        const wrapper = await mountPage()
        expect(wrapper.vm.form.autorenewal_status).toBe(true)
        expect(wrapper.vm.form.billing_retry_days).toEqual([1, 3, 5])
        expect(wrapper.vm.tasks.expiryMail).toEqual({ active: true, days: [30, 7] })
        expect(wrapper.vm.tasks.cloud.active).toBe(false)
        expect(wrapper.findAll('[data-field]')).toHaveLength(5)
        expect(wrapper.findAll('[data-task]')).toHaveLength(5)
        expect(wrapper.text()).not.toContain('message.cron_how_often') // they run daily: nothing to schedule here
    })

    it('keeps linked settings from clashing, whichever one is changed', async () => {
        const wrapper = await mountPage()
        const { form, tasks, optionsFor } = wrapper.vm
        const field = name => ({ name, wording: 'renewal_days_after', ...wrapper.vm.$.setupState.SCHEDULE.find(f => f.name === name) })
        const ids = (f, saved) => optionsFor(f, saved).map(o => o.id)

        form.auto_renewal_grace_days = 10
        expect(Math.max(...ids(field('billing_retry_days'), []))).toBe(7)           // retries before suspension
        form.billing_retry_days = [1, 3, 7]
        expect(Math.min(...ids(field('auto_renewal_grace_days'), 10))).toBe(10)      // suspension only after the last retry (day 7)
        expect(ids(field('billing_cancel_days'), 14).every(d => d > 10)).toBe(true)  // cancel after suspension
        expect(Math.min(...ids(field('billing_max_attempts'), 8))).toBe(4)           // 3 retries need at least 4 attempts
        form.billing_max_attempts = 4
        expect(ids(field('billing_retry_days'), [])).toEqual([])                     // no more retries than attempts allow

        tasks.invoice = { active: true, days: 7 }
        const reminder = wrapper.vm.$.setupState.TASK_SECTIONS[0].tasks[2]
        expect(Math.max(...ids(reminder, []))).toBe(5)                               // invoice reminders before deletion
        tasks.invoice.active = false
        expect(ids(reminder, [])).toContain(30)
    })

    it('saves the schedule, retry days as text, and each task\'s on/off and days', async () => {
        const wrapper = await mountPage()
        globalThis.mockHttp.onPatch('/settings/renewals-data').reply(200, { message: 'ok' })
        await wrapper.find('action-button-stub').trigger('click')
        await flushPromises()
        expect(JSON.parse(globalThis.mockHttp.history.patch[0].data)).toMatchObject({ autorenewal_status: 1, billing_retry_days: '1,3,5',
            auto_renewal_grace_days: 9, tasks: { expiryMail: { active: true, days: [30, 7] }, cloud: { active: false, days: 7 } } })
        expect(successHandler).toHaveBeenCalled()
    })

    it('offers nothing to save when the settings could not be loaded', async () => {
        globalThis.mockHttp.onGet('/settings/renewals-data').reply(500)
        const wrapper = mount(RenewalSettings, { global: { plugins: [createTestingPinia()], stubs: ['AppAlert', 'loader', 'action-button', 'Switch', 'Tooltip'] } })
        await flushPromises()
        expect(wrapper.find('action-button-stub').exists()).toBe(false)
    })
})
