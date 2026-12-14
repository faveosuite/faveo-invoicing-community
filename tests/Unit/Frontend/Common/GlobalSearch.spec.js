const mockPush = jest.fn()
jest.mock('vue-router', () => ({ useRouter: () => ({ push: mockPush }) }))
jest.mock('lodash', () => ({ ...jest.requireActual('lodash'), debounce: (fn) => fn }))

import { mount } from '@vue/test-utils'
import GlobalSearch from '@/themes/adminlte/components/common/GlobalSearch.vue'

const RESULTS = [
    { type: 'organization', id: 41, label: 'Acme Ltd (acme.test)', path: '/organizations/41' },
    { type: 'client', id: 7, label: 'Jane Doe <jane@acme.test>', path: '/users/7' },
]

function mountSearch() {
    return mount(GlobalSearch, { global: { directives: { tooltip: {} } } })
}

async function type(wrapper, text) {
    const input = wrapper.find('[data-test="global-search-input"]')
    await input.setValue(text)
    await flushPromises()
    return input
}

let afterTest = () => {}

describe('GlobalSearch.vue', () => {
    beforeEach(() => mockPush.mockClear())
    afterEach(() => { afterTest(); afterTest = () => {} })

    it('finds organisations by name or domain and opens the picked one', async () => {
        globalThis.mockHttp.onGet(/\/admin-search$/).reply(200, { data: { query: 'acme', results: RESULTS } })
        const original = globalThis.__
        globalThis.__ = (key) => ({ 'organizations.result_types.organization': 'Organisation' })[key] ?? key
        afterTest = () => { globalThis.__ = original }
        const wrapper = mountSearch()

        await type(wrapper, 'acme')

        expect(globalThis.mockHttp.history.get[0].params).toEqual({ q: 'acme' })
        const org = wrapper.find('[data-test="global-search-result-organization-41"]')
        expect(org.text()).toContain('Acme Ltd (acme.test)')
        // The type in words, not the raw key.
        expect(org.find('.badge').text()).toBe('Organisation')
        await org.trigger('mousedown')
        expect(mockPush).toHaveBeenCalledWith('/organizations/41')
        expect(wrapper.vm.query).toBe('')
    })

    it('marks a suspended client and opens the suspended list, not a missing profile', async () => {
        globalThis.mockHttp.onGet(/\/admin-search$/).reply(200, { data: { results: [
            { type: 'client', id: 19, label: 'Sam Roe <sam.roe@example.test>', suspended: true, path: '/users/suspended?search=sam.roe%40example.test' },
            { type: 'client', id: 7, label: 'Jane Doe <jane@acme.test>', suspended: false, path: '/users/7' },
        ] } })
        const wrapper = mountSearch()
        await type(wrapper, 'sam.roe@example.test')

        const suspended = wrapper.find('[data-test="global-search-result-client-19"]')
        expect(suspended.find('[data-test="global-search-suspended"]').text()).toBe('organizations.result_suspended')
        expect(wrapper.find('[data-test="global-search-result-client-7"] [data-test="global-search-suspended"]').exists()).toBe(false)
        await wrapper.find('form').trigger('submit')
        expect(mockPush).toHaveBeenCalledWith('/users/suspended?search=sam.roe%40example.test')
    })

    it('is a keyboard-friendly combobox', async () => {
        globalThis.mockHttp.onGet(/\/admin-search$/).reply(200, { data: { results: RESULTS } })
        const wrapper = mountSearch()
        const input = await type(wrapper, 'acme')

        expect(input.attributes('role')).toBe('combobox')
        expect(input.attributes('aria-expanded')).toBe('true')
        expect(input.attributes('aria-label')).toBe('organizations.search_label')
        expect(input.attributes('aria-activedescendant')).toBe('global-search-option-0')
        expect(wrapper.find('#global-search-results').attributes('role')).toBe('listbox')

        await input.trigger('keydown', { key: 'ArrowDown' })
        expect(input.attributes('aria-activedescendant')).toBe('global-search-option-1')
        expect(wrapper.find('#global-search-option-1').attributes('aria-selected')).toBe('true')
        await input.trigger('keydown', { key: 'ArrowDown' })
        expect(input.attributes('aria-activedescendant')).toBe('global-search-option-0')

        await input.trigger('keydown', { key: 'ArrowUp' })
        await wrapper.find('form').trigger('submit')
        expect(mockPush).toHaveBeenCalledWith('/users/7')

        await type(wrapper, 'acme')
        await input.trigger('keydown', { key: 'Escape' })
        expect(input.attributes('aria-expanded')).toBe('false')
    })

    it('waits for two characters and says when nothing matches', async () => {
        globalThis.mockHttp.onGet(/\/admin-search$/).reply(200, { data: { results: [] } })
        const wrapper = mountSearch()

        await type(wrapper, 'a')
        expect(globalThis.mockHttp.history.get).toHaveLength(0)

        await type(wrapper, 'zz-nothing')
        expect(wrapper.find('[data-test="global-search-empty"]').text()).toBe('organizations.search_no_results')
    })

    it('announces how many results it found, or that nothing matched', async () => {
        const original = globalThis.__
        globalThis.__ = (key, params = {}) => (params.count !== undefined ? `${key}:${params.count}` : key)
        afterTest = () => { globalThis.__ = original }
        globalThis.mockHttp.onGet(/\/admin-search$/).replyOnce(200, { data: { results: RESULTS } })
        globalThis.mockHttp.onGet(/\/admin-search$/).replyOnce(200, { data: { results: [RESULTS[0]] } })
        globalThis.mockHttp.onGet(/\/admin-search$/).replyOnce(200, { data: { results: [] } })
        const wrapper = mountSearch()
        const live = () => wrapper.find('[data-test="global-search-announce"]')

        // The live region is there before any search, so the first result count is heard too.
        expect(live().attributes('role')).toBe('status')
        expect(live().attributes('aria-live')).toBe('polite')
        expect(live().text()).toBe('')

        await type(wrapper, 'acme')
        expect(live().text()).toBe('organizations.search_results_many:2')
        await type(wrapper, 'acme ltd')
        expect(live().text()).toBe('organizations.search_results_one')
        await type(wrapper, 'zz-nothing')
        expect(live().text()).toBe('organizations.search_no_results')
        // Only the live region speaks, so the empty message is not announced twice.
        expect(wrapper.findAll('[role="status"]')).toHaveLength(1)
    })

    it('opens on phones from a labelled icon button', async () => {
        const wrapper = mountSearch()
        const toggle = wrapper.find('[data-test="global-search-toggle"]')

        expect(toggle.attributes('aria-label')).toBe('organizations.search_label')
        expect(toggle.attributes('aria-expanded')).toBe('false')
        await toggle.trigger('click')
        expect(toggle.attributes('aria-expanded')).toBe('true')
        expect(wrapper.find('form').classes()).not.toContain('d-none')
    })
})
