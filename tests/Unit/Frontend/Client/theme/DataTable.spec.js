globalThis.app = { use: jest.fn() }
jest.mock('v-tables-3', () => ({ ServerTable: {}, EventBus: { on: jest.fn(), off: jest.fn() } }))
jest.mock('@/themes/client/helpers/responseHandler', () => ({ errorHandler: jest.fn() }))

const { mount } = require('@vue/test-utils')
const { h, nextTick } = require('vue')
const { EventBus } = require('v-tables-3')
const { errorHandler } = require('@/themes/client/helpers/responseHandler')
const { makeRequestAdapter } = require('@/helpers/tableUtils')
const DataTable = require('@/themes/client/components/table/DataTable.vue').default

// Stands in for the library's table: records what DataTable asks of it
const refresh = jest.fn(), setPage = jest.fn(), setLimit = jest.fn(), setFilter = jest.fn()
const ServerTable = {
    name: 'ServerTable', props: ['url', 'columns', 'options', 'name'], emits: ['loaded', 'error', 'row-click'],
    data: () => ({ data: [{ id: 1 }, { id: 2 }], count: 2, limit: 10, page: 1 }),
    methods: { refresh, setPage, setLimit, setFilter },
    template: '<div><slot name="id" :row="{ id: 1 }" /><slot name="afterLimit" /></div>',
}
const SortByDropdown = { name: 'SortByDropdown', props: ['modelValue', 'columns'], template: '<div />' }

const open = (props = {}) => {
    const wrapper = mount(DataTable, {
        props: { dataColumns: ['id', 'name'], option: {}, url: '/orders', scroll_to: 'orders', alertComponentName: '', ...props },
        global: { mocks: { h, lang: k => k, trans: k => k }, stubs: { 'v-server-table': ServerTable, SortByDropdown, 'uib-pagination': true } },
    })
    const library = () => wrapper.findComponent(ServerTable)
    return { wrapper, library, options: () => library().props('options'), hidden: () => library().element.style.display === 'none',
        loading: () => wrapper.find('.datatable-loader').exists() }
}

