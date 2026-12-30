import { mount } from '@vue/test-utils'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import { nextTick } from 'vue'

// jsdom does not implement IntersectionObserver
globalThis.IntersectionObserver = class {
    constructor() {}
    observe() {}
    disconnect() {}
    unobserve() {}
}

const onChangeMock = jest.fn()

const vSelectStub = {
    template: '<div class="v-select-stub"><slot name="option" /><slot name="list-footer" /><slot name="spinner" /><slot name="no-options" :search="\'\'"/></div>',
    props: ['options', 'modelValue', 'label', 'multiple', 'placeholder', 'disabled', 'clearable', 'searchable', 'filterable', 'closeOnSelect', 'taggable', 'pushTags', 'noDrop', 'loading', 'dropdownShouldOpen', 'inputId'],
    emits: ['update:modelValue', 'search', 'search:blur', 'open', 'close'],
}

const mountDynamic = (props = {}) =>
    mount(DynamicSelect, {
        props: {
            name: 'user_id',
            onChange: onChangeMock,
            ...props,
        },
        global: {
            stubs: {
                'v-select': vSelectStub,
                VSelect: vSelectStub,
                loader: true,
                ToolTip: { template: '<span class="tooltip-stub" :message="message"></span>', props: ['message', 'size'] },
                Tooltip: { template: '<span class="tooltip-stub" :message="message"></span>', props: ['message', 'size'] },
            },
        },
    })

