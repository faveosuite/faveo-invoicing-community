jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))

import { mount, RouterLinkStub } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import OrganizationSuggestions from '@/pages/admin/organizations/OrganizationSuggestions.vue'
import { successHandler } from '@/helpers/responseHandler'
import AppModal from '@/themes/adminlte/components/common/Modal.vue'

const PAGE = {
    data: {
        current_page: 1,
        last_page: 1,
        data: [
            { id: 5, name: 'Acme Ltd', domain: 'acme.test', strength: 'strong', members_count: 12, status: 'pending',
              reasons: ['12 clients use e-mail addresses at acme.test', 'Their company name matches ("Acme Ltd")'],
              members: [{ id: 1, name: 'Jane Doe', email: 'jane@acme.test' }] },
        ],
    },
}

const tr = (key, params) => (params ? `${key}|${Object.values(params).join('|')}` : key)

function mountPage(mocks = {}) {
    return mount(OrganizationSuggestions, {
        global: {
            plugins: [createTestingPinia()],
            stubs: { AppAlert: true, AppModal: true, DynamicSelect: true, 'action-button': true, loader: true, RouterLink: RouterLinkStub },
            directives: { tooltip: {} },
            mocks,
        },
    })
}

describe('OrganizationSuggestions.vue', () => {
    beforeEach(() => {
        globalThis.mockHttp.onGet(/\/organization-suggestions/).reply(200, PAGE)
    })

    it('lists pending suggestions with members and strength', async () => {
        const wrapper = mountPage()
        await flushPromises()

        const row = wrapper.find('[data-test="suggestion-5"]')
        expect(row.text()).toContain('acme.test')
        expect(row.text()).toContain('jane@acme.test')
        expect(row.find('.badge').classes()).toContain('bg-success')
        expect(globalThis.mockHttp.history.get[0].params.status).toBe('pending')
    })

    it('gives the icon-only Refresh button an accessible name', async () => {
        const wrapper = mountPage()
        await flushPromises()

        const btn = wrapper.find('[data-test="refresh"]')
        expect(btn.attributes('aria-label')).toBe('organizations.refresh_suggestions')
        expect(btn.attributes('type')).toBe('button')
    })

    it('keeps focus on Refresh while it runs and ignores a second press', async () => {
        let finish
        globalThis.mockHttp.onPost(/\/organization-suggestions\/refresh$/).reply(() => new Promise(resolve => { finish = () => resolve([200, { data: {} }]) }))
        const wrapper = mount(OrganizationSuggestions, {
            attachTo: document.body,
            global: {
                plugins: [createTestingPinia()],
                stubs: { AppAlert: true, AppModal: true, DynamicSelect: true, 'action-button': true, loader: true, RouterLink: RouterLinkStub },
                directives: { tooltip: {} },
            },
        })
        await flushPromises()

        const btn = wrapper.find('[data-test="refresh"]')
        btn.element.focus()
        await btn.trigger('click')
        await flushPromises()
        // Disabling the button would drop focus to the page: it is marked busy instead.
        expect(btn.attributes('disabled')).toBeUndefined()
        expect(btn.attributes('aria-disabled')).toBe('true')
        expect(btn.attributes('aria-busy')).toBe('true')
        expect(document.activeElement).toBe(btn.element)
        await btn.trigger('click')
        expect(globalThis.mockHttp.history.post.filter(r => r.url.endsWith('/refresh'))).toHaveLength(1)

        finish()
        await flushPromises()
        expect(btn.attributes('aria-disabled')).toBe('false')
        expect(document.activeElement).toBe(btn.element)
        wrapper.unmount()
    })

    it('accepts with the edited name', async () => {
        globalThis.mockHttp.onPost(/\/organization-suggestions\/5\/accept$/).reply(201, { message: 'ok', data: { organization_id: 9 } })
        const wrapper = mountPage()
        await flushPromises()

        wrapper.vm.names[5] = 'Acme'
        await wrapper.find('[data-test="accept-5"]').trigger('click')
        await flushPromises()

        expect(JSON.parse(globalThis.mockHttp.history.post[0].data)).toEqual({ name: 'Acme' })
    })

    it('ignores and merges', async () => {
        globalThis.mockHttp.onPost(/\/5\/ignore$/).reply(200, { message: 'ok' })
        globalThis.mockHttp.onPost(/\/5\/merge$/).reply(200, { message: 'ok' })
        const wrapper = mountPage()
        await flushPromises()

        await wrapper.find('[data-test="ignore-5"]').trigger('click')
        await flushPromises()
        expect(globalThis.mockHttp.history.post[0].url).toMatch(/\/5\/ignore$/)

        wrapper.vm.mergeRow = PAGE.data.data[0]
        wrapper.vm.mergeTarget = { id: 41, name: 'Acme Group' }
        await wrapper.vm.merge()
        await flushPromises()
        expect(JSON.parse(globalThis.mockHttp.history.post[1].data)).toEqual({ organization_id: 41 })
        expect(wrapper.vm.mergeRow).toBeNull()
    })

    it('offers only a merge into the organisation that already owns the domain', async () => {
        globalThis.mockHttp.reset()
        const matched = { ...PAGE.data.data[0], id: 6, matches_organization: { id: 11, name: 'Acme Again' } }
        globalThis.mockHttp.onGet(/\/organization-suggestions/).reply(200, { data: { ...PAGE.data, data: [matched] } })
        globalThis.mockHttp.onPost(/\/6\/merge$/).reply(200, { message: 'ok' })
        const wrapper = mountPage()
        await flushPromises()

        const row = wrapper.find('[data-test="suggestion-6"]')
        expect(row.find('[data-test="matches-6"]').text()).toContain('organizations.matches_organization')
        // The "View" link says where it goes.
        expect(row.find('[data-test="matches-link-6"]').attributes('aria-label')).toBe('organizations.view_named')
        expect(row.find('[data-test="accept-6"]').exists()).toBe(false)
        expect(row.find('[data-test="merge-6"]').exists()).toBe(false)
        expect(row.find('[data-test="ignore-6"]').exists()).toBe(true)

        await row.find('[data-test="merge-match-6"]').trigger('click')
        await flushPromises()
        expect(globalThis.mockHttp.history.post[0].url).toMatch(/\/6\/merge$/)
        expect(JSON.parse(globalThis.mockHttp.history.post[0].data)).toEqual({ organization_id: 11 })
    })

    it('says why each suggestion was made', async () => {
        const wrapper = mountPage()
        await flushPromises()

        const reasons = wrapper.findAll('[data-test="reasons-5"] li').map(li => li.text())
        expect(reasons).toEqual(['12 clients use e-mail addresses at acme.test', 'Their company name matches ("Acme Ltd")'])
    })

    it('gives every row action an accessible name that includes the suggestion', async () => {
        globalThis.mockHttp.reset()
        const second = { ...PAGE.data.data[0], id: 7, name: 'Globex', domain: 'globex.test' }
        globalThis.mockHttp.onGet(/\/organization-suggestions/).reply(200, { data: { ...PAGE.data, data: [PAGE.data.data[0], second] } })
        const wrapper = mountPage({ __: tr })
        await flushPromises()

        const names = ['accept', 'merge', 'ignore'].flatMap(action => [5, 7].map(id => wrapper.find(`[data-test="${action}-${id}"]`).attributes('aria-label')))
        expect(new Set(names).size).toBe(names.length)
        expect(wrapper.find('[data-test="accept-5"]').attributes('aria-label')).toBe('organizations.accept_named|Acme Ltd')
        expect(wrapper.find('[data-test="ignore-7"]').attributes('aria-label')).toBe('organizations.ignore_named|Globex')
        expect(wrapper.find('[data-test="name-7"]').attributes('aria-label')).toBe('organizations.suggestion_name_for|globex.test')
    })

    it('offers a one-click undo after acting', async () => {
        globalThis.mockHttp.onPost(/\/5\/ignore$/).reply(200, { message: 'Suggestion ignored.' })
        globalThis.mockHttp.onPost(/\/5\/undo$/).reply(200, { message: 'Undone.' })
        const wrapper = mountPage({ __: tr })
        await flushPromises()

        await wrapper.find('[data-test="ignore-5"]').trigger('click')
        await flushPromises()
        const banner = wrapper.find('[data-test="last-action"]')
        expect(banner.text()).toContain('Suggestion ignored.')
        expect(banner.element.tagName).toBe('OUTPUT') // implicit role=status
        expect(wrapper.find('[data-test="undo-last"]').attributes('aria-label')).toBe('organizations.undo_named|Acme Ltd')

        await wrapper.find('[data-test="undo-last"]').trigger('click')
        await flushPromises()
        expect(globalThis.mockHttp.history.post.at(-1).url).toMatch(/\/organization-suggestions\/5\/undo$/)
        expect(successHandler).toHaveBeenCalled()
        expect(wrapper.find('[data-test="last-action"]').exists()).toBe(false)
    })

    it('lists resolved suggestions with where they went and an undo button', async () => {
        globalThis.mockHttp.reset()
        const accepted = { ...PAGE.data.data[0], status: 'accepted', organization_id: 41, organization_name: 'Acme Ltd', can_undo: true }
        globalThis.mockHttp.onGet(/\/organization-suggestions/).reply(200, { data: { ...PAGE.data, data: [accepted] } })
        globalThis.mockHttp.onPost(/\/5\/undo$/).reply(200, { message: 'Undone.' })
        const wrapper = mountPage()
        await flushPromises()
        await wrapper.find('[data-test="status"]').setValue('accepted')
        await flushPromises()

        expect(wrapper.find('[data-test="resolved-5"]').text()).toBe('organizations.resolved_into')
        expect(wrapper.find('[data-test="accept-5"]').exists()).toBe(false)
        await wrapper.find('[data-test="undo-5"]').trigger('click')
        await flushPromises()
        expect(globalThis.mockHttp.history.post[0].url).toMatch(/\/5\/undo$/)
    })

    it('shows the empty state', async () => {
        globalThis.mockHttp.reset()
        globalThis.mockHttp.onGet(/\/organization-suggestions/).reply(200, { data: { data: [], current_page: 1, last_page: 1 } })
        const wrapper = mountPage()
        await flushPromises()

        expect(wrapper.find('[data-test="empty"]').exists()).toBe(true)
    })

    describe('keeps keyboard focus on the page', () => {
        // Real focus needs the page in the document; the merge dialog is the real one, so its own
        // "focus back to the opener" runs too.
        function mountAttached() {
            return mount(OrganizationSuggestions, {
                attachTo: document.body,
                global: {
                    plugins: [createTestingPinia()],
                    components: { AppModal },
                    stubs: { AppAlert: true, DynamicSelect: true, 'action-button': true, loader: true, RouterLink: RouterLinkStub },
                    directives: { tooltip: {} },
                },
            })
        }
        const press = async (wrapper, selector) => {
            const btn = wrapper.find(selector)
            btn.element.focus()
            await btn.trigger('click')
            await flushPromises()
        }

        it.each([
            ['accept', /\/5\/accept$/],
            ['ignore', /\/5\/ignore$/],
        ])('moves focus to the Undo button after %s', async (action, url) => {
            globalThis.mockHttp.onPost(url).reply(200, { message: 'Done.' })
            const wrapper = mountAttached()
            await flushPromises()

            await press(wrapper, `[data-test="${action}-5"]`)

            expect(document.activeElement).toBe(wrapper.find('[data-test="undo-last"]').element)
            wrapper.unmount()
        })

        it('moves focus to the Undo button after a merge from the dialog', async () => {
            globalThis.mockHttp.onPost(/\/5\/merge$/).reply(200, { message: 'Merged.' })
            const wrapper = mountAttached()
            await flushPromises()

            await press(wrapper, '[data-test="merge-5"]')
            wrapper.vm.mergeTarget = { id: 41, name: 'Acme Group' }
            await wrapper.vm.merge()
            await flushPromises()

            expect(wrapper.vm.mergeRow).toBeNull()
            expect(document.activeElement).toBe(wrapper.find('[data-test="undo-last"]').element)
            wrapper.unmount()
        })

        it('keeps focus on the pressed button while its request runs, and ignores a second press', async () => {
            let finish
            globalThis.mockHttp.onPost(/\/5\/ignore$/).reply(() => new Promise(resolve => { finish = () => resolve([200, { message: 'Ignored.' }]) }))
            const wrapper = mountAttached()
            await flushPromises()

            const btn = wrapper.find('[data-test="ignore-5"]')
            await press(wrapper, '[data-test="ignore-5"]')
            // Disabling the button would drop focus to the page: the row's actions are marked busy instead.
            for (const action of ['accept-5', 'merge-5', 'ignore-5']) {
                const el = wrapper.find(`[data-test="${action}"]`)
                expect(el.attributes('disabled')).toBeUndefined()
                expect(el.attributes('aria-disabled')).toBe('true')
                expect(el.attributes('aria-busy')).toBe('true')
            }
            expect(document.activeElement).toBe(btn.element)
            await btn.trigger('click')
            await wrapper.find('[data-test="accept-5"]').trigger('click')
            await wrapper.find('[data-test="merge-5"]').trigger('click')
            expect(globalThis.mockHttp.history.post).toHaveLength(1)
            expect(wrapper.vm.mergeRow).toBeNull()

            finish()
            await flushPromises()
            expect(document.activeElement).toBe(wrapper.find('[data-test="undo-last"]').element)
            wrapper.unmount()
        })

        it('keeps focus on Undo (banner and row) while the undo runs, the list never swapped for the loader', async () => {
            globalThis.mockHttp.reset()
            const ACCEPTED = { data: { current_page: 1, last_page: 1, data: [{ ...PAGE.data.data[0], status: 'accepted', can_undo: true, organization_id: 41, organization_name: 'Acme Ltd' }] } }
            let list = () => [200, ACCEPTED]
            globalThis.mockHttp.onGet(/\/organization-suggestions/).reply(() => list())
            let finish
            globalThis.mockHttp.onPost(/\/5\/undo$/).reply(() => new Promise(resolve => { finish = () => resolve([200, { message: 'Undone.' }]) }))
            const wrapper = mountAttached()
            await flushPromises()
            wrapper.vm.status = 'accepted'
            await flushPromises()

            const undo = wrapper.find('[data-test="undo-5"]')
            await press(wrapper, '[data-test="undo-5"]')
            expect(undo.attributes('disabled')).toBeUndefined()
            expect(undo.attributes('aria-busy')).toBe('true')
            expect(document.activeElement).toBe(undo.element)

            list = () => {
                // The reload after the undo keeps the table (and the focused button) on the page.
                expect(wrapper.find('[data-test="suggestions"]').exists()).toBe(true)
                expect(document.activeElement).toBe(undo.element)
                return [200, { data: { data: [], current_page: 1, last_page: 1 } }]
            }
            finish()
            await flushPromises()
            expect(document.activeElement).toBe(wrapper.find('h4.card-title').element)
            wrapper.unmount()
        })

        it('moves focus to the list heading after Undo, and back to the button when an action fails', async () => {
            globalThis.mockHttp.onPost(/\/5\/ignore$/).replyOnce(500, {}).onPost(/\/5\/ignore$/).reply(200, { message: 'Ignored.' })
            globalThis.mockHttp.onPost(/\/5\/undo$/).reply(200, { message: 'Undone.' })
            const wrapper = mountAttached()
            await flushPromises()

            await press(wrapper, '[data-test="ignore-5"]')
            expect(document.activeElement).toBe(wrapper.find('[data-test="ignore-5"]').element)

            await press(wrapper, '[data-test="ignore-5"]')
            await press(wrapper, '[data-test="undo-last"]')

            expect(wrapper.find('[data-test="last-action"]').exists()).toBe(false)
            expect(document.activeElement).toBe(wrapper.find('h4.card-title').element)
            expect(document.activeElement).not.toBe(document.body)
            wrapper.unmount()
        })
    })

    // Answers each list request when the test says so.
    function holdRequests() {
        const pending = []
        globalThis.mockHttp.reset()
        globalThis.mockHttp.onGet(/\/organization-suggestions/).reply(config => new Promise(resolve => {
            pending.push({ params: config.params, answer: (body, status = 200) => resolve([status, body]) })
        }))
        return pending
    }
    const listOf = (...rows) => ({ data: { current_page: 1, last_page: 1, data: rows } })
    const [ACME] = PAGE.data.data
    const GLOBEX = { ...ACME, id: 7, name: 'Globex', domain: 'globex.test' }

    it('ignores the answer to an older filter that arrives last', async () => {
        const pending = holdRequests()
        const wrapper = mountPage()
        await flushPromises()
        await wrapper.find('[data-test="strength"]').setValue('weak')
        await flushPromises()
        expect(pending.map(r => r.params.strength)).toEqual([undefined, 'weak'])

        pending[1].answer(listOf(GLOBEX))
        await flushPromises()
        pending[0].answer(listOf(ACME))
        await flushPromises()

        expect(wrapper.find('[data-test="suggestion-7"]').exists()).toBe(true)
        expect(wrapper.find('[data-test="suggestion-5"]').exists()).toBe(false)
    })

    it('goes back to the last page that has rows once the last page is emptied', async () => {
        globalThis.mockHttp.reset()
        let acted = false
        globalThis.mockHttp.onGet(/\/organization-suggestions/).reply(({ params }) => {
            const last = acted ? 1 : 2
            const rows = { 1: [GLOBEX], 2: acted ? [] : [ACME] }[params.page]
            return [200, { data: { current_page: params.page, last_page: last, data: rows } }]
        })
        globalThis.mockHttp.onPost(/\/5\/ignore$/).reply(() => { acted = true; return [200, { message: 'ok' }] })
        const wrapper = mountPage()
        await flushPromises()
        expect(wrapper.find('[data-test="next-page"]').attributes('aria-label')).toBe('message.next')
        expect(wrapper.find('[data-test="previous-page"]').attributes('aria-label')).toBe('message.previous')
        await wrapper.find('[data-test="next-page"]').trigger('click')
        await flushPromises()

        await wrapper.find('[data-test="ignore-5"]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-test="empty"]').exists()).toBe(false)
        expect(wrapper.find('[data-test="suggestion-7"]').exists()).toBe(true)
        expect(wrapper.vm.page).toBe(1)
    })

    it('keeps a typed name when another row is acted on, and follows the server for the rest', async () => {
        globalThis.mockHttp.reset()
        const third = { ...ACME, id: 8, name: 'Initech' }
        globalThis.mockHttp.onGet(/\/organization-suggestions/).replyOnce(200, listOf(ACME, GLOBEX, third))
        globalThis.mockHttp.onGet(/\/organization-suggestions/).reply(200, listOf(GLOBEX, { ...third, name: 'Initech Ltd' }))
        globalThis.mockHttp.onPost(/\/(ignore|accept)$/).reply(200, { message: 'ok' })
        const wrapper = mountPage()
        await flushPromises()

        await wrapper.find('[data-test="name-7"]').setValue('Globex Corporation')
        await wrapper.find('[data-test="ignore-5"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-test="name-7"]').element.value).toBe('Globex Corporation')
        expect(wrapper.find('[data-test="name-8"]').element.value).toBe('Initech Ltd')

        await wrapper.find('[data-test="accept-7"]').trigger('click')
        await flushPromises()
        expect(JSON.parse(globalThis.mockHttp.history.post[1].data)).toEqual({ name: 'Globex Corporation' })
    })

    it('says a failed load failed, never that there are no suggestions, and can try again', async () => {
        const pending = holdRequests()
        const wrapper = mountPage()
        await flushPromises()
        pending[0].answer({}, 500)
        await flushPromises()

        expect(wrapper.find('[data-test="empty"]').exists()).toBe(false)
        await wrapper.find('[data-test="load-retry"]').trigger('click')
        await flushPromises()
        pending[1].answer(listOf(ACME))
        await flushPromises()
        expect(wrapper.find('[data-test="suggestion-5"]').exists()).toBe(true)
    })
})
