import { mount } from '@vue/test-utils'

const mockPush = jest.fn()
const mockPath = '/my-profile/change-password'
jest.mock('vue-router', () => ({
    useRoute: () => ({ path: mockPath }),
    useRouter: () => ({ push: mockPush }),
    RouterView: { template: '<div class="router-view" />' },
    RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' },
}))

import ProfileShell from '@/pages/client/profile/ProfileShell.vue'

describe('ProfileShell.vue', () => {
    it('shows a link per profile section and marks the current route', () => {
        const wrapper = mount(ProfileShell)
        const tabs = wrapper.findAll('nav a')
        expect(tabs).toHaveLength(3)
        expect(tabs[1].classes()).toContain('text-portal-header')
        expect(tabs[1].attributes('aria-current')).toBe('page')
        expect(tabs[2].attributes('href')).toBe('/my-profile/2fa') // real links: Cmd/Ctrl-click works
    })
})
