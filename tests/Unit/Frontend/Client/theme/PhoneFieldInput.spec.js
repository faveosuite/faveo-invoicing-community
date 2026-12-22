// Translations of the picker, not resolvable outside the build
jest.mock('@/themes/client/helpers/intlTelInputLocale', () => ({ getIntlTelInputLocale: () => ({}) }))

// The real picker: its browser file only declares a global
jest.mock('intl-tel-input/intlTelInputWithUtils', () => {
    const file = require('path').resolve('node_modules/intl-tel-input/dist/js/intlTelInputWithUtils.js')
    return { __esModule: true, default: new Function(`${require('fs').readFileSync(file, 'utf8')};return intlTelInput`)() }
})

import { mount, flushPromises } from '@vue/test-utils'
import PhoneField from '@/themes/client/components/form/PhoneField.vue'

describe('client PhoneField input', () => {
    const open = async (value = '') => {
        const onChange = jest.fn()
        const wrapper = mount(PhoneField, { attachTo: document.body, props: { name: 'mobile', value, countryIso: 'in', countryCode: 91, onChange },
            global: { mocks: { lang: k => k, getSubString: v => v, isRtlLayout: false }, directives: { tooltip: () => {} } } })
        await flushPromises()
        return { wrapper, onChange, input: wrapper.find('input.telephone-input-field') }
    }
    const paste = (input, text) => input.trigger('paste', { clipboardData: { getData: () => text } })

    it('another country clears the number on the form too, not only on screen', async () => {
        const { wrapper, onChange, input } = await open('9500575755')
        expect(onChange).not.toHaveBeenCalled() // a saved number survives opening the page
        expect(input.element.value).toBe('9500575755')

        wrapper.vm.iti.setSelectedCountry('us')
        await flushPromises()
        expect(onChange).toHaveBeenCalledWith('', 'mobile')
        expect(input.element.value).toBe('')
        expect(wrapper.emitted('countIso').at(-1)).toEqual(['us'])
        wrapper.unmount()
    })

    it('takes a pasted international number, and one with brackets and dashes', async () => {
        const { wrapper, onChange, input } = await open()
        await paste(input, '+1 (201) 555-0123')
        expect(onChange).toHaveBeenLastCalledWith('2015550123', 'mobile')
        expect(input.element.value).toBe('2015550123')
        expect(wrapper.emitted('countCode').at(-1)).toEqual(['1'])

        input.element.setSelectionRange(0, 10)
        await paste(input, '201-555-0199')
        expect(onChange).toHaveBeenLastCalledWith('2015550199', 'mobile')
        wrapper.unmount()
    })

    it('its label opens the box', async () => {
        const { wrapper, input } = await open()
        expect(wrapper.find('label').attributes('for')).toBe(input.attributes('id'))
        wrapper.unmount()
    })
})