describe('DynamicSelect.vue', () => {
    let wrapper

    beforeEach(() => {
        jest.clearAllMocks()
        wrapper = mountDynamic()
    })

    it('is a vue instance', () => {
        expect(wrapper.exists()).toBeTruthy()
    })

    it('renders the mb-3 container', () => {
        expect(wrapper.find('.mb-3').exists()).toBe(true)
    })

    it('does not render label when label is empty', () => {
        expect(wrapper.find('label').exists()).toBe(false)
    })

    it('renders label when label prop is provided', () => {
        wrapper = mountDynamic({ label: 'Select User' })
        expect(wrapper.find('label').text()).toContain('Select User')
    })

    it('renders required asterisk when required is true', () => {
        wrapper = mountDynamic({ label: 'User', required: true })
        expect(wrapper.find('.text-danger').text()).toBe('*')
    })

    it('renders v-select element', () => {
        // v-select is registered globally from vue-select
        expect(wrapper.html()).toContain('v-select')
    })

    it('does not show error when error is not provided', () => {
        expect(wrapper.find('.invalid-feedback').exists()).toBe(false)
    })

    it('shows error message when error prop is provided', () => {
        wrapper = mountDynamic({ error: 'This field is required' })
        expect(wrapper.find('.invalid-feedback').text()).toBe('This field is required')
    })

    it('initializes listElements from elements prop', () => {
        const elements = [{ id: 1, name: 'Alice' }, { id: 2, name: 'Bob' }]
        wrapper = mountDynamic({ elements })
        expect(wrapper.vm.listElements).toEqual(elements)
    })

    it('initializes selectedValue from value prop', () => {
        const value = { id: 1, name: 'Alice' }
        wrapper = mountDynamic({ value })
        expect(wrapper.vm.selectedValue).toEqual(value)
    })

    it('updates selectedValue when value prop changes', async () => {
        const newVal = { id: 2, name: 'Bob' }
        await wrapper.setProps({ value: newVal })
        expect(wrapper.vm.selectedValue).toEqual(newVal)
    })

    it('loads from apiEndpoint when endpoint changes', async () => {
        globalThis.mockHttp.onGet('/api/users').reply(200, {
            data: { data: [{ id: 1, name: 'Alice' }], next_page_url: null },
        })
        wrapper = mountDynamic()
        await wrapper.setProps({ apiEndpoint: '/api/users' })
        await flushPromises()
        expect(wrapper.vm.listElements.length).toBeGreaterThan(0)
    })

    it('defaults multiple to false', () => {
        expect(wrapper.props('multiple')).toBe(false)
    })

    it('defaults clearable to true', () => {
        expect(wrapper.props('clearable')).toBe(true)
    })

    it('defaults searchable to true', () => {
        expect(wrapper.props('searchable')).toBe(true)
    })

    it('defaults disabled to false', () => {
        expect(wrapper.props('disabled')).toBe(false)
    })

    it('defaults optionLabel to name', () => {
        expect(wrapper.props('optionLabel')).toBe('name')
    })

    it('defaults placeholder to Search or Select', () => {
        expect(wrapper.props('placeholder')).toBe('message.search_or_select')
    })

    it('renders tooltip when tooltip prop is provided', () => {
        wrapper = mountDynamic({ label: 'User', tooltip: 'Choose a user' })
        expect(wrapper.find('.tooltip-stub').exists()).toBe(true)
    })

    it('accepts taggable prop', () => {
        wrapper = mountDynamic({ taggable: true })
        expect(wrapper.props('taggable')).toBe(true)
    })

    it('accepts createOption prop', () => {
        const createOption = (t) => ({ name: t })
        wrapper = mountDynamic({ createOption })
        expect(wrapper.props('createOption')).toBe(createOption)
    })

    it('names a label-less select for screen readers', () => {
        wrapper = mountDynamic({ label: '', ariaLabel: 'Currency' })
        expect(wrapper.find('label.visually-hidden').text()).toBe('Currency')
    })

    it('keeps its bottom margin unless classname sets one', () => {
        expect(mountDynamic({}).classes()).toContain('mb-3')
        const inline = mountDynamic({ classname: 'mb-0 w-100' })
        expect(inline.classes()).toEqual(expect.arrayContaining(['mb-0', 'w-100']))
        expect(inline.classes()).not.toContain('mb-3')
    })

    it('keeps the search results when the first page answers after the search', async () => {
        let releaseFirstPage
        globalThis.mockHttp.onGet('/api/staff').reply((config) => {
            if (config.params['search-query']) {
                return [200, { data: { data: [{ id: 20, name: 'Local Admin' }], next_page_url: null } }]
            }
            return new Promise((resolve) => {
                releaseFirstPage = () => resolve([200, { data: { data: [{ id: 11, name: 'First Page Staff' }], next_page_url: null } }])
            })
        })
        wrapper = mountDynamic({ apiEndpoint: '/api/staff' })

        // Open (first page requested, still loading), then type before it answers.
        const opening = wrapper.vm.onOpen()
        wrapper.vm.onSearch('Local')
        wrapper.vm.onSearch.flush()
        await flushPromises()
        expect(wrapper.vm.listElements.map(e => e.id)).toEqual([20])

        // The slow first page arrives last and must not replace the search results.
        releaseFirstPage()
        await opening
        await flushPromises()
        expect(wrapper.vm.listElements.map(e => e.id)).toEqual([20])
        expect(wrapper.vm.isLoading).toBe(false)
    })
})

describe('DynamicSelect.vue accessible name', () => {
    // The real vue-select names its combobox "Search for option" and points the search box at it.
    const mountReal = (props = {}) => mount(DynamicSelect, {
        props: { name: 'add_to_organization', label: 'Add to organisation', onChange: jest.fn(), ...props },
        global: { stubs: { loader: true, ToolTip: true } },
        attachTo: document.body,
    })

    it('names the combobox and the search box by the visible label', async () => {
        const wrapper = mountReal()
        await nextTick()
        const label = wrapper.find('label')
        expect(label.attributes('id')).toBe('add_to_organization-label')
        expect(label.attributes('for')).toBe('add_to_organization')
        expect(wrapper.find('.vs__search').attributes('id')).toBe('add_to_organization')
        expect(wrapper.find('.vs__search').attributes('aria-labelledby')).toBe('add_to_organization-label')
        expect(wrapper.find('.vs__dropdown-toggle').attributes('aria-labelledby')).toBe('add_to_organization-label')
        wrapper.unmount()
    })

    it('keeps the label after the value changes', async () => {
        const wrapper = mountReal({ elements: [{ id: 1, name: 'Acme Ltd' }] })
        await wrapper.setProps({ value: { id: 1, name: 'Acme Ltd' } })
        await nextTick()
        expect(wrapper.find('.vs__search').attributes('aria-labelledby')).toBe('add_to_organization-label')
        wrapper.unmount()
    })

    it('leaves vue-select alone when there is no label', async () => {
        const wrapper = mountReal({ label: '' })
        await nextTick()
        expect(wrapper.find('.vs__search').attributes('aria-labelledby')).toMatch(/__combobox$/)
        wrapper.unmount()
    })
})

