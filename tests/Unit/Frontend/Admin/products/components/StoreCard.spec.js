import { mount } from '@vue/test-utils'
import { reactive } from 'vue'
import StoreCard from '@/pages/admin/products/components/StoreCard.vue'
import RadioButton from '@/components/Reusable/FormField/RadioButton.vue'

const card = form => mount(StoreCard, { props: { form }, global: { stubs: { ToolTip: true, Tooltip: true }, directives: { tooltip: {} } } })
const radio = (w, name) => w.findAllComponents(RadioButton).find(c => c.props('name') === name)

describe('StoreCard', () => {
    it('asks where it is sold and how it is bought, and saves the same fields', async () => {
        const form = reactive({ hidden: false, add_to_contact: false, highlight: true, invoice_hidden: false })
        const w = card(form)
        expect(radio(w, 'store_shown').props('value')).toBe('shown')
        radio(w, 'store_buy').props('onChange')('contact')
        expect(form.add_to_contact).toBe(true)
        // "Admins can add it to invoices" is invoice_hidden the other way round
        await w.find('input[name="invoice_offered"]').setValue(false)
        expect(form.invoice_hidden).toBe(true)

        radio(w, 'store_shown').props('onChange')('hidden')
        await w.vm.$nextTick()
        expect(form.hidden).toBe(true)
        expect(w.find('input[name="highlight"]').exists()).toBe(false) // "Most popular" is only for what's listed
    })
})
