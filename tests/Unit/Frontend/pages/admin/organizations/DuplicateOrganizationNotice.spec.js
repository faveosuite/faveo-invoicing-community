jest.mock('vue-router', () => {
    const { h } = require('vue')
    return {
        RouterLink: { name: 'RouterLink', props: ['to'], render() { return h('a', { href: String(this.to) }, this.$slots.default?.()) } },
    }
})

import { mount } from '@vue/test-utils'
import DuplicateOrganizationNotice from '@/pages/admin/organizations/components/DuplicateOrganizationNotice.vue'

const MATCHES = { data: { matches: [{ organization: { id: 3, name: 'Sena' }, matched_by: 'name', confidence: 'low' }] } }

function mountNotice(props = {}) {
    return mount(DuplicateOrganizationNotice, { props, global: { stubs: { RouterLink: false, 'router-link': false } } })
}

async function settle() {
    await jest.advanceTimersByTimeAsync(350)
    await flushPromises()
}

describe('DuplicateOrganizationNotice.vue', () => {
    beforeEach(() => jest.useFakeTimers())
    afterEach(() => jest.useRealTimers())

    it('names the organisations that already have the name and links to them', async () => {
        globalThis.mockHttp.onGet(/\/organizations\/lookup/).reply(200, MATCHES)
        const wrapper = mountNotice({ name: ' sena ' })
        await settle()

        expect(globalThis.mockHttp.history.get[0].params).toEqual({ name: 'sena' })
        const notice = wrapper.find('[data-test="duplicate-organization"]')
        expect(notice.element.tagName).toBe('OUTPUT') // implicit role=status
        expect(notice.text()).toContain('organizations.name_exists')
        expect(notice.find('a').attributes('href')).toBe('/organizations/3')
    })

    it('offers each match when asked, and emits the one picked', async () => {
        globalThis.mockHttp.onGet(/\/organizations\/lookup/).reply(200, MATCHES)
        const wrapper = mountNotice({ name: 'Sena', useLabel: 'organizations.add_instead' })
        await settle()

        await wrapper.find('[data-test="duplicate-organization-use"]').trigger('click')
        expect(wrapper.emitted('use')[0][0]).toEqual({ id: 3, name: 'Sena' })
    })

    it('ignores the organisation being edited, short names and failed lookups', async () => {
        globalThis.mockHttp.onGet(/\/organizations\/lookup/).reply(200, MATCHES)
        const self = mountNotice({ name: 'Sena', excludeId: '3' })
        await settle()
        expect(self.find('[data-test="duplicate-organization"]').exists()).toBe(false)

        globalThis.mockHttp.reset()
        const short = mountNotice({ name: 'S' })
        await settle()
        expect(globalThis.mockHttp.history.get).toHaveLength(0)
        expect(short.find('[data-test="duplicate-organization"]').exists()).toBe(false)

        globalThis.mockHttp.onGet(/\/organizations\/lookup/).reply(500)
        const failed = mountNotice({ name: 'Sena' })
        await settle()
        expect(failed.find('[data-test="duplicate-organization"]').exists()).toBe(false)
    })
})
