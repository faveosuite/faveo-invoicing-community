jest.mock('vue-router', () => ({ RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' } }))

import { mount } from '@vue/test-utils'
import RowMenu from '@/pages/client/orders/components/RowMenu.vue'

describe('RowMenu.vue', () => {
    it('opens with the row actions, runs one, and closes on an outside click', async () => {
        const pay = jest.fn()
        const wrapper = mount(RowMenu, {
            props: { label: 'Actions', items: [{ label: 'View', icon: 'x', to: '/my-invoice/1' }, { label: 'Pay', icon: 'y', action: pay }] },
            attachTo: document.body,
        })
        await wrapper.find('.row-menu-btn').trigger('click')
        const items = () => [...document.querySelectorAll('.row-menu-list .dropdown-item')]
        expect(items().map(i => i.textContent.trim())).toEqual(['View', 'Pay'])

        items()[1].click()
        await wrapper.vm.$nextTick()
        expect(pay).toHaveBeenCalled()
        expect(items()).toHaveLength(0) // a choice closes it

        await wrapper.find('.row-menu-btn').trigger('click')
        document.body.click()
        await wrapper.vm.$nextTick()
        expect(items()).toHaveLength(0)
        wrapper.unmount()
    })
})
