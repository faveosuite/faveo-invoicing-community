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
        // Pressing the mouse does not pull focus out of the search box; the click opens the result.
        const press = await org.trigger('mousedown')
        expect(press).toBeUndefined()
        expect(mockPush).not.toHaveBeenCalled()
        await org.trigger('click')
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

    it('is a search box whose results are buttons the arrow keys move between', async () => {
        globalThis.mockHttp.onGet(/\/admin-search$/).reply(200, { data: { results: RESULTS } })
        const wrapper = mount(GlobalSearch, { attachTo: document.body, global: { directives: { tooltip: {} } } })
        afterTest = () => wrapper.unmount()
        const input = await type(wrapper, 'acme')

        expect(input.attributes('type')).toBe('search')
        expect(input.attributes('role')).toBeUndefined()
        expect(input.attributes('aria-label')).toBe('organizations.search_label')
        expect(input.attributes('aria-controls')).toBe('global-search-results')
        const options = wrapper.findAll('#global-search-results button')
        expect(options).toHaveLength(2)
        options.forEach(option => expect(option.attributes('type')).toBe('button'))
        // The first result is the one Enter in the box opens.
        expect(options[0].classes()).toContain('active')

        // Arrow Down from the box focuses the first result, then the next, wrapping round.
        await input.trigger('keydown', { key: 'ArrowDown' })
        expect(document.activeElement).toBe(options[0].element)
        await options[0].trigger('keydown', { key: 'ArrowDown' })
        expect(document.activeElement).toBe(options[1].element)
        expect(options[1].classes()).toContain('active')
        await options[1].trigger('keydown', { key: 'ArrowDown' })
        expect(document.activeElement).toBe(options[0].element)
        // Arrow Up from the first result goes back to the box.
        await options[0].trigger('keydown', { key: 'ArrowUp' })
        expect(document.activeElement).toBe(input.element)

        // Enter in the box opens the highlighted result.
        await input.trigger('keydown', { key: 'ArrowDown' })
        await options[0].trigger('keydown', { key: 'ArrowDown' })
        await wrapper.find('form').trigger('submit')
        expect(mockPush).toHaveBeenCalledWith('/users/7')

        // Escape on a result closes the list and puts focus back in the box.
        await type(wrapper, 'acme')
        await input.trigger('keydown', { key: 'ArrowDown' })
        await wrapper.findAll('#global-search-results button')[0].trigger('keydown', { key: 'Escape' })
        expect(wrapper.find('[data-test="global-search-menu"]').isVisible()).toBe(false)
        expect(document.activeElement).toBe(input.element)
    })

    it('keeps arrow and Escape keys on the results away from the page-wide dropdown handlers', async () => {
        // AdminLTE and Bootstrap both listen on document for keys inside .dropdown-menu; letting
        // them through moved focus to the last result and threw for the missing dropdown toggle.
        globalThis.mockHttp.onGet(/\/admin-search$/).reply(200, { data: { results: RESULTS } })
        const wrapper = mount(GlobalSearch, { attachTo: document.body, global: { directives: { tooltip: {} } } })
        const reached = []
        const listener = event => reached.push(event.key)
        document.addEventListener('keydown', listener)
        afterTest = () => {
            document.removeEventListener('keydown', listener)
            wrapper.unmount()
        }
        const input = await type(wrapper, 'acme')
        await input.trigger('keydown', { key: 'ArrowDown' })
        reached.length = 0

        const first = wrapper.findAll('#global-search-results button')[0]
        await first.trigger('keydown', { key: 'ArrowDown' })
        await wrapper.findAll('#global-search-results button')[1].trigger('keydown', { key: 'ArrowUp' })
        await first.trigger('keydown', { key: 'ArrowUp' })
        expect(document.activeElement).toBe(input.element)
        expect(reached).toEqual([])

        await input.trigger('keydown', { key: 'ArrowDown' })
        reached.length = 0
        await wrapper.findAll('#global-search-results button')[0].trigger('keydown', { key: 'Escape' })
        expect(reached).toEqual([])
    })

    it('keeps the list open while focus moves into it, and closes it once focus leaves', async () => {
        jest.useFakeTimers()
        afterTest = () => jest.useRealTimers()
        globalThis.mockHttp.onGet(/\/admin-search$/).reply(200, { data: { results: RESULTS } })
        const wrapper = mount(GlobalSearch, { attachTo: document.body, global: { directives: { tooltip: {} } } })
        const input = wrapper.find('[data-test="global-search-input"]')
        await input.setValue('acme')
        jest.useRealTimers()
        await flushPromises()
        jest.useFakeTimers()

        await input.trigger('keydown', { key: 'ArrowDown' })
        await wrapper.find('[data-test="global-search"]').trigger('focusout')
        jest.advanceTimersByTime(200)
        await wrapper.vm.$nextTick()
        expect(wrapper.find('[data-test="global-search-menu"]').isVisible()).toBe(true)

        document.activeElement.blur()
        await wrapper.find('[data-test="global-search"]').trigger('focusout')
        jest.advanceTimersByTime(200)
        await wrapper.vm.$nextTick()
        expect(wrapper.find('[data-test="global-search-menu"]').isVisible()).toBe(false)
        wrapper.unmount()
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
        // A native <output> is a status live region.
        expect(live().element.tagName).toBe('OUTPUT')
        expect(live().attributes('aria-live')).toBe('polite')
        expect(live().text()).toBe('')

        await type(wrapper, 'acme')
        expect(live().text()).toBe('organizations.search_results_many:2')
        await type(wrapper, 'acme ltd')
        expect(live().text()).toBe('organizations.search_results_one')
        await type(wrapper, 'zz-nothing')
        expect(live().text()).toBe('organizations.search_no_results')
        // Only the live region speaks, so the empty message is not announced twice.
        expect(wrapper.findAll('output, [role="status"]')).toHaveLength(1)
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

    it('never opens a result of the previous text: Enter waits for the new results', async () => {
        const answers = {}
        globalThis.mockHttp.onGet(/\/admin-search$/).reply(({ params }) => new Promise(resolve => {
            answers[params.q] = (results) => resolve([200, { data: { results } }])
        }))
        const wrapper = mountSearch()
        await type(wrapper, 'acme')
        answers.acme(RESULTS)
        await flushPromises()

        await type(wrapper, 'beta')
        await wrapper.find('form').trigger('submit')
        expect(mockPush).not.toHaveBeenCalled()

        answers.beta([RESULTS[1]])
        await flushPromises()
        await wrapper.find('form').trigger('submit')
        expect(mockPush).toHaveBeenCalledWith('/users/7')
    })

    it('drops an answer that arrives after the text was cut below two characters', async () => {
        let answer
        globalThis.mockHttp.onGet(/\/admin-search$/).reply(() => new Promise(resolve => { answer = () => resolve([200, { data: { results: RESULTS } }]) }))
        const wrapper = mountSearch()
        await type(wrapper, 'acme')
        await type(wrapper, 'a')
        answer()
        await flushPromises()

        expect(wrapper.vm.results).toEqual([])
        expect(wrapper.vm.active).toBe(-1)
    })

    it('says a failed search failed, on screen and to screen readers, not that nothing was found', async () => {
        globalThis.mockHttp.onGet(/\/admin-search$/).replyOnce(500)
        globalThis.mockHttp.onGet(/\/admin-search$/).replyOnce(200, { data: { results: [] } })
        const wrapper = mountSearch()
        await type(wrapper, 'acme')
        expect(wrapper.find('[data-test="global-search-empty"]').text()).toBe('organizations.search_failed')
        expect(wrapper.find('[data-test="global-search-announce"]').text()).toBe('organizations.search_failed')

        await type(wrapper, 'acme ltd')
        expect(wrapper.find('[data-test="global-search-empty"]').text()).toBe('organizations.search_no_results')
    })
})
