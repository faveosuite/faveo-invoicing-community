jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))

import { mount, flushPromises } from '@vue/test-utils'
import AccountSetup from '@/pages/client/auth/AccountSetup.vue'

const countries = [{ code: 'IN', name: 'India' }, { code: 'AQ', name: 'Antarctica' }]
const Field = { props: ['name', 'error', 'modelValue', 'value', 'elements'], template: '<div :data-name="name" :data-error="error" />' }
// The theme's select shows the form's own error for its name (vee-validate), not an error prop
const ThemeSelect = { props: ['name'], template: '<div :data-name="name" />' }

async function make(details = {}, states = []) {
    globalThis.mockHttp.onGet('/account-setup/details').reply(200, { data: { company: '', address: '', town: '', zip: '', country: '', state: '', ...details } })
    globalThis.mockHttp.onGet('/dependency/countries').reply(200, { data: { countries } })
    globalThis.mockHttp.onGet('/dependency/states').reply(200, { data: { states } })
    const wrapper = mount(AccountSetup, { global: { stubs: { ClientField: Field, 'dynamic-select': ThemeSelect, loader: true } } })
    await flushPromises()
    return wrapper
}
const errorOf = (wrapper, name) => wrapper.find(`[data-name="${name}"]`).attributes('data-error') ?? wrapper.vm.errors[name]
const submit = async (wrapper) => { await wrapper.find('form').trigger('submit'); await flushPromises() }

describe('AccountSetup.vue', () => {
    it('refuses blanks and posts nothing', async () => {
        const wrapper = await make()
        await submit(wrapper)
        expect(errorOf(wrapper, 'company')).toBe('message.login_validation.company_required')
        expect(errorOf(wrapper, 'address')).toBe('message.login_validation.address_required')
        expect(errorOf(wrapper, 'country')).toBe('message.login_validation.country_required')
        expect(globalThis.mockHttp.history.post).toHaveLength(0)
    })

    it('mirrors the server: lengths, no < > in the address, a country from the list, a state when the country has states', async () => {
        const wrapper = await make({ company: 'x'.repeat(51), address: '<b>', zip: '1'.repeat(21), country: 'ZZ' })
        await submit(wrapper)
        expect(errorOf(wrapper, 'company')).toBe('message.max_chars')
        expect(errorOf(wrapper, 'address')).toBe('message.address_no_angle_brackets')
        expect(errorOf(wrapper, 'zip')).toBe('message.max_chars')
        expect(errorOf(wrapper, 'country')).toBe('message.country_not_in_list')

        const withStates = await make({ company: 'Acme', address: 'Road 1', country: 'IN' }, [{ iso2: 'KA', name: 'Karnataka' }])
        await submit(withStates)
        expect(errorOf(withStates, 'state')).toBe('validation.profile_form.state.required_if')
        expect(globalThis.mockHttp.history.post).toHaveLength(0)
    })

    it('posts valid details (no state needed where the country has none)', async () => {
        const wrapper = await make({ company: 'Acme', address: 'Road 1', country: 'AQ' })
        globalThis.mockHttp.onPost('/account-setup').reply(200, { data: { redirect: '#done' } })
        await submit(wrapper)
        expect(JSON.parse(globalThis.mockHttp.history.post[0].data)).toMatchObject({ company: 'Acme', country: 'AQ', state: '' })
    })
})
