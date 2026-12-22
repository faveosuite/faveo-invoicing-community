jest.mock('@/helpers/extraLogics', () => ({ lang: (key) => key }))
jest.mock('@/core/composables/useDateTime', () => ({ useDateTime: () => ({ formatDateTime: (v) => v }) }))

import { mount } from '@vue/test-utils'
import LicenseChecks from '../../../../../Resources/js/Pages/Logs/LicenseChecks.vue'

const render = (props = {}) => mount(LicenseChecks, {
    props: { url: '/checks/1', ...props },
    global: { stubs: { DataTable: { template: '<div><slot name="table-tools" /></div>' }, AppModal: true } },
})

describe('LicenseChecks.vue', () => {
    it('opens the reason of a refused check, and an approved one has none', () => {
        const { vm } = render()
        const row = { approved: false, attempts: 1, explanation: { title: 'Wrong domain', happened: [] } }
        expect(vm.options.templates.approved(null, row).props.class).toContain('bg-danger')
        vm.options.templates.reason(null, row).props.onClick()
        expect(vm.refusal).toEqual(row)
        expect(vm.options.templates.reason(null, { approved: true, explanation: null })).toBe('—')
    })

    it('sends the chosen filters', async () => {
        const wrapper = render()
        await wrapper.findAll('select')[0].setValue('plugins')
        await wrapper.findAll('select')[1].setValue('refused')
        expect(wrapper.vm.options.requestAdapter({})).toMatchObject({ by: 'plugins', result: 'refused' })
    })

    it('a plugin has no product choice, and the domain shows only where sites differ', () => {
        expect(render({ onlyOneProduct: true }).findAll('select')).toHaveLength(1)
        expect(render().vm.columns).not.toContain('domain')
        expect(render({ showDomain: true }).vm.columns).toContain('domain')
    })
})
