import { mount } from '@vue/test-utils'
import FeatureFilterField from '@/pages/admin/orders/components/FeatureFilterField.vue'

const items = [
    { code: 'agents', label: 'Agents', type: 'number', category: 'Limits' },
    { code: 'chat', label: 'Chat', type: 'boolean', category: 'Apps' },
    { code: 'updates', label: 'Updates', type: 'date', category: 'Dates' },
]

const blank = (code) => ({ code, has: 'yes', min: '', max: '', in: [], contains: '', from: '', till: '' })
const select = { code: 'tier', label: 'Tier', type: 'select', options: ['basic', 'pro'] }
const text = { code: 'region', label: 'Region', type: 'text' }

describe('FeatureFilterField.vue', () => {
    const make = (rows = []) => mount(FeatureFilterField, {
        props: { modelValue: rows, items: [...items, select, text] },
        global: { directives: { tooltip: {} }, stubs: ['DatePicker'] },
    })

    it('ticking a feature adds it as "have it", ticking again removes it', async () => {
        const wrapper = make()
        wrapper.vm.toggle(items[0])
        const picked = wrapper.emitted('update:modelValue')[0][0]
        expect(picked).toEqual([blank('agents')])
        await wrapper.setProps({ modelValue: picked })
        wrapper.vm.toggle(items[0])
        expect(wrapper.emitted('update:modelValue')[1][0]).toEqual([])
    })

    it('sums up each feature by its type, and keeps the list order when picking', () => {
        const wrapper = make([{ ...blank('chat'), has: 'no' }])
        expect(wrapper.vm.summary).toBe('message.order_filter_feature_none')
        expect(wrapper.vm.groups.flatMap(g => g.items.map(i => i.code))).toEqual(['agents', 'chat', 'updates', 'tier', 'region']) // as given, not moved
        expect(wrapper.vm.matchText({ ...blank('agents'), min: '6', max: '20' })).toBe('6 – 20')
        expect(wrapper.vm.matchText({ ...blank('agents'), max: '20' })).toBe('≤ 20')
        expect(wrapper.vm.matchText({ ...blank('tier'), in: ['pro', 'basic'] })).toBe('pro / basic')
        expect(wrapper.vm.matchText({ ...blank('region'), contains: 'west' })).toBe('“west”')
        expect(wrapper.vm.matchText({ ...blank('updates'), from: '2027-01-01' })).toBe('message.order_filter_feature_ends_short 2027-01-01 – …')
        expect(wrapper.vm.matchText({ ...blank('updates'), has: 'no' })).toBe('message.order_filter_feature_ended')
        expect(wrapper.vm.matchText(blank('chat'))).toBe('') // plain "have it": no badge
    })

    it('a feature\'s options open as a draft: the list is untouched until Apply', async () => {
        const wrapper = make()
        wrapper.vm.edit(items[0])
        await wrapper.vm.$nextTick()
        expect(wrapper.find('input[type=search]').exists()).toBe(false) // the list is replaced
        expect(wrapper.emitted('update:modelValue')).toBeUndefined() // nothing picked just by opening
        wrapper.vm.draft.op = 'between'
        await wrapper.vm.$nextTick()
        expect(wrapper.findAll('input[type=number]').length).toBe(2)
        wrapper.vm.back()
        await wrapper.vm.$nextTick()
        expect(wrapper.find('input[type=search]').exists()).toBe(true)
        expect(wrapper.emitted('update:modelValue')).toBeUndefined() // Cancel keeps nothing
    })

    it('Apply saves only what the choice uses, and checks the numbers and dates first', () => {
        const wrapper = make()
        const save = (item, draft) => {
            wrapper.vm.edit(item)
            Object.assign(wrapper.vm.draft, draft)
            wrapper.vm.apply()
            return wrapper.emitted('update:modelValue')?.at(-1)?.[0]
        }
        expect(save(items[0], { op: 'min', min: '10', max: '50' })).toEqual([{ ...blank('agents'), min: '10' }]) // max dropped
        expect(save(items[0], { op: 'between', min: '30', max: '5' })).toEqual([{ ...blank('agents'), min: '10' }]) // refused
        expect(wrapper.vm.error).toBe('message.order_filter_feature_min_over_max')
        wrapper.vm.back()
        expect(save(items[0], { op: 'max', max: '' })).toEqual([{ ...blank('agents'), min: '10' }])
        expect(wrapper.vm.error).toBe('message.order_filter_feature_need_number')
        wrapper.vm.back()
        expect(save(items[2], { op: 'between', from: '2027-05-01', till: '2027-01-01' })).toEqual([{ ...blank('agents'), min: '10' }])
        expect(wrapper.vm.error).toBe('message.order_filter_feature_dates_order')
        wrapper.vm.back()
        expect(save(items[2], { op: 'ended', from: '2027-01-01' }).at(-1)).toEqual({ ...blank('updates'), has: 'no' })
    })

    it('reopening a saved row shows its choice; quick ranges fill both dates', () => {
        const wrapper = make([{ ...blank('agents'), max: '20' }, { ...blank('updates'), from: '2027-01-01' }])
        wrapper.vm.edit(items[0])
        expect(wrapper.vm.draft.op).toBe('max')
        wrapper.vm.edit(items[2])
        expect(wrapper.vm.draft.op).toBe('between')
        wrapper.vm.nextDays(30)
        expect(wrapper.vm.draft.from).toMatch(/^\d{4}-\d{2}-\d{2}$/)
        expect(wrapper.vm.draft.till > wrapper.vm.draft.from).toBe(true)
    })

    it('Have / Don\'t picks an on/off feature that way; the lit one again unpicks it', async () => {
        const wrapper = make()
        const set = async (has) => {
            wrapper.vm.setHas(items[1], has)
            await wrapper.setProps({ modelValue: wrapper.emitted('update:modelValue').at(-1)[0] })
            return wrapper.props('modelValue')
        }
        expect(await set('no')).toEqual([{ ...blank('chat'), has: 'no' }])
        expect(await set('yes')).toEqual([blank('chat')])
        expect(await set('yes')).toEqual([])
    })

    it('lists Picked (once any), All and each category, with picked counts; a category shows only its features', async () => {
        const wrapper = make([blank('agents')])
        expect(wrapper.vm.categories.map(c => [c.key, c.count, c.picked])).toEqual([
            ['picked', 1, 0], ['all', 5, 0], ['c:Limits', 1, 1], ['c:Apps', 1, 0], ['c:Dates', 1, 0], ['c:message.features', 2, 0],
        ])
        expect(wrapper.vm.groups.length).toBe(4) // All: under headings

        wrapper.vm.view = 'c:Apps'
        await wrapper.vm.$nextTick()
        expect(wrapper.vm.groups.flatMap(g => g.items.map(i => i.code))).toEqual(['chat'])
        expect(wrapper.text()).toContain('message.order_filter_feature_have') // on/off: Have / Don't right in the row

        wrapper.vm.view = 'picked'
        await wrapper.vm.$nextTick()
        expect(wrapper.vm.groups.flatMap(g => g.items.map(i => i.code))).toEqual(['agents'])
        expect(wrapper.find('button[aria-label^="message.order_filter_feature_how"] .text-truncate').text()).toBe('message.order_filter_feature_yes') // the rule, not "Number"
    })

    it('the search looks through every category', async () => {
        const wrapper = make()
        wrapper.vm.view = 'c:Apps'
        wrapper.find('input[type=search]').setValue('upd')
        await wrapper.vm.$nextTick()
        expect(wrapper.vm.groups.flatMap(g => g.items.map(i => i.code))).toEqual(['updates'])
    })

    it('Remove unpicks the feature and goes back to the list', () => {
        const wrapper = make([blank('agents')])
        wrapper.vm.edit(items[0])
        wrapper.vm.remove(items[0])
        expect(wrapper.vm.open).toBe(null)
        expect(wrapper.emitted('update:modelValue')[0][0]).toEqual([])
    })

    it('searching narrows the categories and their counts', async () => {
        const wrapper = make()
        await wrapper.find('input[type=search]').setValue('a')
        expect(wrapper.vm.categories.map(c => [c.key, c.count])).toEqual([['all', 3], ['c:Limits', 1], ['c:Apps', 1], ['c:Dates', 1]])
    })
})
