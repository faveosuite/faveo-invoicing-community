jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))

import { mount } from '@vue/test-utils'
import FeatureIndex from '@/pages/admin/products/features/FeatureIndex.vue'

async function make() {
    globalThis.mockHttp.onGet('/entitlements').reply(200, { data: { entitlements: [] } })
    globalThis.mockHttp.onGet('/entitlement-categories').reply(200, { data: { categories: [{ id: 1, name: 'Core', features: 2 }] } })
    globalThis.mockHttp.onPost('/entitlements').reply(200, { data: { message: 'ok' } })
    const wrapper = mount(FeatureIndex, {
        global: { stubs: { CategoryList: true, DataTable: { template: '<div />', methods: { refresh() {} } }, AppAlert: true, AppModal: true, DeleteModal: true, 'action-button': true, TextField: true, StaticSelect: true, Checkbox: true, RadioButton: true } },
    })
    wrapper.vm.openEditor()
    Object.assign(wrapper.vm.editing, { label: 'Storage', type: 'number', default_value: '' })
    return wrapper
}

describe('FeatureIndex.vue', () => {
    afterEach(() => globalThis.mockHttp.reset())

    it('a number needs a default or Unlimited ticked; unlimited is saved as empty', async () => {
        const wrapper = await make()
        await wrapper.vm.saveEditor()
        expect(wrapper.vm.errors.default_value).toBe('message.entitlement_limit_required')
        expect(globalThis.mockHttp.history.post).toHaveLength(0)

        wrapper.vm.setLimit('', true)
        await wrapper.vm.saveEditor()
        const sent = JSON.parse(globalThis.mockHttp.history.post[0].data)
        expect(sent).toMatchObject({ code: 'storage', type: 'number', default_value: null })
        expect(sent).not.toHaveProperty('unlimited')
    })

    it('saves an edit or a restore as that one feature, never the whole list', async () => {
        globalThis.mockHttp.onPatch('/entitlements/5').reply(200, { data: { message: 'ok' } })
        const wrapper = await make()
        await flushPromises()
        const gets = globalThis.mockHttp.history.get.length

        wrapper.vm.openEditor({ id: 5, label: 'SLA', code: 'sla', type: 'boolean', default_value: '1', is_active: true })
        await wrapper.vm.saveEditor()
        expect(JSON.parse(globalThis.mockHttp.history.patch[0].data)).toMatchObject({ code: 'sla', label: 'SLA', default_value: '1' })

        await wrapper.vm.restore({ id: 5, label: 'SLA', code: 'sla', type: 'boolean', default_value: '0', is_active: false })
        expect(JSON.parse(globalThis.mockHttp.history.patch[1].data)).toMatchObject({ is_active: true })
        expect(globalThis.mockHttp.history.post).toHaveLength(0)
        expect(globalThis.mockHttp.history.get).toHaveLength(gets) // categories were loaded once
    })

    it('shows a server error on its field', async () => {
        const { errorHandler } = require('@/helpers/responseHandler')
        const wrapper = await make()
        globalThis.mockHttp.onPost('/entitlements').reply(412, { message: { code: ['taken'] } }) // replaces make()'s reply
        wrapper.vm.setLimit('', true)
        await wrapper.vm.saveEditor()
        expect(errorHandler).toHaveBeenCalledWith(expect.anything(), 'entitlement-editor', expect.objectContaining({ setErrors: expect.any(Function) }))
    })

    it('text needs a default', async () => {
        const wrapper = await make()
        Object.assign(wrapper.vm.editing, { type: 'text' })
        await wrapper.vm.saveEditor()
        expect(wrapper.vm.errors.default_value).toBe('message.entitlement_default_required')
        expect(globalThis.mockHttp.history.post).toHaveLength(0)
    })

    it('asks before closing the editor with unsaved changes', async () => {
        const wrapper = await make() // the editor is open with a typed name
        const confirmSpy = jest.spyOn(window, 'confirm').mockReturnValue(false)
        wrapper.vm.closeEditor()
        expect(confirmSpy).toHaveBeenCalledWith('message.unsaved_changes_confirm')
        expect(wrapper.vm.editing).not.toBeNull() // stayed

        wrapper.vm.openEditor()
        wrapper.vm.closeEditor() // nothing changed: closes without asking
        expect(confirmSpy).toHaveBeenCalledTimes(1)
        expect(wrapper.vm.editing).toBeNull()
        confirmSpy.mockRestore()
    })

    it('row buttons name the feature they act on', () => {
        const wrapper = mount(FeatureIndex, { global: { stubs: ['DataTable', 'AppAlert', 'AppModal', 'DeleteModal', 'action-button'] } })
        const buttons = wrapper.vm.tableOptions.templates.action(null, { id: 1, label: 'SLA', is_active: false, in_use: true }).children.filter(Boolean)
        expect(buttons.map(b => b.props['aria-label'])).toEqual(['message.edit SLA', 'message.restore SLA'])
        expect(buttons.every(b => [b.children].flat()[0].props['aria-hidden'] === 'true')).toBe(true)
    })

    it('the Category box lists the categories in order, then Create category, which opens the Categories pop-up to add one', async () => {
        const wrapper = await make()
        await flushPromises()
        expect(wrapper.vm.categoryOptions.map(o => o.name)).toEqual(['Core', 'message.entitlement_category_create'])

        wrapper.vm.pickCategory(wrapper.vm.categoryOptions.at(-1))
        await flushPromises()
        expect(wrapper.vm.managing).toBe('pick')
        expect(wrapper.vm.editing.category).toBe('') // not set to the "Create" choice itself

        wrapper.vm.onCategoriesChanged([{ id: 1, name: 'Core', features: 2 }, { id: 9, name: 'Channels', features: 0 }], 'Channels')
        expect(wrapper.vm.editing.category).toBe('Channels') // the one just added is picked
        expect(wrapper.vm.managing).toBe(false)
    })

    it('filters only on Apply, like the other lists, and Reset clears it', async () => {
        const wrapper = await make()
        await flushPromises()
        const adapter = wrapper.vm.tableOptions.requestAdapter
        wrapper.vm.filterForm.category = { id: 'none', name: 'message.entitlement_category_none' }
        wrapper.vm.filterForm.type = { id: 'number', name: 'Number' }
        expect(adapter({ page: 1, limit: 10 }).category).toBeUndefined()

        wrapper.vm.applyFilter()
        expect(adapter({ page: 1, limit: 10 })).toMatchObject({ category: 'none', type: 'number' })

        wrapper.vm.resetFilter()
        expect(adapter({ page: 1, limit: 10 }).category).toBeUndefined()
    })

    it('a saved category list drops a filter or a pick on a category that was removed', async () => {
        const wrapper = await make()
        await flushPromises()
        wrapper.vm.filterForm.category = { id: 'Core', name: 'Core' }
        wrapper.vm.applyFilter()
        wrapper.vm.editing.category = 'Core'
        wrapper.vm.onCategoriesChanged([{ id: 2, name: 'Channels', features: 0 }])
        expect(wrapper.vm.categories).toEqual([{ id: 2, name: 'Channels', features: 0 }])
        expect(wrapper.vm.activeFilters.category).toBeUndefined()
        expect(wrapper.vm.editing.category).toBe('')
    })
})
