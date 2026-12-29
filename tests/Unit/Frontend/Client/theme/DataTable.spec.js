globalThis.app = { use: jest.fn() }
jest.mock('v-tables-3', () => ({ ServerTable: {}, EventBus: { on: jest.fn(), off: jest.fn() } }))
jest.mock('@/themes/client/helpers/responseHandler', () => ({ errorHandler: jest.fn() }))

const { errorHandler } = require('@/themes/client/helpers/responseHandler')
const { makeRequestAdapter } = require('@/helpers/tableUtils')
const DataTable = require('@/themes/client/components/table/DataTable.vue').default

const table = (overrides = {}) => ({
    optionsObj: {}, styleObj: { display: 'none' }, isLoading: true, loading: true, allMarked: false, disableBox: false,
    showBottomPager: true, show_pagination: false, showTable: false, alertComponentName: '',
    lang: key => key, trans: key => key, h: (tag, props) => ({ tag, props }),
    toggleAll: jest.fn(), onUpdate: jest.fn(), $emit: jest.fn(), $refs: { table: { refresh: jest.fn() } },
    ...overrides,
})
const options = (self) => DataTable.computed.optionsObject.call(self)

describe('client DataTable', () => {
    beforeEach(() => jest.useFakeTimers())
    afterEach(() => { jest.useRealTimers(); errorHandler.mockClear() })

    it('runs the page adapter on the library table and clears the loader once the rows are in', () => {
        const library = {}
        const responseAdapter = jest.fn(function () { return { data: [1, 2], count: 'x', extra: 1, table: this } })
        const self = table({ optionsObj: { responseAdapter } })

        const adapted = options(self).responseAdapter.call(library, { some: 'response' })

        expect(adapted).toEqual({ data: [1, 2], count: 2, extra: 1, table: library })
        expect(adapted.table).toBe(library)
        expect(self.loading).toBe(true)
        jest.runAllTimers()
        expect([self.isLoading, self.loading, self.styleObj.display]).toEqual([false, false, 'block'])
        expect(self.$emit).toHaveBeenCalledWith('loaderState', false)
    })

    it('uses the library response by default and turns a throwing adapter into an empty page', () => {
        const library = { getResponseData: r => r.data }
        expect(options(table()).responseAdapter.call(library, { data: { data: [7], count: '9' } })).toEqual({ data: [7], count: 9 })

        const responseAdapter = () => { throw new Error('bad') }
        expect(options(table({ optionsObj: { responseAdapter } })).responseAdapter({})).toEqual({ data: [], count: 0 })
    })

    it('draws the select-all checkbox without changing the page options', () => {
        const headings = { id: 'ID', name: 'Name' }
        const self = table({ optionsObj: { headings } })
        const box = options(self).headings.id.call({}, jest.fn())

        box.props.onChange({ target: { checked: true } })

        expect(self.allMarked).toBe(true)
        expect(self.toggleAll).toHaveBeenCalledTimes(1)
        expect(headings.id).toBe('ID')
    })

    it.each([
        ['a page alert', { alertComponentName: 'orders' }, 'Failed', [1, 0, 0, true, false]],
        ['no page alert', {}, 'Failed', [0, 1, 0, true, false]],
        ['a stale address', {}, 'Invalid API end-point', [0, 1, 1, true, true]],
    ])('handles a failed request with %s', (_, overrides, message, expected) => {
        const self = table(overrides)
        DataTable.methods.onError.call(self, { response: { status: 500, data: { message } } })
        expect([errorHandler.mock.calls.length, self.onUpdate.mock.calls.length, self.$refs.table.refresh.mock.calls.length,
            self.showTable, self.loading]).toEqual(expected)
    })

    it('ignores an error without a response', () => {
        const self = table()
        DataTable.methods.onError.call(self, undefined)
        DataTable.methods.onError.call(self, { message: 'Network Error' })
        expect([self.showTable, self.loading, self.onUpdate.mock.calls.length]).toEqual([false, true, 0])
    })

    it.each([
        [{ field: 'department.name', direction: 'asc' }, 'department.name'],
        [{ field: 'owner.name', direction: 'asc' }, 'owner'],
        [{ field: '', direction: 'asc' }, 'number'],
    ])('sorts %j on %s', (sort, column) => {
        const self = table({ columnArray: ['department.name'], optionsObj: { orderBy: { column: 'number' } }, flagFor: d => d === 'asc' })
        DataTable.watch.sortBy.call(self, sort)
        expect(self.optionsObj.orderBy).toEqual({ column, ascending: true })
    })

    it('Sort By and the request agree on the direction', () => {
        const { flagFor, directionOf } = DataTable.methods
        expect(['asc', 'desc'].map(d => makeRequestAdapter()({ orderBy: 'date', ascending: flagFor(d) })['sort-order'])).toEqual(['asc', 'desc'])
        expect([true, false].map(directionOf)).toEqual(['asc', 'desc'])
    })
})
