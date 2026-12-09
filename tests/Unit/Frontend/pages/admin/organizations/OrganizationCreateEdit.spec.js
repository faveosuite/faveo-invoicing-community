jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))

const mockPush = jest.fn()
let mockRouteParams = {}
jest.mock('vue-router', () => ({
    useRoute: () => ({ params: mockRouteParams, query: {} }),
    useRouter: () => ({ push: mockPush }),
}))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import OrganizationCreateEdit from '@/pages/admin/organizations/OrganizationCreateEdit.vue'

function mountPage() {
    return mount(OrganizationCreateEdit, {
        global: {
            plugins: [createTestingPinia()],
            stubs: ['AppAlert', 'TextField', 'DynamicSelect', 'action-button', 'loader'],
            directives: { tooltip: {} },
        },
    })
}

describe('OrganizationCreateEdit.vue', () => {
    beforeEach(() => {
        mockRouteParams = {}
        mockPush.mockReset()
    })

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

        expect(JSON.parse(globalThis.mockHttp.history.post[0].data)).toEqual({ name: 'Acme Ltd', domains: ['acme.test'], account_manager_id: 3, notes: null })
        expect(mockPush).toHaveBeenCalledWith('/organizations/41')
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
})
