import { mount } from '@vue/test-utils'
import NotFound from '@/pages/client/errors/NotFound.vue'
import Forbidden from '@/pages/client/errors/Forbidden.vue'
import ServerError from '@/pages/client/errors/ServerError.vue'

const opts = { global: { stubs: { 'router-link': { template: '<a><slot/></a>' }, 'mat-icon': { props: ['icon'], template: '<i :data-icon="icon"></i>' } } } }

describe('client error pages', () => {
    it.each([
        [NotFound, '404', 1],
        [Forbidden, '403', 1],
        [ServerError, '500', 2],
    ])('reads the code out and draws each 0 as a frown', (Page, code, frowns) => {
        const w = mount(Page, opts)
        expect(w.find('h1 .sr-only').text()).toBe(code)
        expect(w.findAll('h1 [data-icon="fa-regular fa-frown"]')).toHaveLength(frowns)
    })

    it('home is the home page, which guests can open too', () => {
        const w = mount(NotFound, { global: { stubs: { ...opts.global.stubs, 'router-link': { props: ['to'], template: '<a :href="to"><slot/></a>' } } } })
        expect(w.find('a').attributes('href')).toBe('/')
    })

    it('only server errors offer retry and support', () => {
        expect(mount(NotFound, opts).find('button').exists()).toBe(false)
        const w = mount(ServerError, opts)
        const back = jest.spyOn(globalThis.history, 'back').mockImplementation(() => {})
        w.find('button').trigger('click')
        expect(back).toHaveBeenCalled()
        expect(w.text()).toContain('message.contact_support')
    })
})
