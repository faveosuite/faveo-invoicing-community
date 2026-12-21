jest.mock('@/plugins/axios', () => ({ __esModule: true, default: { get: jest.fn() } }))
jest.mock('intl-tel-input/intlTelInputWithUtils', () => ({ __esModule: true, default: { getAllCountries: () => [] } }))
jest.mock('@/themes/client/helpers/intlTelInputLocale', () => ({ getIntlTelInputLocale: jest.fn() }))

import http from '@/plugins/axios'
import PhoneField from '@/themes/client/components/form/PhoneField.vue'

// The default flag comes from billing (GET /detect-country), never a third party from the browser
const lookup = (ctx = {}) => PhoneField.methods.fetchGeoIpCountryCode.call({ defaultCountry: 'auto', ...ctx })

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
})
