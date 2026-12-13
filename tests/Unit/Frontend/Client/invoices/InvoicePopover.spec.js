import { mount } from '@vue/test-utils'
import { RouterLink } from 'vue-router'
import InvoicePopover from '@/pages/client/invoices/components/InvoicePopover.vue'

const mountCard = row => mount(InvoicePopover, {
    props: { row, status: { cls: '', label: row.status }, date: 'Dec 12, 2026' },
    global: { stubs: {
        'mat-icon': true,
        VDropdown: { template: '<div><slot /><slot name="popper" :hide="() => {}" /></div>' },
    } },
})

const UNPAID = { id: 7, number: '9725', status: 'Unpaid', is_partly_paid: true, show_pay: true, show_delete: true,
    grand_total: '₹264.00', paid: '₹100.00', balance: '₹164.00', type: 'purchase', items: [{ name: 'Data Archive', order: null }], orders: [] }

describe('InvoicePopover', () => {
    it('offers Pay Now to checkout, delete, and shows what is still owed', async () => {
        const w = mountCard(UNPAID)
        const pay = w.findAllComponents(RouterLink).find(l => l.text().includes('message.pay_now'))
        expect(pay.vm.$attrs.to).toEqual({ path: '/checkout', query: { invoice: 7 } })
        expect(w.text()).toContain('₹164.00')
        await w.findAll('button').find(b => (b.attributes('aria-label') || '').includes('message.delete')).trigger('click')
        expect(w.emitted('delete')[0][0]).toEqual(UNPAID)
    })

    it('a paid invoice has no Pay Now, no delete and no balance row', () => {
        const w = mountCard({ ...UNPAID, status: 'Paid', is_partly_paid: false, show_pay: false, show_delete: false })
        expect(w.text()).not.toContain('message.pay_now')
        expect(w.html()).not.toContain('message.delete')
        expect(w.text()).not.toContain('message.balance')
    })
})
