jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))

const mockPush = jest.fn()
let mockRouteParams = {}
jest.mock('vue-router', () => {
    const { h } = require('vue')
    return {
        useRoute: () => ({ params: mockRouteParams, query: {} }),
        useRouter: () => ({ push: mockPush }),
        RouterLink: { name: 'RouterLink', props: ['to'], render() { return h('a', { href: String(this.to) }, this.$slots.default?.()) } },
    }
})

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import OrganizationCreateEdit from '@/pages/admin/organizations/OrganizationCreateEdit.vue'
import { errorHandler, successHandler } from '@/helpers/responseHandler'

function mountPage() {
    return mount(OrganizationCreateEdit, {
        global: {
            plugins: [createTestingPinia()],
            stubs: { AppAlert: true, TextField: true, DynamicSelect: true, 'action-button': true, loader: true, RouterLink: false, 'router-link': false },
            directives: { tooltip: {} },
        },
    })
}

describe('OrganizationCreateEdit.vue', () => {
    beforeEach(() => {
        mockRouteParams = {}
        mockPush.mockReset()
    })
    afterEach(() => jest.useRealTimers())

    it('adds normalised domains and rejects invalid ones', async () => {
        const wrapper = mountPage()
        await flushPromises()

        await wrapper.find('#domain-input').setValue('https://www.Acme.test/x')
        await wrapper.find('[data-test="add-domain"]').trigger('click')
        expect(wrapper.vm.form.domains).toEqual(['acme.test'])

        await wrapper.find('#domain-input').setValue('nope')
        await wrapper.find('[data-test="add-domain"]').trigger('click')
        expect(wrapper.vm.domainError).toBeTruthy()
        expect(wrapper.vm.form.domains).toEqual(['acme.test'])
    })

    it('requires a name before posting', async () => {
        const wrapper = mountPage()
        await flushPromises()

        await wrapper.vm.submit()

        expect(wrapper.vm.errors.name).toBeTruthy()
        expect(globalThis.mockHttp.history.post.length).toBe(0)
    })

    it('creates the organisation and opens it', async () => {
        globalThis.mockHttp.onPost(/\/organizations$/).reply(201, { success: true, data: { id: 41 } })
        const wrapper = mountPage()
        await flushPromises()

        wrapper.vm.form.name = ' Acme Ltd '
        wrapper.vm.form.domains = ['acme.test']
        wrapper.vm.form.account_manager = { id: 3, name: 'Staff' }
        await wrapper.vm.submit()
        await flushPromises()

        expect(JSON.parse(globalThis.mockHttp.history.post[0].data)).toEqual({ name: 'Acme Ltd', domains: ['acme.test'], account_manager_id: 3, sales_manager_id: null, notes: null })
        expect(mockPush).toHaveBeenCalledWith('/organizations/41')
        // The confirmation goes to the detail page's alert, which survives the redirect.
        expect(successHandler).toHaveBeenCalledWith(expect.anything(), 'organization-show')
    })

    it('offers a staff picker for the sales manager and sends its id', async () => {
        globalThis.mockHttp.onPost(/\/organizations$/).reply(201, { success: true, data: { id: 42 } })
        const wrapper = mountPage()
        await flushPromises()

        const picker = wrapper.find('[data-test="sales-manager"] dynamic-select-stub')
        expect(picker.attributes('apiendpoint')).toBe('/search-admins')
        expect(picker.attributes('label')).toBe('organizations.sales_manager')

        wrapper.vm.form.name = 'Acme Ltd'
        wrapper.vm.onChange({ id: 9, name: 'Sam Seller <sam@example.test>' }, 'sales_manager')
        await wrapper.vm.submit()
        await flushPromises()

        expect(JSON.parse(globalThis.mockHttp.history.post[0].data)).toMatchObject({ sales_manager_id: 9, account_manager_id: null })
    })

    it('loads the sales manager, can clear it, and shows the server refusing a non-staff one', async () => {
        mockRouteParams = { id: '8' }
        globalThis.mockHttp.onGet(/\/organizations\/8$/).reply(200, { data: { id: 8, name: 'Initech', domains: [], account_manager: null, sales_manager: { id: 9, name: 'Sam Seller', email: 'sam@example.test' }, notes: null } })
        globalThis.mockHttp.onPatch(/\/organizations\/8$/).reply(200, { data: { id: 8 } })
        const wrapper = mountPage()
        await flushPromises()

        expect(wrapper.vm.form.sales_manager).toEqual({ id: 9, name: 'Sam Seller' })
        wrapper.vm.onChange(null, 'sales_manager')
        await wrapper.vm.submit()
        await flushPromises()
        expect(JSON.parse(globalThis.mockHttp.history.patch[0].data).sales_manager_id).toBeNull()

        // A 412 on sales_manager_id lands under the picker, and choosing again clears it.
        errorHandler.mockImplementationOnce((e, c, { setErrors }) => setErrors({ sales_manager_id: 'The sales manager must be a staff member.' }))
        globalThis.mockHttp.onPatch(/\/organizations\/8$/).reply(412, {})
        await wrapper.vm.submit()
        await flushPromises()
        expect(wrapper.vm.errors.sales_manager_id).toBe('The sales manager must be a staff member.')
        wrapper.vm.onChange({ id: 10, name: 'Alex' }, 'sales_manager')
        expect(wrapper.vm.errors.sales_manager_id).toBeUndefined()
    })

    it('loads and patches an existing organisation', async () => {
        mockRouteParams = { id: '7' }
        globalThis.mockHttp.onGet(/\/organizations\/7$/).reply(200, { data: { id: 7, name: 'Globex', domains: ['globex.test'], account_manager: null, notes: 'n' } })
        globalThis.mockHttp.onPatch(/\/organizations\/7$/).reply(200, { data: { id: 7 } })
        const wrapper = mountPage()
        await flushPromises()

        expect(wrapper.vm.form.name).toBe('Globex')
        await wrapper.vm.submit()
        await flushPromises()

        expect(JSON.parse(globalThis.mockHttp.history.patch[0].data).domains).toEqual(['globex.test'])
    })

    it('saves again after the domain the server refused is removed', async () => {
        errorHandler.mockImplementationOnce((e, component, { setErrors }) => setErrors({ 'domains.0': 'taken.test already belongs to Other Ltd.' }))
        globalThis.mockHttp.onPost(/\/organizations$/).replyOnce(412, { success: false, message: { 'domains.0': 'taken' } })
        globalThis.mockHttp.onPost(/\/organizations$/).replyOnce(201, { success: true, data: { id: 42 } })
        const wrapper = mountPage()
        await flushPromises()

        wrapper.vm.form.name = 'Acme QA Ltd'
        wrapper.vm.form.domains = ['taken.test', 'acme-qa.example.test']
        await wrapper.vm.submit()
        await flushPromises()
        expect(wrapper.vm.domainError).toBeTruthy()

        await wrapper.findAll('[data-test="remove-domain"]')[0].trigger('click')
        expect(wrapper.vm.domainError).toBe('')
        expect(wrapper.vm.form.domains).toEqual(['acme-qa.example.test'])

        await wrapper.vm.submit()
        await flushPromises()

        expect(globalThis.mockHttp.history.post.length).toBe(2)
        expect(JSON.parse(globalThis.mockHttp.history.post[1].data).domains).toEqual(['acme-qa.example.test'])
        expect(mockPush).toHaveBeenCalledWith('/organizations/42')
    })

    it('clears an invalid-domain message once the domain input is cleared, and saves', async () => {
        globalThis.mockHttp.reset()
        globalThis.mockHttp.onPost(/\/organizations$/).replyOnce(201, { data: { id: 43 } })
        const wrapper = mountPage()

        await wrapper.find('#domain-input').setValue('not a domain')
        await wrapper.find('#domain-input').trigger('keydown.enter')
        expect(wrapper.vm.domainError).toBeTruthy()
        expect(wrapper.find('.invalid-feedback').exists()).toBe(true)

        await wrapper.find('#domain-input').setValue('')
        expect(wrapper.vm.domainError).toBe('')
        expect(wrapper.find('.invalid-feedback').exists()).toBe(false)

        wrapper.vm.form.name = 'Acme Ltd'
        await wrapper.vm.submit()
        await flushPromises()

        expect(globalThis.mockHttp.history.post.length).toBe(1)
        expect(JSON.parse(globalThis.mockHttp.history.post[0].data).domains).toEqual([])
        expect(mockPush).toHaveBeenCalledWith('/organizations/43')
    })

    it('still stops the save while the domain input holds something that is not a domain', async () => {
        globalThis.mockHttp.reset()
        const wrapper = mountPage()
        wrapper.vm.form.name = 'Acme Ltd'
        await wrapper.find('#domain-input').setValue('not a domain')
        await wrapper.vm.submit()
        await flushPromises()
        expect(wrapper.vm.domainError).toBeTruthy()
        expect(globalThis.mockHttp.history.post.length).toBe(0)
    })

    it('names each domain chip\'s remove button after its domain', async () => {
        const tr = (key, params) => (params ? `${key}|${Object.values(params).join('|')}` : key)
        const wrapper = mount(OrganizationCreateEdit, {
            global: {
                plugins: [createTestingPinia()],
                stubs: { AppAlert: true, TextField: true, DynamicSelect: true, 'action-button': true, loader: true, RouterLink: false, 'router-link': false },
                directives: { tooltip: {} },
                mocks: { __: tr },
            },
        })
        await flushPromises()

        wrapper.vm.form.domains = ['acme.test', 'acme-labs.test']
        await wrapper.vm.$nextTick()

        expect(wrapper.findAll('[data-test="remove-domain"]').map(b => b.attributes('aria-label')))
            .toEqual(['organizations.remove_domain|acme.test', 'organizations.remove_domain|acme-labs.test'])
    })

    it('warns when a new name matches an existing organisation, but not about the one being edited', async () => {
        globalThis.mockHttp.onGet(/\/organizations\/lookup/).reply(200, { data: { matches: [
            { organization: { id: 3, name: 'Sena' }, matched_by: 'name', confidence: 'low' },
            { organization: { id: 9, name: 'Sena Ltd' }, matched_by: 'name', confidence: 'low' },
        ] } })
        mockRouteParams = { id: '9' }
        globalThis.mockHttp.onGet(/\/organizations\/9$/).reply(200, { data: { id: 9, name: 'Sena Ltd', domains: [] } })
        const wrapper = mountPage()
        await flushPromises()

        // The saved name is not checked.
        expect(wrapper.findComponent({ name: 'DuplicateOrganizationNotice' }).exists()).toBe(false)

        jest.useFakeTimers()
        wrapper.vm.onChange('Sena', 'name')
        await jest.advanceTimersByTimeAsync(350)
        await flushPromises()

        const links = wrapper.findAll('[data-test="duplicate-organization-link"]')
        expect(links.map(a => a.attributes('href'))).toEqual(['/organizations/3'])
        expect(wrapper.find('[data-test="duplicate-organization-use"]').exists()).toBe(false)
    })

    it('moves focus to the next chip\'s Remove button, the previous one, then the domain input as chips are removed', async () => {
        const wrapper = mount(OrganizationCreateEdit, {
            attachTo: document.body,
            global: {
                plugins: [createTestingPinia()],
                stubs: { AppAlert: true, TextField: true, DynamicSelect: true, 'action-button': true, loader: true, RouterLink: false, 'router-link': false },
                directives: { tooltip: {} },
            },
        })
        await flushPromises()
        for (const domain of ['a.test', 'b.test', 'c.test']) {
            await wrapper.find('#domain-input').setValue(domain)
            await wrapper.find('[data-test="add-domain"]').trigger('click')
        }
        const removeButton = (domain) => wrapper.findAll('[data-test="domains"] .badge').find(chip => chip.text() === domain).find('[data-test="remove-domain"]')
        const press = async (btn) => {
            btn.element.focus()
            await btn.trigger('click')
            await flushPromises()
        }

        await press(removeButton('a.test')) // first chip: focus goes to the new first (b.test)
        expect(document.activeElement).toBe(removeButton('b.test').element)
        await press(removeButton('c.test')) // last chip: focus goes to the previous one (b.test)
        expect(document.activeElement).toBe(removeButton('b.test').element)
        await press(removeButton('b.test')) // no chip left: the domain input
        expect(wrapper.vm.form.domains).toEqual([])
        expect(document.activeElement).toBe(wrapper.find('#domain-input').element)
        wrapper.unmount()
    })

    it('ties the invalid-domain message to the domain input and announces it', async () => {
        const wrapper = mountPage()
        await flushPromises()
        const input = wrapper.find('#domain-input')
        expect(input.attributes('aria-invalid')).toBeUndefined()

        await input.setValue('nope')
        await wrapper.find('[data-test="add-domain"]').trigger('click')

        expect(input.attributes('aria-invalid')).toBe('true')
        const error = wrapper.find(`#${input.attributes('aria-describedby')}`)
        expect(error.text()).toBe('organizations.domain_invalid')
        expect(error.attributes('role')).toBe('alert')
    })

    it('shows no form when the organisation cannot be loaded, so saving cannot wipe it, and can try again', async () => {
        mockRouteParams = { id: '7' }
        globalThis.mockHttp.onGet(/\/organizations\/7$/).replyOnce(500)
        globalThis.mockHttp.onGet(/\/organizations\/7$/).replyOnce(200, { data: { id: 7, name: 'Globex', domains: ['globex.test'] } })
        const wrapper = mountPage()
        await flushPromises()

        expect(errorHandler).toHaveBeenCalled()
        expect(wrapper.find('[data-test="submit"]').exists()).toBe(false)
        expect(wrapper.find('text-field-stub').exists()).toBe(false)

        await wrapper.find('[data-test="load-retry"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-test="load-failed"]').exists()).toBe(false)
        expect(wrapper.find('[data-test="submit"]').exists()).toBe(true)
        expect(wrapper.vm.form.name).toBe('Globex')
    })
})
