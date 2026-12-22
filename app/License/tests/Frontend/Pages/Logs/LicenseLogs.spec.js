import { mount, flushPromises } from '@vue/test-utils'
import { reactive } from 'vue'
import LicenseLogs from '../../../../Resources/js/Pages/Logs/LicenseLogs.vue'
import RefusalDetails from '../../../../Resources/js/Pages/Logs/RefusalDetails.vue'

const mockRoute = reactive({ query: {} })
const mockReplace = jest.fn(({ query }) => { mockRoute.query = query })
jest.mock('vue-router', () => ({ useRoute: () => mockRoute, useRouter: () => ({ replace: mockReplace }), RouterLink: { template: '<a><slot /></a>' } }))
jest.mock('@/core/composables/useDateTime', () => ({ useDateTime: () => ({ formatDateTime: (v) => v }) }))

const mountPage = () => mount(LicenseLogs, {
    global: {
        stubs: { AppAlert: true, AppModal: true, DataTable: { name: 'DataTable', props: ['url', 'dataColumns', 'option'], template: '<div />', methods: { refresh() {} } }, DatePicker: true, DynamicSelect: true, TreeSelect: true, Tooltip: true, 'action-button': true },
        directives: { tooltip: () => {} },
    },
})

describe('LicenseLogs.vue', () => {
    beforeEach(() => { mockRoute.query = {} })

    it('opens on check-ins and moves to another tab, keeping the search', async () => {
        mockRoute.query = { q: 'acme.com' }
        const wrapper = mountPage()
        expect(wrapper.findComponent({ name: 'DataTable' }).props('url')).toBe('/api/admin/license-logs/check-ins')

        await wrapper.findAll('.nav-link')[1].trigger('click')
        await flushPromises()

        expect(mockRoute.query).toEqual({ tab: 'refused', q: 'acme.com' })
        expect(wrapper.findComponent({ name: 'DataTable' }).props('url')).toBe('/api/admin/license-logs/refused')
    })

    it('ignores a tab that does not exist', () => {
        mockRoute.query = { tab: 'constructor' }
        expect(mountPage().findComponent({ name: 'DataTable' }).props('url')).toBe('/api/admin/license-logs/check-ins')
    })
})

describe('RefusalDetails.vue', () => {
    const show = (row) => mount(RefusalDetails, { props: { row } })

    it('shows what the server explains, with the page to fix it on', () => {
        const wrapper = show({
            explanation: { title: 'T', happened: ['Used on new.test.', 'Only allowed: old.test.'], solution: 'Reissue it.', fix: { label: 'Open license', to: '/licenses/1/view' } },
            details: { sent: { user_agent: 'curl' } },
        })
        expect(wrapper.text()).toContain('Used on new.test.')
        expect(wrapper.text()).toContain('Reissue it.')
        expect(wrapper.find('a').text()).toBe('Open license')
        expect(wrapper.find('details').text()).toContain('curl')
    })

    it('leaves out the parts an old row has nothing for', () => {
        const wrapper = show({ explanation: { title: 'Old text', happened: [], solution: null, fix: null }, details: null })
        expect(wrapper.text()).toBe('')
    })
})
