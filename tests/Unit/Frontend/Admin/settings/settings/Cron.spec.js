jest.mock('@/helpers/extraLogics', () => ({ ...jest.requireActual('@/helpers/extraLogics'), lang: (key) => key, getIdFromUrl: jest.fn(() => 0) }))
jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
jest.mock('@/helpers/formUtils.js', () => ({ validateForm: jest.fn(() => Promise.resolve(true)), scrollToFirstError: jest.fn() }))
jest.mock('vue-router', () => ({ useRouter: () => ({ push: jest.fn() }), useRoute: () => ({ params: {}, query: {} }), RouterLink: { template: '<a><slot/></a>' } }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import Cron from '@/pages/admin/settings/settings/Cron.vue'

describe('Cron.vue', () => {
    let wrapper

    beforeEach(() => {
        globalThis.mockHttp.onGet(/\/settings\/cron-data/).reply(200, {
            data: {
                cron_path: '/var/www/html/artisan',
                php_paths: ['/usr/bin/php'],
                exec_enabled: true,
                tasks: {
                    systemLogs: { active: true, condition: 'dailyAt', at: '08:30', days: 15 },
                    deleteLogs: { active: false, condition: 'daily', at: '', days: 0 },
                },
            },
        })
        globalThis.mockHttp.onPatch(/\/settings\/cron-data/).reply(200, { data: {} })
        globalThis.mockHttp.onPatch(/\/settings\/cron-days/).reply(200, { data: {} })
        globalThis.mockHttp.onPost(/\/verify-php-path/).reply(200, { data: {} })

        wrapper = mount(Cron, {
            global: {
                plugins: [createTestingPinia()],
                stubs: [
                    'AppAlert', 'inline-loader', 'loader', 'action-button',
                    'DynamicSelect', 'TextField', 'Checkbox', 'Tooltip',
                ],
            },
        })
    })

    it('is a vue instance', () => {
        expect(wrapper.exists()).toBeTruthy()
    })

    it('fetches cron data on mount', async () => {
        await flushPromises()
        const getUrls = globalThis.mockHttp.history.get.map(r => r.url)
        expect(getUrls.some(u => u.includes('cron-data'))).toBe(true)
    })

    it('renders the cron settings card header', async () => {
        await flushPromises()
        expect(wrapper.find('.card-header').exists()).toBe(true)
    })

    it('loads each clean-up by job key, with its days', async () => {
        await flushPromises()
        expect(wrapper.vm.statuses.systemLogs).toBe(true)
        expect(wrapper.vm.statuses.deleteLogs).toBe(false)
        expect(wrapper.vm.conditionForms.systemLogs).toEqual({ condition: 'dailyAt', at: '08:30' })
        expect(wrapper.vm.days.systemLogs).toBe(15)
    })

    it('lists only clean-ups: the billing tasks run daily and are set in Renewals & reminders', async () => {
        await flushPromises()
        expect(wrapper.find('[data-job="expiryMail"]').exists()).toBe(false)
        expect(wrapper.find('[data-job="deleteLogs"] [data-task-days]').exists()).toBe(true)
        expect(wrapper.text()).not.toMatch(/message\.cron_days(?!\w)/) // no separate days card
    })

    it('one Save sends the schedule and then the days', async () => {
        await flushPromises()
        await wrapper.vm.save()
        const patch = globalThis.mockHttp.history.patch
        const tasks = JSON.parse(patch.find(r => r.url.includes('cron-data')).data).tasks
        const days = JSON.parse(patch.find(r => r.url.includes('cron-days')).data).days
        expect(tasks.systemLogs).toEqual({ active: true, value: 'dailyAt,08:30' })
        expect(tasks.deleteLogs).toEqual({ active: false, value: 'daily' })
        expect(tasks.expiryMail).toBeUndefined()
        expect(days.systemLogs).toBe(15)
    })

    it('save handles an error gracefully', async () => {
        globalThis.mockHttp.onPatch(/\/settings\/cron-data/).reply(500)
        await flushPromises()
        await expect(wrapper.vm.save()).resolves.not.toThrow()
    })

    it('clearPhpPath resets phpPath', async () => {
        await flushPromises()
        wrapper.vm.phpPath = '/usr/bin/php'
        wrapper.vm.clearPhpPath()
        expect(wrapper.vm.phpPath).toBe('')
    })

    it('copyCommand calls POST /verify-php-path', async () => {
        globalThis.mockHttp.onPost(/\/verify-php-path/).reply(200, { data: { valid: true } })
        await flushPromises()
        wrapper.vm.phpPath = '/usr/bin/php'
        await wrapper.vm.copyCommand()
        await flushPromises()
        expect(globalThis.mockHttp.history.post.some(r => r.url.includes('verify-php-path'))).toBe(true)
    })

    it('onScheduleChange updates conditionForms for a valid job key', async () => {
        await flushPromises()
        const keys = Object.keys(wrapper.vm.conditionForms ?? {})
        if (keys.length > 0) {
            // StaticSelect's onChange hands back the raw <option value>, not an object.
            wrapper.vm.onScheduleChange(keys[0], 'daily')
            expect(wrapper.vm.conditionForms[keys[0]].condition).toBe('daily')
        }
    })
})
