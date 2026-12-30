jest.mock('axios', () => ({ __esModule: true, ...jest.requireActual('axios'), default: Object.assign(jest.requireActual('axios').default, { get: jest.fn() }) }))

import axios from 'axios'
import { mount } from '@vue/test-utils'
import RealDatePicker from 'vue-datepicker-next'
import DateTimePicker from '@/themes/client/components/form/DateTimePicker.vue'
import DynamicSelect from '@/themes/client/components/form/DynamicSelect.vue'
import TextField from '@/themes/client/components/form/TextField.vue'

// the name the test tools find it by
RealDatePicker.displayName = 'DatePicker'

const slot = { template: '<div><slot :classes="{}" /></div>' }
const decodeHtml = v => (v ? v.replace('&amp;', '&') : null)
const global = {
    config: { globalProperties: { lang: k => k, trans: k => k, getSubString: v => v, isRtlLayout: false, decodeHtml } },
    stubs: { ValidationProvider: slot, 'form-field-template': slot, 'mat-icon': true, loader: true },
}
const wait = ms => new Promise(r => setTimeout(r, ms))

describe('client DateTimePicker', () => {
    const DatePicker = { props: ['disabledDate'], emits: ['confirm', 'clear'], template: '<div />' }
    const open = (props, stubs = { DatePicker }) => mount(DateTimePicker, { global: { ...global, stubs: { ...global.stubs, ...stubs } },
        props: { name: 'd', type: 'date', format: 'YYYY-MM-DD', outputFormat: 'YYYY-MM-DD', value: '', onChange: () => {}, ...props } })
    const picked = (value) => {
        const onChange = jest.fn()
        open({ onChange }).findComponent(DatePicker).vm.$emit('confirm', value)
        return onChange.mock.calls[0]
    }

    it('sends each date formatted; a single date and a cleared one as before', () => {
        expect(picked([new Date(2026, 0, 5), new Date(2026, 0, 9)])).toEqual([['2026-01-05', '2026-01-09'], 'd'])
        expect(picked([null, null])).toEqual([['', ''], 'd'])
        expect(picked(new Date(2026, 0, 5))).toEqual(['2026-01-05', 'd'])
        expect(picked(null)).toEqual([null, 'd'])
    })

    it('clearing tells the page', () => {
        const onChange = jest.fn()
        open({ onChange, value: '2026-01-05' }).findComponent(DatePicker).vm.$emit('clear')
        expect(onChange).toHaveBeenCalledWith(null, 'd')
    })

    it('shows an applied range in the box, on load and when it changes', async () => {
        const w = open({ range: true, value: ['2026-01-05', '2026-01-09'] }, {})
        expect(w.find('input').element.value).toBe('2026-01-05 ~ 2026-01-09')
        await w.setProps({ value: ['2026-02-01', '2026-02-03'] })
        expect(w.find('input').element.value).toBe('2026-02-01 ~ 2026-02-03')
        await w.setProps({ value: null })
        expect(w.find('input').element.value).toBe('')
    })

    it('blocks the days outside the allowed range', () => {
        const disabled = open({ notBefore: '2026-01-05', notAfter: '2026-01-09' }).findComponent(DatePicker).props('disabledDate')
        expect([4, 5, 9, 10].map(day => disabled(new Date(2026, 0, day)))).toEqual([true, false, false, true])
    })
})

describe('client DynamicSelect', () => {
    const page = (names, next = null) => ({ data: { data: { data: names.map((name, id) => ({ id, name })), next_page_url: next } } })
    const open = async (props) => {
        const onChange = jest.fn()
        const w = mount(DynamicSelect, { global, props: { name: 'state', label: 'State', value: null, onChange, ...props } })
        await wait(10) // it draws itself a moment after mounting
        return { w, onChange, select: () => w.findComponent('.app-dynamic-select') }
    }
    beforeEach(() => { globalThis.emitter = { on: jest.fn(), off: jest.fn() }; axios.get.mockReset() })

    it('resets only when the parameters really change', async () => {
        const kerala = { id: 1, name: 'Kerala' }
        const { w } = await open({ apiEndpoint: '/states', apiParameters: { country: 'IN' }, value: kerala })
        expect(w.text()).toContain('Kerala')
        await w.setProps({ apiParameters: { country: 'IN' } })
        expect(w.text()).toContain('Kerala')
        await w.setProps({ apiParameters: { country: 'US' } })
        expect(w.text()).not.toContain('Kerala')
    })

    it('searches the server with the parameters and lists the answer', async () => {
        axios.get.mockResolvedValue(page(['Goa', 'Kerala']))
        const { select } = await open({ apiEndpoint: '/states', apiParameters: { country: 'IN' } })
        select().vm.$emit('search', 'a')
        await wait(400)
        expect(axios.get).toHaveBeenCalledWith('/states', { params: { country: 'IN', 'search-query': 'a', page: 1, paginate: 1 } })
        expect(select().props('options').map(o => o.name)).toEqual(['Goa', 'Kerala'])
    })

    it('filters its own list, and a choice reaches the page', async () => {
        const elements = [{ id: 1, name: 'Goa' }, { id: 2, name: 'Kerala' }]
        const { select, onChange } = await open({ elements })
        select().vm.$emit('search', 'ker')
        await wait(400)
        expect(select().props('options')).toEqual([elements[1]])
        select().vm.$emit('update:modelValue', elements[1])
        expect(onChange).toHaveBeenCalledWith(elements[1], 'state')
    })
})

describe('client TextField', () => {
    const open = (props) => mount(TextField, { global, props: { name: 'f', label: 'F', value: '', onChange: () => {}, ...props } })
    const shown = async (newVal, typed, type = 'text') => {
        const w = open({ type, value: typed === newVal ? null : typed })
        if (typed === newVal) await w.find('input').setValue(typed)
        await w.setProps({ value: newVal })
        return w.find('input').element.value
    }

    it('leaves what was typed alone, and decodes only what the page sets', async () => {
        expect(await shown('ab&amp;cd', 'ab&amp;cd')).toBe('ab&amp;cd')
        expect(await shown('A&amp;B', '')).toBe('A&B')
        expect(await shown('a&amp;b', '', 'password')).toBe('a&amp;b')
        expect(await shown(0, 5, 'number')).toBe('0')
        expect(await shown('', 'x')).toBe('')
    })

    it('sends what is typed, and shows an email in lowercase', async () => {
        const onChange = jest.fn()
        const w = open({ onChange, type: 'email' })
        await w.find('input').setValue('Jane@Example.com')
        expect(onChange).toHaveBeenCalledWith('Jane@Example.com', 'f')
        expect(w.find('input').element.value).toBe('jane@example.com')
    })

    it('shows and hides a password', async () => {
        const w = open({ type: 'password', value: 'secret' })
        await w.find('button').trigger('click')
        expect(w.find('input').attributes('type')).toBe('text')
        await w.find('button').trigger('click')
        expect(w.find('input').attributes('type')).toBe('password')
    })

    it('takes the focus when asked to', async () => {
        const w = mount(TextField, { global, attachTo: document.body, props: { name: 'f', label: 'F', value: '', onChange: () => {}, autofocus: true } })
        await wait(10)
        expect(document.activeElement).toBe(w.find('input').element)
        w.unmount()
    })
})