describe('DynamicSelect.vue focus after a choice', () => {
    const ORGS = [{ id: 1, name: 'Acme Ltd' }, { id: 2, name: 'Globex Ltd' }]
    const mountReal = (props = {}) => mount(DynamicSelect, {
        props: { name: 'add_to_organization', label: 'Add to organisation', elements: ORGS, onChange: jest.fn(), ...props },
        global: { stubs: { loader: true, ToolTip: true } },
        attachTo: document.body,
    })
    const key = (el, k, keyCode) => el.dispatchEvent(new KeyboardEvent('keydown', { key: k, keyCode, bubbles: true }))
    // The combobox says whether its list is open (the menu itself may still be fading out).
    const isOpen = (wrapper) => wrapper.find('.vs__dropdown-toggle').attributes('aria-expanded') === 'true'

    it('keeps focus on the combobox, with the list closed, after Enter picks an option', async () => {
        const onChange = jest.fn()
        const wrapper = mountReal({ onChange })
        const search = wrapper.find('.vs__search').element
        search.focus()
        await nextTick()
        expect(isOpen(wrapper)).toBe(true)

        key(search, 'ArrowDown', 40)
        key(search, 'Enter', 13)
        await nextTick()
        await nextTick()

        expect(onChange).toHaveBeenCalledWith(ORGS[0], 'add_to_organization')
        expect(document.activeElement).toBe(search)
        expect(isOpen(wrapper)).toBe(false)

        // Typing or an arrow key opens the list again.
        key(search, 'ArrowDown', 40)
        await nextTick()
        expect(isOpen(wrapper)).toBe(true)
        wrapper.unmount()
    })

    it('Tab after a choice leaves the list closed', async () => {
        const wrapper = mountReal()
        const search = wrapper.find('.vs__search').element
        search.focus()
        await nextTick()
        key(search, 'ArrowDown', 40)
        key(search, 'Enter', 13)
        await nextTick()
        await nextTick()
        key(search, 'Tab', 9)
        await nextTick()
        expect(isOpen(wrapper)).toBe(false)
        wrapper.unmount()
    })

    it('keeps focus in the combobox when Clear Selected is pressed (the button goes away)', async () => {
        const onChange = jest.fn()
        const wrapper = mountReal({ onChange, value: ORGS[0] })
        await nextTick()
        const clear = wrapper.find('.vs__clear')
        expect(clear.exists()).toBe(true)

        clear.element.focus()
        await clear.trigger('click')
        await flushPromises()

        expect(onChange).toHaveBeenCalledWith(null, 'add_to_organization')
        // vue-select hides the button once there is nothing to clear; focus must not stay on it.
        expect(wrapper.find('.vs__clear').isVisible()).toBe(false)
        expect(document.activeElement).toBe(wrapper.find('.vs__search').element)
        expect(document.activeElement).not.toBe(document.body)
        expect(isOpen(wrapper)).toBe(false)
        wrapper.unmount()
    })

    it('keeps focus in the combobox when a chip is deselected', async () => {
        const wrapper = mountReal({ multiple: true, value: [ORGS[0], ORGS[1]] })
        await nextTick()
        const deselect = wrapper.find('.vs__deselect')
        deselect.element.focus()
        await deselect.trigger('click')
        await flushPromises()

        expect(wrapper.findAll('.vs__deselect')).toHaveLength(1)
        expect(document.activeElement).toBe(wrapper.find('.vs__search').element)
        wrapper.unmount()
    })

    it('focus() puts focus in the combobox without opening the list', async () => {
        const wrapper = mountReal()
        wrapper.vm.focus()
        await nextTick()
        expect(document.activeElement).toBe(wrapper.find('.vs__search').element)
        expect(isOpen(wrapper)).toBe(false)
        wrapper.unmount()
    })
})
