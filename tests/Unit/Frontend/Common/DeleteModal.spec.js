import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'

const onCloseMock = jest.fn()

const mountModal = (props = {}) =>
    mount(DeleteModal, {
        props: {
            showModal: true,
            onClose: onCloseMock,
            deleteUrl: '/delete/1',
            ...props,
        },
        global: {
            plugins: [createTestingPinia()],
            stubs: {
                Teleport: { template: '<div><slot /></div>' },
                AppAlert: true,
                'spinner-loader': true,
            },
        },
    })

describe('DeleteModal.vue', () => {
    let wrapper

    beforeEach(() => {
        jest.clearAllMocks()
        globalThis.mockHttp.onDelete('/delete/1').reply(200, { data: { message: 'Deleted' } })
        wrapper = mountModal()
    })

    it('is a vue instance', () => {
        expect(wrapper.exists()).toBeTruthy()
    })

    it('renders modal content', () => {
        expect(wrapper.find('.modal').exists()).toBe(true)
    })

    it('renders the modal title', () => {
        expect(wrapper.find('.modal-title').text()).toBe('message.delete')
    })

    it('renders custom title when provided', () => {
        wrapper = mountModal({ title: 'Confirm Removal' })
        expect(wrapper.find('.modal-title').text()).toBe('Confirm Removal')
    })

    it('renders the modal message', () => {
        expect(wrapper.find('.modal-body p').text()).toBe('message.confirm_delete_record')
    })

    it('renders custom message when provided', () => {
        wrapper = mountModal({ message: 'Really delete this?' })
        expect(wrapper.find('.modal-body p').text()).toBe('Really delete this?')
    })

    it('calls onClose when cancel button is clicked', async () => {
        await wrapper.find('button.btn-secondary').trigger('click')
        expect(onCloseMock).toHaveBeenCalled()
    })

    it('calls onClose when close (x) button is clicked', async () => {
        await wrapper.find('button.btn-close').trigger('click')
        expect(onCloseMock).toHaveBeenCalled()
    })

    it('renders submit button with danger variant by default', () => {
        expect(wrapper.find('button.btn-danger').exists()).toBe(true)
    })

    it('renders submit button with custom variant', () => {
        wrapper = mountModal({ btnVariant: 'success' })
        expect(wrapper.find('button.btn-success').exists()).toBe(true)
    })

    it('renders custom button label', () => {
        wrapper = mountModal({ btnLabel: 'Yes, delete' })
        expect(wrapper.find('button.btn-danger').text()).toContain('Yes, delete')
    })

    it('emits deleted event on successful delete', async () => {
        await wrapper.find('button.btn-danger').trigger('click')
        await flushPromises()
        expect(wrapper.emitted('deleted')).toBeTruthy()
    })

    it('calls onClose after successful delete', async () => {
        await wrapper.find('button.btn-danger').trigger('click')
        await flushPromises()
        expect(onCloseMock).toHaveBeenCalled()
    })

    it('disables buttons while loading', async () => {
        let resolveReq = null
        globalThis.mockHttp.reset()
        globalThis.mockHttp.onDelete('/delete/1').reply(
            () => new Promise(r => { resolveReq = r })
        )
        wrapper = mountModal()
        // Start submit — don't await so we can check mid-flight state
        wrapper.find('button.btn-danger').trigger('click')
        await wrapper.vm.$nextTick()
        expect(wrapper.find('button.btn-secondary').attributes('disabled')).toBeDefined()
        // Resolve and clean up
        if (resolveReq) resolveReq([200, { data: { message: 'OK' } }])
        await flushPromises()
    })

    it('uses POST method when method prop is post', async () => {
        globalThis.mockHttp.onPost('/delete/1').reply(200, { data: { message: 'OK' } })
        wrapper = mountModal({ method: 'post' })
        await wrapper.find('button.btn-danger').trigger('click')
        await flushPromises()
        expect(wrapper.emitted('deleted')).toBeTruthy()
    })

    it('is a labelled modal dialog', () => {
        const dialog = wrapper.find('dialog')
        // A native, already-open <dialog> (not a div with role="dialog").
        expect(dialog.attributes('open')).toBeDefined()
        expect(dialog.attributes('role')).toBeUndefined()
        expect(dialog.attributes('aria-modal')).toBe('true')
        expect(wrapper.find(`#${dialog.attributes('aria-labelledby')}`).text()).toBe('message.delete')
        expect(wrapper.find('.btn-close').attributes('aria-label')).toBe('message.close')
    })

    it('gives every modal its own title id', () => {
        const other = mountModal()
        const ids = [wrapper, other].map(w => w.find('dialog').attributes('aria-labelledby'))
        expect(ids[0]).toMatch(/^delete-modal-title-\d+$/)
        expect(ids[1]).not.toBe(ids[0])
        other.unmount()
    })

    it('closes on Escape', async () => {
        await wrapper.find('dialog').trigger('keydown', { key: 'Escape' })
        expect(onCloseMock).toHaveBeenCalledTimes(1)
    })

    it('moves focus into the dialog when opened and back to the opener when closed', async () => {
        const opener = document.createElement('button')
        document.body.appendChild(opener)
        opener.focus()
        const modal = mount(DeleteModal, {
            attachTo: document.body,
            props: { showModal: false, onClose: onCloseMock, deleteUrl: '/delete/1' },
            global: {
                plugins: [createTestingPinia()],
                stubs: { Teleport: { template: '<div><slot /></div>' }, AppAlert: true, 'spinner-loader': true },
            },
        })
        await modal.setProps({ showModal: true })
        await flushPromises()
        expect(document.activeElement).toBe(modal.find('button.btn-secondary').element)

        await modal.setProps({ showModal: false })
        await flushPromises()
        expect(document.activeElement).toBe(opener)
        modal.unmount()
        opener.remove()
    })

    it('keeps Tab inside the dialog', async () => {
        const modal = mount(DeleteModal, {
            attachTo: document.body,
            props: { showModal: true, onClose: onCloseMock, deleteUrl: '/delete/1' },
            global: {
                plugins: [createTestingPinia()],
                stubs: { Teleport: { template: '<div><slot /></div>' }, AppAlert: true, 'spinner-loader': true },
            },
        })
        await flushPromises()
        const buttons = modal.findAll('button')
        buttons[buttons.length - 1].element.focus()
        await modal.find('dialog').trigger('keydown', { key: 'Tab' })
        expect(document.activeElement).toBe(buttons[0].element)
        modal.unmount()
    })
})
