import { mount } from '@vue/test-utils'
import DynamicSelect from '@/themes/client/components/form/DynamicSelect.vue'
import StaticSelect from '@/themes/client/components/form/StaticSelect.vue'

// Set up by the app's own start-up code
window.emitter = { on: () => {}, off: () => {} }
const mocks = { lang: k => k, getSubString: v => v, isRtlLayout: false }

describe('client selects', () => {
    it.each([['dynamic', DynamicSelect], ['static', StaticSelect]])('%s: each label points at its own box', async (kind, Select) => {
        const props = name => ({ name, label: name, elements: [{ id: 1, name: 'A' }], value: kind === 'static' ? '' : null, onChange: () => {} })
        const slot = { template: '<div><slot :classes="{}" /></div>' }
        const w = mount({ components: { Select }, setup: () => ({ a: props('state'), b: props('country') }), template: '<div><Select v-bind="a" /><Select v-bind="b" /></div>' },
            { global: { mocks, directives: { tooltip: () => {} }, stubs: { ValidationProvider: slot } } })
        await new Promise(r => setTimeout(r, 20)) // the dynamic one draws itself a moment later
        const targets = w.findAll('label').map(l => l.attributes('for'))
        expect(new Set(targets).size).toBe(2)
        targets.forEach(id => expect(w.find(`#${id}`).element.matches('input, select')).toBe(true))
    })
})
