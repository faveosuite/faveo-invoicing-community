jest.mock('@vueform/toggle', () => ({ __esModule: true, default: { template: '<div />', props: ['modelValue', 'value', 'onLabel', 'offLabel'] } }))
jest.mock('@/helpers/extraLogics', () => ({ lang: (key) => key, getIdFromUrl: jest.fn(() => 0) }))
jest.mock('@/helpers/responseHandler', () => ({
    successHandler: jest.fn(),
    errorHandler: jest.fn(),
}))
jest.mock('@/helpers/formUtils.js', () => ({ validateForm: jest.fn(() => Promise.resolve(true)), scrollToFirstError: jest.fn() }))
const mockPush = jest.fn()
jest.mock('vue-router', () => ({ useRouter: () => ({ push: mockPush }), useRoute: () => ({ params: {}, query: {} }) }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { successHandler, errorHandler } from '@/helpers/responseHandler'
import ProductBuildApply from '@/pages/admin/products/ProductBuildApply'

const PRODUCTS_RESPONSE = {
    data: {
        products: [
            {
                name: 'Group A',
                children: [
                    { id: 1, name: 'Product A (plain)' },
                    { id: 2, name: 'Product B (obfuscated)' },
                ],
            },
            {
                name: 'Group B',
                children: [
                    { id: 3, name: 'Product C (source)' },
                ],
            },
        ],
    },
}

const STUBS = [
    'AppAlert', 'action-button', 'AppButton', 'DynamicSelect', 'Switch',
    'TinyMCE', 'TextArea', 'loader', 'inline-loader', 'spinner-loader',
]

describe('ProductBuildApply.vue', () => {
    let wrapper

    beforeEach(async () => {
        jest.useFakeTimers()

        globalThis.mockHttp.onGet(/\/dependency\/products/).reply(200, PRODUCTS_RESPONSE)
        globalThis.mockHttp.onPost(/\/chunkupload/).reply(200, { name: 'uploaded-file.zip' })
        globalThis.mockHttp.onPost(/\/product\/upload-build\/apply/).reply(200, { data: { message: 'Applied' } })

        wrapper = mount(ProductBuildApply, {
            global: {
                plugins: [createTestingPinia()],
                stubs: STUBS,
            },
        })
        await flushPromises()
    })

    afterEach(() => {
        globalThis.mockHttp.reset()
        jest.clearAllMocks()
        jest.useRealTimers()
    })

    // A selected product with a version + a real uploaded file — the exact
    // minimum submit() will accept, used by every "reaches the API" test below.
    async function makeSubmitValid() {
        wrapper.vm.toggleProduct(1)
        wrapper.vm.productVersions[1] = '1.0.0'
        wrapper.vm.form.dependencies = '{"min_php_version": "8.1.0"}'
        wrapper.vm.onFile({ target: { files: [new File(['content'], 'source.zip', { type: 'application/zip' })] } })
        await flushPromises()
    }

    it('is a vue instance', () => {
        expect(wrapper.exists()).toBeTruthy()
    })

    it('fetches grouped products on mount, clears loadingProducts, and defaults to the first group', () => {
        expect(wrapper.vm.loadingProducts).toBe(false)
        expect(wrapper.vm.rawGroups.map(g => g.groupName)).toEqual(['Group A', 'Group B'])
        expect(wrapper.vm.activeView).toBe('Group A')
    })

    it('selectedProductIds starts empty', () => {
        expect(wrapper.vm.selectedProductIds).toEqual([])
    })

    // ── Browsing: one group / everything / selected / search ──────────────
    const visibleIds = () => wrapper.vm.visibleProducts.map(p => p.id)

    it('shows only the open group by default', () => {
        expect(visibleIds()).toEqual([1, 2])
    })

    it('selectView opens another group and clears the search', () => {
        wrapper.vm.productSearch = 'x'
        wrapper.vm.selectView('Group B')
        expect(wrapper.vm.productSearch).toBe('')
        expect(visibleIds()).toEqual([3])
    })

    it('"All products" lists every group, so one tick selects everything', () => {
        wrapper.vm.selectView('__all__')
        expect(visibleIds()).toEqual([1, 2, 3])
        wrapper.vm.toggleAllVisible()
        expect(wrapper.vm.selectedProductIds).toEqual([1, 2, 3])
    })

    it('"All selected" lists the picked products of every group', () => {
        wrapper.vm.toggleProduct(3)
        wrapper.vm.selectView('__selected__')
        expect(visibleIds()).toEqual([3])
    })

    it.each([['plain', [1]], ['product', [1, 2, 3]], ['group b', [3]], ['nonexistent', []]])('search %p looks through every group', (q, ids) => {
        wrapper.vm.productSearch = q
        expect(visibleIds()).toEqual(ids)
    })

    it('"With own version" keeps a row while its version is being retyped', () => {
        wrapper.vm.toggleProduct(1)
        wrapper.vm.productVersions[1] = '1'
        wrapper.vm.selectView('__custom__')
        wrapper.vm.productVersions[1] = ''
        expect(visibleIds()).toEqual([1])
        wrapper.vm.dropBlankVersion(1)
        expect(visibleIds()).toEqual([])
    })

    // ── Selection ──────────────────────────────────────────────────────────
    it('toggleProduct adds an id when not already selected', () => {
        wrapper.vm.toggleProduct(1)
        expect(wrapper.vm.selectedProductIds).toContain(1)
    })

    it('toggleProduct removes an id when already selected', () => {
        wrapper.vm.toggleProduct(1)
        wrapper.vm.toggleProduct(1)
        expect(wrapper.vm.selectedProductIds).not.toContain(1)
    })

    it('toggleProduct clears any existing products field error', () => {
        wrapper.vm.setFieldError('products', 'Select at least one product.')
        wrapper.vm.toggleProduct(1)
        expect(wrapper.vm.errors.products).toBeUndefined()
    })

    it('allVisibleSelected is false until every product in the active group is selected', () => {
        wrapper.vm.toggleProduct(1)
        expect(wrapper.vm.allVisibleSelected).toBe(false)
        wrapper.vm.toggleProduct(2)
        expect(wrapper.vm.allVisibleSelected).toBe(true)
    })

    it('toggleAllVisible selects every product in the active group when not fully selected', () => {
        wrapper.vm.toggleAllVisible()
        expect(wrapper.vm.selectedProductIds).toEqual(expect.arrayContaining([1, 2]))
    })

    it('toggleAllVisible deselects every product in the active group when fully selected', () => {
        wrapper.vm.toggleAllVisible()
        wrapper.vm.toggleAllVisible()
        expect(wrapper.vm.selectedProductIds).not.toEqual(expect.arrayContaining([1, 2]))
    })

    it('toggleAllVisible does not disturb selections from a different group', () => {
        wrapper.vm.toggleProduct(3)
        wrapper.vm.toggleAllVisible()
        expect(wrapper.vm.selectedProductIds).toContain(3)
    })

    // ── Versions: the main one, unless a product has its own ───────────────
    it('changing the main version keeps a version typed for one product', () => {
        wrapper.vm.onMainVersionChange('1.0.0')
        wrapper.vm.productVersions[1] = '5.0.0'
        wrapper.vm.onMainVersionChange('2.0.0')
        expect(wrapper.vm.versionOf(1)).toBe('5.0.0')
        expect(wrapper.vm.versionOf(2)).toBe('2.0.0')
        wrapper.vm.resetVersion(1)
        expect(wrapper.vm.versionOf(1)).toBe('2.0.0')
    })

    it('the bulk version goes only to the selected products shown', () => {
        wrapper.vm.toggleProduct(1)
        wrapper.vm.toggleProduct(3)
        wrapper.vm.bulkVersion = '3.0.0'
        wrapper.vm.applyBulkVersion()
        expect(wrapper.vm.productVersions).toEqual({ 1: '3.0.0' })
    })

    it('products picked after Clear all still get the main version', () => {
        wrapper.vm.onMainVersionChange('1.0.0')
        wrapper.vm.toggleProduct(1)
        wrapper.vm.clearAll()
        expect(wrapper.vm.selectedCount).toBe(0)
        wrapper.vm.toggleProduct(2)
        expect(wrapper.vm.missingCount).toBe(0)
    })

    it('submits the main version for products without their own', async () => {
        await makeSubmitValid()
        wrapper.vm.toggleProduct(3)
        wrapper.vm.onMainVersionChange('2.0.0')
        await wrapper.vm.submit()
        await flushPromises()
        const call = globalThis.mockHttp.history.post.find(r => /\/product\/upload-build\/apply/.test(r.url))
        expect(JSON.parse(call.data).products).toEqual([{ id: 1, version: '1.0.0' }, { id: 3, version: '2.0.0' }])
    })

    // ── submit() validation ────────────────────────────────────────────────
    it('submit sets a products error and skips the API call when nothing is selected', async () => {
        await wrapper.vm.submit()
        await flushPromises()
        expect(wrapper.vm.errors.products).toBeTruthy()
        expect(globalThis.mockHttp.history.post.length).toBe(0)
    })

    it('submit sets a products error when a selected product has no version', async () => {
        wrapper.vm.toggleProduct(1)
        wrapper.vm.form.description = 'A description'
        await wrapper.vm.submit()
        expect(wrapper.vm.errors.products).toBeTruthy()
    })

    it('submit allows a blank description (optional)', async () => {
        wrapper.vm.toggleProduct(1)
        wrapper.vm.productVersions[1] = '1.0.0'
        wrapper.vm.form.description = ''
        await wrapper.vm.submit()
        expect(wrapper.vm.errors.description).toBeFalsy()
    })

    it.each(['', '{}', '[]'])('submit sets a dependencies required error for %p', async (deps) => {
        wrapper.vm.toggleProduct(1)
        wrapper.vm.productVersions[1] = '1.0.0'
        wrapper.vm.form.dependencies = deps
        await wrapper.vm.submit()
        expect(wrapper.vm.errors.dependencies).toBe('validation.product_validate.dependencies_required')
    })

    it('submit sets a dependencies error on invalid JSON', async () => {
        wrapper.vm.toggleProduct(1)
        wrapper.vm.productVersions[1] = '1.0.0'
        wrapper.vm.form.description = 'A description'
        wrapper.vm.form.dependencies = 'not json'
        await wrapper.vm.submit()
        expect(wrapper.vm.errors.dependencies).toBeTruthy()
    })

    it('submit sets fileError when no file has been uploaded for a selected product', async () => {
        wrapper.vm.toggleProduct(1)
        wrapper.vm.productVersions[1] = '1.0.0'
        wrapper.vm.form.description = 'A description'
        await wrapper.vm.submit()
        expect(wrapper.vm.fileError).toBeTruthy()
        expect(globalThis.mockHttp.history.post.length).toBe(0)
    })

    // ── submit() success ─────────────────────────────────────────────────
    it('submits and navigates to /products on success', async () => {
        await makeSubmitValid()

        await wrapper.vm.submit()
        await flushPromises()

        const applyCalls = globalThis.mockHttp.history.post.filter(r => /\/product\/upload-build\/apply/.test(r.url))
        expect(applyCalls.length).toBe(1)
        const body = JSON.parse(applyCalls[0].data)
        expect(body.filename).toBe('uploaded-file.zip')
        expect(body.products).toEqual([{ id: 1, version: '1.0.0' }])
        expect(successHandler).toHaveBeenCalled()
        // router.push is called inside a setTimeout, after the alert has had
        // a chance to show on this page — advance timers to reach it.
        jest.runAllTimers()
        expect(mockPush).toHaveBeenCalledWith('/products')
    })

    it('calls errorHandler with setErrors on API failure', async () => {
        globalThis.mockHttp.onPost(/\/product\/upload-build\/apply/).reply(422, {
            errors: { description: ['Description is required.'] },
        })
        await makeSubmitValid()

        await wrapper.vm.submit()
        await flushPromises()

        expect(errorHandler).toHaveBeenCalledWith(
            expect.anything(),
            'product-build-apply',
            expect.objectContaining({ setErrors: expect.any(Function) }),
        )
    })

    it('sets saving false after submit regardless of outcome', async () => {
        await wrapper.vm.submit()
        await flushPromises()
        expect(wrapper.vm.saving).toBe(false)
    })
})
