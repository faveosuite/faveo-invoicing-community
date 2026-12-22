jest.mock('@/helpers/extraLogics', () => ({ lang: (key) => key, getIdFromUrl: jest.fn(() => 7) }))
jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
jest.mock('@/core/composables/useDateTime', () => ({ useDateTime: () => ({ formatDateTime: (v) => v, formatDate: (v) => v }) }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import VersionsIndex from '../../../../../Resources/js/Pages/Version/VersionsIndex.vue'

describe('VersionsIndex.vue', () => {
    const refresh = jest.fn()
    const render = () => mount(VersionsIndex, {
        global: {
            plugins: [createTestingPinia()],
            stubs: { AppAlert: true, 'table-actions': true, 'action-button': true, DataTable: { template: '<data-table-stub />', methods: { refresh } } },
            directives: { tooltip: () => {} },
        },
    })

    it('sends only the chosen filters, and reset clears them', () => {
        const { vm } = render()
        vm.form.release_type = { id: 'beta', name: 'Beta' }
        vm.apply()
        expect(vm.options.requestAdapter({ orderBy: '', ascending: false, query: ' 2.0 ', limit: 10, page: 3 }))
            .toMatchObject({ release_type: 'beta', 'sort-field': 'id', 'search-query': '2.0', page: 3 })
        vm.reset()
        expect(vm.filters).toEqual({})
        expect(refresh).toHaveBeenCalledTimes(2)
    })

    it('rows link to the version page and to its edit form', () => {
        const { data: [row], count } = render().vm.options.responseAdapter({ data: { data: { data: [{ id: 10, product_id: 3 }], total: 1 } } })
        expect(row).toMatchObject({ view_url: '/versions/10/view', edit_url: '/products/3/versions/10/edit', idVal: 10 })
        expect(count).toBe(1)
    })

    it('marks only a version that is switched off or has no file', () => {
        const badges = (row) => render().vm.options.templates.version_number(null, { id: 1, version_number: 'v1', ...row }).children.filter(c => c?.props?.class?.includes('badge')).map(c => c.children)
        expect(badges({ active: true, has_file: true })).toEqual([])
        expect(badges({ active: false, has_file: false })).toEqual(['inactive', 'no_file'])
    })

    it('says what is known of a version, and a dash for the rest', () => {
        const t = render().vm.options.templates
        expect(t.installed_on(null, { installed_on: 1 })).toBe('installed_on_site')
        expect([t.installed_on(null, { installed_on: 0 }), t.downloads(null, { downloads: 0 }), t.release_type(null, {}), t.product_title(null, {})]).toEqual(['—', '—', '—', '—'])
        expect([t.private(null, { private: true }), t.private(null, { private: false })]).toEqual(['visibility_private', 'visibility_public'])
    })

    it('deletes one version or the ticked ones through the same window', async () => {
        const wrapper = render()
        const { vm } = wrapper
        vm.options.templates.select(null, { id: 4, version_number: 'v4' }).props.onChange()
        vm.options.templates.select(null, { id: 5, version_number: 'v5' }).props.onChange()
        expect(vm.selected).toEqual([4, 5])
        vm.deleting = [...vm.selected]
        await wrapper.vm.$nextTick()
        const popup = wrapper.findComponent({ name: 'VersionDeleteModal' })
        expect(popup.props('ids')).toEqual([4, 5])
        popup.vm.$emit('deleted')
        expect(vm.selected).toEqual([])
        expect(refresh).toHaveBeenCalled()
    })
})
