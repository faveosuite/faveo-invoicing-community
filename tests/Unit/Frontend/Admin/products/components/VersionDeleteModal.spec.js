jest.mock('@/plugins/axios', () => ({ __esModule: true, default: { post: jest.fn(), delete: jest.fn() } }))

import { flushPromises, mount } from '@vue/test-utils'
import http from '@/plugins/axios'
import VersionDeleteModal from '@/components/Reusable/VersionDeleteModal.vue'

const render = () => mount(VersionDeleteModal, {
    props: { ids: [1, 2], onClose: jest.fn(), componentName: 'page' },
    global: { stubs: { DeleteModal: { props: ['deleteData', 'deleteUrl'], template: '<div><slot /></div>' } } },
})

describe('VersionDeleteModal.vue', () => {
    it('says which sites and files the delete touches', async () => {
        http.post.mockResolvedValue({ data: { data: { versions: 2, sites: 3, files_deleted: 1, shared_with: ['Pro', 'Smart'] } } })
        const wrapper = render()
        await flushPromises()
        expect(http.post).toHaveBeenCalledWith('/product/upload-delete-info', { select: [1, 2] })
        expect(wrapper.findAll('li')).toHaveLength(3)
    })

    it('can still delete when the details do not load', async () => {
        http.post.mockRejectedValue(new Error('down'))
        const wrapper = render()
        await flushPromises()
        expect(wrapper.find('ul').exists()).toBe(false)
        expect(wrapper.findComponent({ name: 'VersionDeleteModal' }).exists()).toBe(true)
    })
})
