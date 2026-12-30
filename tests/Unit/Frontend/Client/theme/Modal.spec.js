import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import Modal from '@/themes/client/components/ui/Modal.vue'
import FieldTemplate from '@/themes/client/components/form/FieldTemplate.vue'
import { store } from '@/themes/client/store.js'

const mocks = { $store: store, lang: k => k, trans: k => k, getSubString: v => v, isRtlLayout: false }

describe('client Modal', () => {
    const open = (props = {}) => {
        const onClose = jest.fn()
        const wrapper = mount(Modal, { attachTo: document.body, props: { showModal: true, onClose, ...props }, slots: { title: 'Card', fields: '<input id="card">' }, global: { mocks } })
        return { wrapper, onClose }
    }
    afterEach(() => store.dispatch('unsetValidationError'))

    it('closes with Escape and the button, only while open', async () => {
        const { wrapper, onClose } = open()
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
        await wrapper.find('button[aria-label="close"]').trigger('click')
        expect(onClose).toHaveBeenCalledTimes(2)
        await wrapper.setProps({ showModal: false })
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
        expect(onClose).toHaveBeenCalledTimes(2)
        wrapper.unmount()
    })

    it('stops the page scrolling, and gives the scroll and the focus back', async () => {
        const opener = document.body.appendChild(document.createElement('button'))
        opener.focus()
        const { wrapper } = open({ showModal: false })
        await wrapper.setProps({ showModal: true })
        await nextTick()
        expect(document.body.style.overflow).toBe('hidden')
        expect(wrapper.find('[role="dialog"]').element.contains(document.activeElement)).toBe(true)
        await wrapper.setProps({ showModal: false })
        expect([document.body.style.overflow, document.activeElement]).toEqual(['auto', opener])
        wrapper.unmount()
        opener.remove()
    })

    it('names each dialog by its own title, and is a side panel when very wide', () => {
        const page = mount({ components: { Modal }, template: `<div><Modal showModal><template #title>Card</template></Modal>
            <Modal showModal :containerStyle="{ width: '900px' }"><template #title>Invoice</template></Modal></div>` }, { global: { mocks } })
        const dialogs = page.findAll('[role="dialog"]')
        const titles = dialogs.map(d => page.find(`[id="${d.attributes('aria-labelledby')}"]`).text())
        expect(titles).toEqual(['Card', 'Invoice'])
        expect(dialogs.map(d => d.find('aside').exists())).toEqual([false, true])
        page.unmount()
    })

    it('parks the page errors while open and hands them back', async () => {
        store.dispatch('setValidationError', { name: 'Required' })
        const { wrapper } = open()
        expect({ ...store.getters.getValidationErrors }).toEqual({})
        await wrapper.setProps({ showModal: false })
        expect({ ...store.getters.getValidationErrors }).toEqual({ name: 'Required' })
        wrapper.unmount()
    })

    it('a field shows its own error', async () => {
        const wrapper = mount(FieldTemplate, { props: { name: 'mobile', label: 'Mobile' }, global: { mocks } })
        store.dispatch('setValidationError', { mobile: 'Invalid number' })
        await nextTick()
        expect(wrapper.find('[role="alert"]').text()).toBe('Invalid number')
        store.dispatch('unsetValidationError')
        await nextTick()
        expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    })
})
