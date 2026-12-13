import { mount } from '@vue/test-utils'
import RowActions from '@/themes/client/components/table/RowActions.vue'
import { openRow } from '@/themes/client/components/table/rowClick'

const mountActions = props => mount(RowActions, {
    props,
    global: { stubs: { 'mat-icon': true, RouterLink: true, VDropdown: { template: '<div class="dd"><slot /><slot name="popper" :hide="() => {}" /></div>' } } },
})

describe('RowActions', () => {
    it('shows the main action as a labelled button and the rest in the menu, delete last', async () => {
        const del = jest.fn()
        const w = mountActions({
            name: 'Invoice #7',
            primary: { label: 'Pay now', onClick: jest.fn() },
            items: [{ label: 'Delete', icon: 'x', danger: true, onClick: del }, false, { label: 'PDF', icon: 'y', onClick: jest.fn() }],
        })
        expect(w.find('.client-btn-alt').text()).toBe('Pay now')
        expect(w.find('.client-btn-alt').attributes('aria-label')).toBe('Pay now – Invoice #7')
        const rows = w.findAll('[role="menuitem"]')
        expect(rows.map(r => r.text())).toEqual(['PDF', 'Delete'])
        expect(w.find('hr').exists()).toBe(true)
        await rows[1].trigger('click')
        expect(del).toHaveBeenCalled()
    })

    it('puts even a single action behind the menu, so every row has the same shape', () => {
        const w = mountActions({ items: [{ label: 'PDF', icon: 'y', onClick: jest.fn() }] })
        expect(w.find('.dd').exists()).toBe(true)
        expect(w.findAll('[role="menuitem"]').map(r => r.text())).toEqual(['PDF'])
    })
})

describe('openRow', () => {
    it('opens the row, but not from a click on one of its controls', () => {
        const open = jest.fn()
        const handler = openRow(open)
        const cell = document.createElement('td')
        const btn = document.createElement('button')
        cell.appendChild(btn)
        handler({ row: { id: 1 }, event: { target: btn } })
        expect(open).not.toHaveBeenCalled()
        handler({ row: { id: 1 }, event: { target: cell } })
        expect(open).toHaveBeenCalledWith({ id: 1 })
    })
})
