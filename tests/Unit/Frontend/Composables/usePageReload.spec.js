import { mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter, RouterLink } from 'vue-router'
import { usePageReload } from '@/core/composables/usePageReload.js'

const Menu = {
    setup: () => usePageReload(),
    template: `<nav @click.capture="onMenuClick">
        <RouterLink id="orders" to="/orders"><p>Orders</p></RouterLink>
        <RouterLink id="users" to="/users">Users</RouterLink>
        <a id="group" href="#" @click.prevent>Group</a>
    </nav>`,
}

describe('usePageReload', () => {
    let router, wrapper, before

    beforeEach(async () => {
        router = createRouter({ history: createMemoryHistory(), routes: ['/orders', '/users'].map(path => ({ path, component: { template: '<i/>' } })) })
        await router.push('/orders?q=abc&page=3')
        wrapper = mount(Menu, { global: { plugins: [router], components: { RouterLink }, stubs: { 'router-link': false } } })
        before = wrapper.vm.reloadKey
    })

    it('loads the page again, without its old search, when its own menu link is clicked', async () => {
        await wrapper.find('#orders p').trigger('click')
        await flushPromises()
        expect(wrapper.vm.reloadKey).toBe(before + 1)
        expect(router.currentRoute.value.fullPath).toBe('/orders')
    })

    it('leaves a link to another page to the router', async () => {
        await wrapper.find('#users').trigger('click')
        await flushPromises()
        expect(wrapper.vm.reloadKey).toBe(before)
        expect(router.currentRoute.value.path).toBe('/users')
    })

    it('ignores menu groups and clicks that open a new tab', async () => {
        await wrapper.find('#group').trigger('click')
        await wrapper.find('#orders').trigger('click', { ctrlKey: true })
        await flushPromises()
        expect(wrapper.vm.reloadKey).toBe(before)
    })
})
