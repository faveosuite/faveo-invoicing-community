jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))

import { mount } from '@vue/test-utils'
import CategoryList from '@/pages/admin/products/features/CategoryList.vue'

const list = [{ id: 1, name: 'Core', features: 3 }, { id: 2, name: 'Channels', features: 0 }]
const make = () => mount(CategoryList, { props: { categories: list }, global: { stubs: ['AppAlert', 'action-button', 'DeleteModal'] } })

describe('CategoryList.vue', () => {
    afterEach(() => globalThis.mockHttp.reset())

    it('lists each category with its feature count', () => {
        const rows = make().findAll('.todo-list li')
        expect(rows.map(r => r.find('.flex-grow-1').text())).toEqual(['Core', 'Channels'])
        expect(rows[0].find('small').text()).toBe('message.entitlement_category_features')
    })

    it('adds a typed name, and says why an empty or taken name is not added', async () => {
        globalThis.mockHttp.onPost('/entitlement-categories').reply(200, { message: 'ok', data: { categories: [...list, { id: 3, name: 'Limits', features: 0 }] } })
        const wrapper = make()
        await wrapper.vm.add()
        wrapper.vm.newName = 'core'
        await wrapper.vm.add()
        expect(globalThis.mockHttp.history.post).toHaveLength(0)
        expect(wrapper.find('#new-category-error').text()).toBe('message.entitlement_category_duplicate')

        wrapper.vm.newName = ' Limits '
        await wrapper.vm.add()
        expect(JSON.parse(globalThis.mockHttp.history.post[0].data)).toEqual({ name: 'Limits' })
        expect(wrapper.emitted('saved')[0][1]).toBe('Limits')
        expect(wrapper.vm.newName).toBe('')
    })

    it('renames in place', async () => {
        globalThis.mockHttp.onPatch('/entitlement-categories/2').reply(200, { message: 'ok', data: { categories: list } })
        const wrapper = make()
        wrapper.vm.startRename(list[1])
        wrapper.vm.renameValue = 'Chat'
        await wrapper.vm.rename(list[1])
        expect(JSON.parse(globalThis.mockHttp.history.patch[0].data)).toEqual({ name: 'Chat' })
    })

    it('a drag or an arrow key saves the new order; no move, no save', async () => {
        globalThis.mockHttp.onPut('/entitlement-categories/order').reply(200, { data: { categories: [list[1], list[0]] } })
        const wrapper = make()
        wrapper.vm.move(0, -1) // already first
        expect(globalThis.mockHttp.history.put).toHaveLength(0)

        wrapper.vm.move(0, 1)
        await flushPromises()
        expect(JSON.parse(globalThis.mockHttp.history.put[0].data)).toEqual({ ids: [2, 1] })
        expect(wrapper.emitted('saved')[0][0].map(c => c.id)).toEqual([2, 1])
    })
})
