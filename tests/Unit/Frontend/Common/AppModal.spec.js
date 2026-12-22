import { mount } from '@vue/test-utils'
import AppModal from '@/themes/adminlte/components/common/Modal.vue'

const onClose = jest.fn()

function mountModal(props = {}) {
    return mount(AppModal, {
        attachTo: document.body,
        props: { showModal: false, onClose, ...props },
        slots: {
            title: '<h4>New connection</h4>',
            fields: '<input data-test="field" aria-label="Name">',
            controls: '<button type="button" data-test="save">Save</button>',
        },
    })
}

describe('AppModal (admin theme)', () => {
    let opener
    let wrapper

    beforeEach(() => {
        jest.clearAllMocks()
        opener = document.createElement('button')
        opener.textContent = 'Open'
        document.body.appendChild(opener)
        opener.focus()
    })

    afterEach(() => {
        wrapper?.unmount()
        opener.remove()
    })

    it('is a labelled modal dialog', async () => {
        wrapper = mountModal({ showModal: true })
        await flushPromises()

        const dialog = wrapper.find('dialog')
        // A native, already-open <dialog> (not a div with role="dialog").
        expect(dialog.attributes('open')).toBeDefined()
        expect(dialog.attributes('role')).toBeUndefined()
        expect(dialog.attributes('aria-modal')).toBe('true')
        expect(wrapper.find(`#${dialog.attributes('aria-labelledby')}`).text()).toBe('New connection')
    })

    it('moves focus into the dialog when it opens and back to the opener when it closes', async () => {
        wrapper = mountModal()
        await wrapper.setProps({ showModal: true })
        await flushPromises()

        const dialog = wrapper.find('dialog').element
        expect(dialog.contains(document.activeElement)).toBe(true)

        await wrapper.setProps({ showModal: false })
        await flushPromises()
        expect(document.activeElement).toBe(opener)
    })

    it('closes on Escape pressed anywhere inside the dialog', async () => {
        wrapper = mountModal({ showModal: true })
        await flushPromises()

        await wrapper.find('[data-test="field"]').trigger('keydown', { key: 'Escape' })
        expect(onClose).toHaveBeenCalledTimes(1)
    })

    it('keeps Tab and Shift+Tab inside the dialog', async () => {
        wrapper = mountModal({ showModal: true })
        await flushPromises()

        const buttons = wrapper.findAll('button')
        const first = buttons[0].element // the header close button
        const last = buttons[buttons.length - 1].element

        last.focus()
        await wrapper.find('[data-test="save"]').trigger('keydown', { key: 'Tab' })
        expect(document.activeElement).toBe(first)

        await buttons[0].trigger('keydown', { key: 'Tab', shiftKey: true })
        expect(document.activeElement).toBe(last)

        // From the dialog itself (where focus lands on open), Shift+Tab wraps to the last control.
        wrapper.find('dialog').element.focus()
        await wrapper.find('dialog').trigger('keydown', { key: 'Tab', shiftKey: true })
        expect(document.activeElement).toBe(last)
    })

    it('skips hidden controls, so Tab from the last visible one wraps instead of leaving the dialog', async () => {
        wrapper = mount(AppModal, {
            attachTo: document.body,
            props: { showModal: true, onClose, showControls: false },
            slots: {
                title: '<h4>Merge</h4>',
                fields: '<input data-test="search" aria-label="Search"><button type="button" style="display: none;">Clear</button>',
            },
        })
        await flushPromises()

        const search = wrapper.find('[data-test="search"]')
        search.element.focus()
        await search.trigger('keydown', { key: 'Tab' })
        expect(document.activeElement).toBe(wrapper.find('.btn-close').element)
    })
})
