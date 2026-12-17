// A small stand-in for the full icon list: [class, search words]
jest.mock('@/components/Reusable/FormField/fontawesome-icons.json', () => [
    ['fas fa-cart-shopping', 'cart shopping basket buy checkout'],
    ['fas fa-rocket', 'rocket launch startup'],
    ['far fa-star', 'star favorite rating'],
    ['fab fa-github', 'github code repository'],
])

import { mount, flushPromises } from '@vue/test-utils'
import IconPicker from '@/components/Reusable/FormField/IconPicker.vue'

const mountPicker = (props = {}) => mount(IconPicker, {
    props: { label: 'Icon', name: 'card_icon', onChange: jest.fn(), defaultIcon: 'fas fa-tags', ...props },
    attachTo: document.body,
    global: { stubs: { ToolTip: true, teleport: true } },
})
const openPicker = async wrapper => { await wrapper.find('#icon-picker-card_icon').trigger('click'); await flushPromises() }
const gridNames = wrapper => wrapper.findAll('.d-grid button').map(b => b.attributes('aria-label'))

describe('IconPicker.vue', () => {
    it('shows the default icon until one is chosen, then the chosen one by name', async () => {
        const wrapper = mountPicker()
        expect(wrapper.find('#icon-picker-card_icon').text()).toBe('message.default')
        expect(wrapper.find('#icon-picker-card_icon i').classes()).toContain('fa-tags')
        await wrapper.setProps({ value: 'fas fa-cart-shopping' })
        expect(wrapper.find('#icon-picker-card_icon').text()).toBe('cart shopping')
        wrapper.unmount()
    })

    it('opens a panel with every icon, the chosen one marked', async () => {
        const wrapper = mountPicker({ value: 'fas fa-rocket' })
        await openPicker(wrapper)
        expect(gridNames(wrapper)).toEqual(['cart shopping', 'rocket', 'star', 'github'])
        expect(wrapper.find('.d-grid [aria-pressed="true"]').attributes('aria-label')).toBe('rocket')
        expect(wrapper.text()).toContain('message.icon_picker_count')
        wrapper.unmount()
    })

    it('search uses the icon search words, and the style filter narrows to solid, outline or brands', async () => {
        const wrapper = mountPicker()
        await openPicker(wrapper)
        await wrapper.find('input[type="search"]').setValue('basket')
        expect(gridNames(wrapper)).toEqual(['cart shopping']) // found by a search word, not the name

        await wrapper.find('input[type="search"]').setValue('')
        await wrapper.findAll('[role="dialog"] .btn-sm').find(b => b.text() === 'message.icon_picker_brands').trigger('click')
        expect(gridNames(wrapper)).toEqual(['github'])
        wrapper.unmount()
    })

    it('picking an icon or "Default" reports it and closes; Escape and a click outside close too', async () => {
        const onChange = jest.fn()
        const wrapper = mountPicker({ onChange, value: 'fas fa-rocket' })
        await openPicker(wrapper)
        await wrapper.find('.d-grid button[aria-label="star"]').trigger('click')
        expect(onChange).toHaveBeenLastCalledWith('far fa-star', 'card_icon')
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)

        await openPicker(wrapper)
        await wrapper.findAll('[role="dialog"] .btn-sm').find(b => b.text().includes('message.default')).trigger('click')
        expect(onChange).toHaveBeenLastCalledWith('', 'card_icon')

        await openPicker(wrapper)
        await wrapper.find('[role="dialog"]').trigger('keydown', { key: 'Escape' })
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)

        await openPicker(wrapper)
        document.body.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }))
        await flushPromises()
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
        expect(onChange).toHaveBeenCalledTimes(2)
        wrapper.unmount()
    })
})
