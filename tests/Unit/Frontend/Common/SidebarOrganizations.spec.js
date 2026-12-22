jest.mock('vue-router', () => ({ useRoute: () => ({ path: '/dashboard' }) }))

import { mount } from '@vue/test-utils'
import Sidebar from '@/themes/adminlte/components/common/Sidebar.vue'

describe('Sidebar.vue organisations group', () => {
    it('opens from a real button that says whether it is open', async () => {
        const wrapper = mount(Sidebar, { global: { stubs: { RouterLink: { template: '<a><slot /></a>' } } } })
        const toggle = wrapper.find('[data-test="organizations-toggle"]')

        expect(toggle.element.tagName).toBe('BUTTON')
        expect(toggle.attributes('type')).toBe('button')
        expect(toggle.attributes('aria-expanded')).toBe('false')

        await toggle.trigger('click')

        expect(toggle.attributes('aria-expanded')).toBe('true')
        expect(toggle.element.closest('.nav-item').classList).toContain('menu-open')
    })
})
