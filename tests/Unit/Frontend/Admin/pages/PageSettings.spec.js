jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))

import { mount, flushPromises } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import PageSettings from '@/pages/admin/pages/PageSettings.vue'

const pages = Array.from({ length: 12 }, (_, i) => ({ id: i + 1, name: `Page ${i + 1}` }))

async function mountWith(defaultPageId) {
    globalThis.mockHttp.onGet(/\/page-settings/).reply(200, { data: { status: true, default_page_id: defaultPageId, pages } })
    const wrapper = mount(PageSettings, {
        global: { plugins: [createTestingPinia()], stubs: ['AppAlert', 'loader', 'action-button', 'DynamicSelect', 'Switch', 'ToolTip'] },
    })
    await flushPromises()
    return wrapper
}

describe('PageSettings.vue', () => {
    it('offers My Invoices plus every page and shows the saved one', async () => {
        const select = (await mountWith(12)).findComponent({ name: 'DynamicSelect' })
        expect(select.props('elements')).toHaveLength(13)
        expect(select.props('value')).toEqual({ id: 12, name: 'Page 12' })
    })

    it('shows My Invoices when no page is picked', async () => {
        const select = (await mountWith(null)).findComponent({ name: 'DynamicSelect' })
        expect(select.props('value').id).toBe('')
    })
})
