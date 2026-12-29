jest.mock('@/plugins/axios', () => ({ __esModule: true, default: { get: jest.fn() } }))
jest.mock('intl-tel-input/intlTelInputWithUtils', () => ({ __esModule: true, default: Object.assign(jest.fn(), { getAllCountries: () => [] }) }))
jest.mock('@/themes/client/helpers/intlTelInputLocale', () => ({ getIntlTelInputLocale: jest.fn() }))

import http from '@/plugins/axios'
import intlTelInput from 'intl-tel-input/intlTelInputWithUtils'
import { mount } from '@vue/test-utils'
import { getIntlTelInputLocale } from '@/themes/client/helpers/intlTelInputLocale'
import PhoneField from '@/themes/client/components/form/PhoneField.vue'

// The default flag comes from billing (GET /detect-country), never a third party from the browser
const lookup = (props = {}) => {
    intlTelInput.mockReturnValue({ promise: Promise.resolve(), getSelectedCountry: () => null, destroy: () => {} })
    mount(PhoneField, { props: { name: 'mobile', value: '', countryCode: null, onChange: () => {}, ...props },
        global: { mocks: { lang: k => k, getSubString: v => v, isRtlLayout: false } } })
    return intlTelInput.mock.calls.at(-1)[1].initialCountryLookup()
}

describe('client PhoneField default country', () => {
    beforeEach(() => http.get.mockReset())

    it('uses the country billing detects', async () => {
        http.get.mockResolvedValue({ data: { data: { country: { code: 'IN' } } } })

        await expect(lookup()).resolves.toBe('in')
        expect(http.get).toHaveBeenCalledWith('/detect-country')
    })

    it('falls back to us, or the configured country, when billing does not know it', async () => {
        http.get.mockResolvedValue({ data: { data: { country: null } } })
        await expect(lookup()).resolves.toBe('us')

        http.get.mockRejectedValue(new Error('down'))
        await expect(lookup({ defaultCountry: 'gb' })).resolves.toBe('gb')
    })

    it('shows the country list in the language of the page', async () => {
        http.get.mockResolvedValue({ data: {} })
        document.documentElement.lang = 'fr'
        await lookup()
        expect(getIntlTelInputLocale).toHaveBeenLastCalledWith('fr')
        document.documentElement.lang = ''
    })
})