describe('client DataTable', () => {
    beforeEach(() => { globalThis.emitter = { on: jest.fn(), off: jest.fn(), emit: jest.fn() } })

    it('runs the page adapter on the library table and clears the loader once the rows are in', async () => {
        jest.useFakeTimers()
        const library = {}
        const responseAdapter = jest.fn(function () { return { data: [1, 2], count: 'x', extra: 1, table: this } })
        const table = open({ option: { responseAdapter } })

        const adapted = table.options().responseAdapter.call(library, { some: 'response' })

        expect(adapted).toEqual({ data: [1, 2], count: 2, extra: 1, table: library })
        expect(adapted.table).toBe(library)
        expect([table.loading(), table.hidden()]).toEqual([true, true])
        jest.runAllTimers()
        await nextTick()
        expect([table.loading(), table.hidden()]).toEqual([false, false])
        expect(table.wrapper.emitted('loaderState')).toEqual([[false]])
    })

    it('uses the library response by default and turns a throwing adapter into an empty page', () => {
        const library = { getResponseData: r => r.data }
        expect(open().options().responseAdapter.call(library, { data: { data: [7], count: '9' } })).toEqual({ data: [7], count: 9 })

        const responseAdapter = () => { throw new Error('bad') }
        expect(open({ option: { responseAdapter } }).options().responseAdapter({})).toEqual({ data: [], count: 0 })
    })

    it('draws the select-all checkbox without changing the page options', async () => {
        const headings = { id: 'ID', name: 'Name' }
        const tickets = jest.fn()
        const { options } = open({ option: { headings }, tickets })

        options().headings.id.call({}, jest.fn()).props.onChange({ target: { checked: true } })
        await nextTick()
        expect(tickets).toHaveBeenLastCalledWith([1, 2])

        options().headings.id.call({}, jest.fn()).props.onChange({ target: { checked: false } })
        await nextTick()
        expect(tickets).toHaveBeenLastCalledWith([])
        expect(headings.id).toBe('ID')
    })

    it.each([
        ['a page alert', { alertComponentName: 'orders' }, 'Failed', [1, false, 0, false]],
        ['no page alert', {}, 'Failed', [0, true, 0, false]],
        ['a stale address', {}, 'Invalid API end-point', [0, true, 1, true]],
    ])('handles a failed request with %s', async (_, props, message, expected) => {
        const { library, loading } = open(props)
        const before = library().vm
        library().vm.$emit('error', { response: { status: 500, data: { message } } })
        await nextTick()
        const redrawn = library().vm.$ !== before.$
        expect([errorHandler.mock.calls.length, redrawn, refresh.mock.calls.length, loading()]).toEqual(expected)
    })

    it('ignores an error without a response', async () => {
        const { library, loading } = open()
        library().vm.$emit('error', undefined)
        library().vm.$emit('error', { message: 'Network Error' })
        await nextTick()
        expect([loading(), errorHandler.mock.calls.length]).toEqual([true, 0])
    })

    it.each([
        [{ field: 'department.name', direction: 'asc' }, 'department.name'],
        [{ field: 'owner.name', direction: 'desc' }, 'owner'],
        [{ field: '', direction: 'asc' }, 'number'],
    ])('sorts %j on %s', async (sort, column) => {
        const { wrapper, options } = open({ dataColumns: ['department.name', 'number'],
            option: { orderBy: { column: 'number', ascending: false }, sortable: ['department.name', 'owner.name', 'number'] } })
        await nextTick()
        const dropdown = wrapper.findComponent(SortByDropdown)
        expect(dropdown.props('modelValue')).toEqual({ field: 'number', label: 'Number', direction: 'desc' })

        dropdown.vm.$emit('update:modelValue', sort)
        await nextTick()
        const { orderBy } = options()
        expect(orderBy).toEqual({ column, ascending: sort.direction === 'asc' })
        expect(makeRequestAdapter()({ orderBy: column, ascending: orderBy.ascending })['sort-order']).toBe(sort.direction)
    })

    it('a click on a column heading shows in Sort By without loading twice', async () => {
        const { wrapper, library } = open({ option: { sortable: ['name'], headings: { name: 'Name' } } })
        await nextTick()
        const before = library().vm.$
        EventBus.on.mock.calls.find(([event]) => event === 'vue-tables.orders.sorted')[1]({ column: 'name', ascending: false })
        await nextTick()
        expect(wrapper.findComponent(SortByDropdown).props('modelValue')).toEqual({ field: 'name', label: 'Name', direction: 'desc' })
        expect(library().vm.$).toBe(before)
    })

    it('the pager shows the range of the response and asks for the next page', async () => {
        const { wrapper, library } = open({ topPager: true })
        library().vm.$emit('loaded', { data: { data: { total: 25, per_page: 10, current_page: 2, from: 11, to: 20, next_page_url: 'x', prev_page_url: 'y' } } })
        await nextTick()
        expect(wrapper.text()).toContain('11 - 20')
        await wrapper.find('button[aria-label="next"]').trigger('click')
        expect(setPage).toHaveBeenCalledWith(3)
    })

    it('searches with the chosen page size, passes row clicks up and reloads on request', async () => {
        const { wrapper, library } = open({ option: { filterable: true } })
        await wrapper.find('input.globe-search').setValue('INV-1')
        await wrapper.find('input.globe-search').trigger('keyup.enter')
        expect([setLimit.mock.calls, setFilter.mock.calls]).toEqual([[[10]], [['INV-1']]])

        library().vm.$emit('row-click', { row: 1 })
        expect(wrapper.emitted('row-click')).toEqual([[{ row: 1 }]])

        const before = library().vm.$
        globalThis.emitter.on.mock.calls.find(([event]) => event === 'refreshData')[1]()
        await nextTick()
        expect(library().vm.$).not.toBe(before)
    })

    it('unsubscribes everything it subscribed to', () => {
        const { wrapper } = open({ show_pagination: true })
        wrapper.unmount()
        expect(EventBus.off.mock.calls).toEqual(expect.arrayContaining(EventBus.on.mock.calls))
        expect(globalThis.emitter.off.mock.calls).toEqual(expect.arrayContaining(globalThis.emitter.on.mock.calls))
    })
})
