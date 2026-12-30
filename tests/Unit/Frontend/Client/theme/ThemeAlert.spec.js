import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { useAlertStore } from '@/core/stores/alert'
import { store } from '@/themes/client/store.js'
import Alert from '@/themes/client/components/ui/Alert.vue'

describe('client Alert', () => {
    it('gives each message its full time: the first one\'s timer does not close the second', async () => {
        jest.useFakeTimers()
        setActivePinia(createPinia())
        const wrapper = mount(Alert, { props: { componentName: 'page' }, global: { mocks: { $store: store }, stubs: { 'mat-icon': true } } })
        const say = async (message) => { useAlertStore().setAlert({ message, type: 'danger', component_name: 'page' }); await wrapper.vm.$nextTick() }

        await say('First')
        jest.advanceTimersByTime(5000)
        await say('Second')
        jest.advanceTimersByTime(5000)
        await wrapper.vm.$nextTick()
        expect(wrapper.text()).toContain('Second')
        jest.advanceTimersByTime(2500)
        await wrapper.vm.$nextTick()
        expect(wrapper.find('#alert').exists()).toBe(false)
        jest.useRealTimers()
    })
})
