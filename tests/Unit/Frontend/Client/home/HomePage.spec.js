import { mount } from '@vue/test-utils'
import HomePage from '@/pages/client/home/HomePage.vue'

const mountWith = (homePage) => {
    document.body.innerHTML = `<div id="app-client" data-home-page='${JSON.stringify(homePage)}'></div>`
    return mount(HomePage, { global: { stubs: ['RouterLink', 'mat-icon'] } })
}

describe('HomePage.vue', () => {
    it('shows the default text and built-in art when nothing is set', () => {
        const wrapper = mountWith({ show: true, title: '', subtitle: '', image: null })
        expect(wrapper.find('h1').text()).toBe('message.home_title')
        expect(wrapper.find('.client-hero-art').exists()).toBe(true)
    })

    it('uses the banner text and image from Portal branding', () => {
        const wrapper = mountWith({ show: true, title: 'Welcome', subtitle: 'Plans for teams', image: 'https://cdn.test/hero.png' })
        expect(wrapper.find('h1').text()).toBe('Welcome')
        expect(wrapper.find('section p').text()).toBe('Plans for teams')
        expect(wrapper.find('.client-hero-art').exists()).toBe(false)
    })

    it('rewords and hides cards from Portal branding; where they go stays the same', () => {
        const wrapper = mountWith({ show: true, plans_title: 'Our plans', account_show: false })
        const titles = wrapper.findAll('strong').map(t => t.text())
        expect(titles).toEqual(['Our plans', 'message.home_quote_title']) // the account card is off
        expect(wrapper.find('a[to="/store"]').exists()).toBe(true)
    })

    it('a card link and icon from Portal branding replace the defaults', () => {
        const wrapper = mountWith({ show: true, plans_url: 'https://partner.example.com', plans_icon: 'fas fa-star', account_url: '/store/3' })
        const outside = wrapper.find('a[href="https://partner.example.com"]')
        expect(outside.exists()).toBe(true)
        expect(outside.find('mat-icon-stub').attributes('icon')).toBe('fas fa-star')
        expect(wrapper.find('a[to="/store/3"]').exists()).toBe(true)
    })
})
