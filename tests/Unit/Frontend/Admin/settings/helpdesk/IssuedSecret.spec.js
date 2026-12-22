import { mount } from '@vue/test-utils'
import IssuedSecret from '@/pages/admin/settings/helpdesk/components/IssuedSecret.vue'

function mountSecret(props = {}) {
    return mount(IssuedSecret, {
        props: { name: 'issued-token', value: 'secret-1', label: 'Token', ...props },
        slots: { default: 'Copy it now' },
    })
}

describe('IssuedSecret.vue', () => {
    const original = navigator.clipboard
    const setClipboard = (value) => Object.defineProperty(navigator, 'clipboard', { value, configurable: true })
    afterEach(() => setClipboard(original))

    it('says "Copied" only once the secret is on the clipboard, and starts over for a new one', async () => {
        const writeText = jest.fn().mockResolvedValue()
        setClipboard({ writeText })
        const wrapper = mountSecret()
        const button = wrapper.find('[data-test="issued-token-copy"]')
        expect(button.text()).toBe('helpdesk.copy')

        await button.trigger('click')
        await flushPromises()
        expect(writeText).toHaveBeenCalledWith('secret-1')
        expect(button.text()).toBe('helpdesk.copied')

        await wrapper.setProps({ value: 'secret-2' })
        expect(button.text()).toBe('helpdesk.copy')
    })

    it('does not claim a copy the browser refused', async () => {
        setClipboard({ writeText: jest.fn().mockRejectedValue(new Error('blocked')) })
        const wrapper = mountSecret()

        await wrapper.find('[data-test="issued-token-copy"]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-test="issued-token-copy"]').text()).toBe('helpdesk.copy')
    })

    it('has a close button only when it can be closed', async () => {
        expect(mountSecret().find('.btn-close').exists()).toBe(false)

        const wrapper = mountSecret({ closable: true })
        await wrapper.find('.btn-close').trigger('click')
        expect(wrapper.emitted('close')).toHaveLength(1)
    })
})
