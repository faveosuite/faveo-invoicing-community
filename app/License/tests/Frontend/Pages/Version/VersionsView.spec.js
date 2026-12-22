jest.mock('@/helpers/extraLogics', () => ({ lang: (key) => key, getIdFromUrl: jest.fn(() => 7) }))
jest.mock('@/helpers/responseHandler', () => ({ successHandler: jest.fn(), errorHandler: jest.fn() }))
jest.mock('@/core/composables/useDateTime', () => ({ useDateTime: () => ({ formatDateTime: (v) => v, formatDate: (v) => v }) }))

import { mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import MockAdapter from 'axios-mock-adapter'
import http from '@/plugins/axios.js'
import { errorHandler } from '@/helpers/responseHandler'
import VersionsView from '../../../../../Resources/js/Pages/Version/VersionsView.vue'

const version = { id: 7, version_number: '2.0.0', product_title: 'Product A', product_id: 3, release_type: 'beta', active: true, has_file: true, installed_on: 2, downloads: 5, inactive_days: 9 }

describe('VersionsView.vue', () => {
    let axiosMock
    const render = async (status = 200, data = version) => {
        axiosMock.onGet('/api/admin/versionView/7').reply(status, { data })
        const wrapper = mount(VersionsView, {
            global: {
                plugins: [createTestingPinia()],
                stubs: { AppAlert: true, 'inline-loader': true, 'router-link': true, Tooltip: true, DataTable: { props: ['url'], template: '<data-table-stub :url="url"><slot name="table-tools" /></data-table-stub>' } },
                directives: { tooltip: () => {} },
            },
        })
        await flushPromises()
        return wrapper
    }

    beforeEach(() => { axiosMock = new MockAdapter(http) })
    afterEach(() => { axiosMock.restore() })

    it('shows the version, and a badge only when something is wrong with it', async () => {
        const wrapper = await render()
        expect(wrapper.text()).toContain('2.0.0')
        expect(wrapper.findAll('.badge')).toHaveLength(0)
        expect((await render(200, { ...version, active: false, has_file: false })).findAll('.badge')).toHaveLength(2)
    })

    it('shows the error and stops loading when the version is not found', async () => {
        const wrapper = await render(404)
        expect(errorHandler).toHaveBeenCalled()
        expect(wrapper.vm.loading).toBe(false)
    })

    it('has a tab for the sites and one for this version\'s checks and downloads', async () => {
        const wrapper = await render()
        expect(wrapper.find('data-table-stub').attributes('url')).toBe('/api/admin/versionInstallations/7')
        await wrapper.findAll('.nav-link')[1].trigger('click')
        expect(wrapper.find('data-table-stub').attributes('url')).toBe('/api/admin/license-logs/downloads')
        await wrapper.find('select').setValue('download')
        expect(wrapper.vm.logOptions.requestAdapter({ page: 2 })).toMatchObject({ version_id: 7, type: 'download', page: 2 })
    })

    it('links a license that exists, and shows an unknown one as text', async () => {
        const { license, siteOptions, logOptions } = (await render()).vm
        expect(license(null, { license_code: 'ABCD0001', license_id: 4 }).props.to).toBe('/licenses/4/view')
        expect(license(null, { license_code: 'ABCD0001' })).toBe('ABCD-0001')
        const dashes = ['installation_domain', 'installation_ip', 'client_email', 'license_code', 'last_check_in'].map(c => siteOptions.templates[c](null, {}))
        expect([...dashes, logOptions.templates.customer(null, {}), logOptions.templates.ip(null, {})]).toEqual(Array(7).fill('—'))
    })
})
