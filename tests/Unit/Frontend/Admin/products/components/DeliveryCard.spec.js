import { mount } from '@vue/test-utils'
import { reactive } from 'vue'
import DeliveryCard from '@/pages/admin/products/components/DeliveryCard.vue'
import RadioButton from '@/components/Reusable/FormField/RadioButton.vue'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'

const product = over => reactive({
    issues_license: true, downloadable: true, keep_old_downloads: true, downloads_limited_by: '', product_type: 'independent',
    file_source: 'filesystem', github_owner: '', github_repository: '', config_file_path: '', license_file_path: '', product_path: '', ...over,
})
const card = (form, props = {}) => mount(DeliveryCard, {
    props: { form, onChange: (v, n) => { form[n] = v }, dateFeatures: [{ code: 'updates', label: 'Updates' }], ...props },
    global: { stubs: { ToolTip: true }, directives: { tooltip: {} } },
})
const radio = (w, name) => w.findAllComponents(RadioButton).find(c => c.props('name') === name)
const kind = w => radio(w, 'delivery_kind')

describe('DeliveryCard', () => {
    it('reads the kind from the two fields, and choosing one sets them', async () => {
        const form = product()
        const w = card(form)
        expect(kind(w).props('value')).toBe('self_hosted')
        expect(kind(w).props('hint')).toBe('message.delivery_kind_help') // one tooltip explains every choice
        kind(w).props('onChange')('cloud')
        expect([form.issues_license, form.downloadable]).toEqual([true, false])
        form.product_type = 'addon'
        kind(w).props('onChange')('service')
        expect([form.issues_license, form.downloadable]).toEqual([false, false])
        expect(form.product_type).toBe('independent') // a service can't be an add-on: nothing to unlock it on
        kind(w).props('onChange')('self_hosted')
        expect([form.issues_license, form.downloadable]).toEqual([true, true])
    })

    it('shows only what the kind needs, each with its help in words', async () => {
        const self = card(product({ product_type: 'addon' }))
        expect(self.find('input[name="license_file_path"]').exists()).toBe(true) // written into the download
        expect(self.text()).toContain('message.delivery_files')
        // plugin folder, for an add-on, explained in its tooltip
        expect(self.findAllComponents(TextField).find(c => c.props('name') === 'product_path').props('hint')).toBe('message.delivery_plugin_path_help')
        expect(radio(self, 'product_type').props('value')).toBe('addon')
        expect(radio(self, 'download_rule')).toBeUndefined() // nothing ends downloads yet: nothing to ask after

        const hosted = card(product({ downloadable: false }))
        expect(hosted.find('input[name="license_file_path"]').exists()).toBe(false) // nothing is downloaded to put it in
        expect(hosted.text()).not.toContain('message.delivery_files')
        expect(radio(hosted, 'product_type')).toBeDefined() // a hosted product can still be an add-on

        const service = card(product({ issues_license: false, downloadable: false }))
        expect(service.text()).not.toContain('message.delivery_files')
        expect(radio(service, 'product_type')).toBeUndefined() // main product or add-on: only with a license
    })

    it('more than 1 per order only for a service; a licensed kind turns it off', async () => {
        const form = product({ issues_license: false, downloadable: false, can_modify_quantity: true })
        const w = card(form)
        expect(w.find('input[name="can_modify_quantity"]').exists()).toBe(true)
        kind(w).props('onChange')('cloud')
        await w.vm.$nextTick()
        expect(form.can_modify_quantity).toBe(false) // a licensed order makes one license
        expect(w.find('input[name="can_modify_quantity"]').exists()).toBe(false)
    })

    it('the domain lock is for software customers install; the WhatsApp setup for licensed orders', async () => {
        const form = product({ require_domain: true, whatsapp_integration: true })
        const w = card(form)
        expect(w.find('input[name="require_domain"]').exists()).toBe(true)
        expect(w.find('input[name="whatsapp_integration"]').exists()).toBe(true)
        kind(w).props('onChange')('cloud')
        await w.vm.$nextTick()
        expect(form.require_domain).toBe(false) // nothing installed to lock
        expect(w.find('input[name="whatsapp_integration"]').exists()).toBe(true)
        kind(w).props('onChange')('service')
        expect(form.whatsapp_integration).toBe(false)
    })

    it('downloads end with a date feature, then it asks what stays downloadable', async () => {
        const form = product()
        const w = card(form)
        const end = w.findAllComponents(DynamicSelect).find(c => c.props('name') === 'downloads_limited_by')
        expect(end.props('elements').map(o => o.id)).toEqual(['', 'updates']) // never, or a date feature
        end.props('onChange')({ id: 'updates' })
        await w.vm.$nextTick()
        radio(w, 'download_rule').props('onChange')('stop')
        expect([form.downloads_limited_by, form.keep_old_downloads]).toEqual(['updates', false])
        radio(w, 'download_rule').props('onChange')('keep')
        expect(form.keep_old_downloads).toBe(true)
    })

    it('explains the downloads questions in their tooltips, and shows the GitHub fields for GitHub', async () => {
        const w = card(product({ downloads_limited_by: 'updates', file_source: 'github', github_owner: 'faveo', github_repository: 'desk' }), { githubEnabled: true })
        expect(w.findAllComponents(DynamicSelect).find(c => c.props('name') === 'downloads_limited_by').props('tooltip')).toBe('message.delivery_dl_end_help')
        expect(radio(w, 'download_rule').props('hint')).toBe('message.delivery_dl_after_help')
        expect(radio(w, 'download_rule').props('value')).toBe('keep') // limited by Updates, older releases stay
        expect(w.find('input[name="github_owner"]').exists()).toBe(true)
    })

    it('leaving self-hosted drops the GitHub source, so its hidden fields are not required', () => {
        const form = product({ file_source: 'github' })
        kind(card(form, { githubEnabled: true })).props('onChange')('cloud')
        expect(form.file_source).toBe('filesystem')
    })
})
