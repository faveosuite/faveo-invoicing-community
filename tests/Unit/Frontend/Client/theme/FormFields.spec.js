import { mount } from '@vue/test-utils'
import DateTimePicker from '@/themes/client/components/form/DateTimePicker.vue'
import DynamicSelect from '@/themes/client/components/form/DynamicSelect.vue'
import TextField from '@/themes/client/components/form/TextField.vue'

describe('client DateTimePicker range', () => {
    const { rangeDates, onDateTimeChange } = DateTimePicker.methods
    const picked = (value) => {
        const onChange = jest.fn()
        onDateTimeChange.call({ count: 0, outputFormat: 'YYYY-MM-DD', onChange, name: 'd' }, value)
        return onChange.mock.calls[0][0]
    }

    it('sends each date formatted; a single date and a cleared one as before', () => {
        expect(picked([new Date(2026, 0, 5), new Date(2026, 0, 9)])).toEqual(['2026-01-05', '2026-01-09'])
        expect(picked([null, null])).toEqual(['', ''])
        expect(picked(new Date(2026, 0, 5))).toBe('2026-01-05')
        expect(picked(null)).toBeNull()
    })

    it('gives the picker local dates for a saved range', () => {
        expect(rangeDates(['2026-01-05', '2026-01-09'])).toEqual([new Date(2026, 0, 5), new Date(2026, 0, 9)])
        expect(rangeDates(null)).toBe('')
    })

    it('shows an applied range in the box, on load and when it changes', async () => {
        const slot = { template: '<div><slot :classes="{}" /></div>' }
        const w = mount(DateTimePicker, {
            props: { name: 'd', type: 'date', range: true, format: 'YYYY-MM-DD', onChange: () => {}, value: ['2026-01-05', '2026-01-09'] },
            global: { config: { globalProperties: { lang: k => k } }, stubs: { ValidationProvider: slot, 'form-field-template': slot } },
        })
        expect(w.find('input').element.value).toBe('2026-01-05 ~ 2026-01-09')
        await w.setProps({ value: ['2026-02-01', '2026-02-03'] })
        expect(w.find('input').element.value).toBe('2026-02-01 ~ 2026-02-03')
    })
})

describe('client DynamicSelect parameters', () => {
    it('resets only when they really change', () => {
        const self = { flushAndRestart: jest.fn() }
        const watcher = DynamicSelect.watch.apiParameters
        window.boolean ??= Boolean
        watcher.call(self, { country: 'IN' }, { country: 'IN' })
        expect(self.flushAndRestart).not.toHaveBeenCalled()
        watcher.call(self, { country: 'US' }, { country: 'IN' })
        expect(self.flushAndRestart).toHaveBeenCalledTimes(1)
    })
})

describe('client TextField value', () => {
    const shown = (newVal, changedValue, type = 'text') => {
        const self = { type, changedValue, decodeHtml: v => (v ? v.replace('&amp;', '&') : null) }
        TextField.watch.value.call(self, newVal)
        return self.changedValue
    }

    it('leaves what was typed alone, and decodes only what the page sets', () => {
        expect(shown('ab&amp;cd', 'ab&amp;cd')).toBe('ab&amp;cd')
        expect(shown('A&amp;B', '')).toBe('A&B')
        expect(shown('a&amp;b', '', 'password')).toBe('a&amp;b')
        expect(shown(0, 0, 'number')).toBe(0)
        expect(shown(0, 5, 'number')).toBe(0)
        expect(shown('', 'x')).toBeNull()
    })
})
