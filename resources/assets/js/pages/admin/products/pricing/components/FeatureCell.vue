<template>
    <!-- One feature on one billing option (or the trial): included, with its limit or value; a paid add-on; or excluded -->
    <div class="pp-cell" :class="{ 'pp-changed-cell': p.isChanged(`cell-${f.id}-${r.key}`), 'pp-off': cell.mode === 'none' }">
        <!-- First, so it stays put when the box after it comes and goes -->
        <DynamicSelect :name="`mode_${f.id}_${r.key}`" classname="mb-0 pp-select" :ariaLabel="`${f.label}, ${r.label}`" :elements="choices" :clearable="false" :searchable="false" :appendToBody="true"
                       :value="chosen" :onChange="pick" />
        <!-- Empty: unlimited -->
        <TextField v-if="cell.mode === 'included' && f.type === 'number'" :id="`amount-${f.id}-${r.key}`" :name="`amount_${f.id}_${r.key}`" type="number" inputmode="numeric" autocomplete="off" classname="mb-0 pp-amount"
                   :error="p.problemAt(`amount-${f.id}-${r.key}`, tried) ?? undefined" :placeholder="__('message.unlimited')" :ariaLabel="aria" :value="text(cell.value)" :onChange="v => (cell.value = v === '' ? null : v)" />
        <TextField v-else-if="cell.mode === 'included' && f.type !== 'boolean' && !valued" :name="`value_${f.id}_${r.key}`" classname="mb-0 pp-amount" :placeholder="__('message.pricing_value')" :ariaLabel="aria"
                   :value="text(cell.value)" :onChange="v => (cell.value = v)" />
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { canBeAddon } from '../../plans/planFeatures'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'

const props = defineProps({
    p:     { type: Object, required: true }, // usePricing
    f:     { type: Object, required: true },
    r:     { type: Object, required: true }, // one billing option: its key, label and term
    tried: { type: Boolean, default: false },
})
const p = props.p
const cell = computed(() => p.cellOf(props.f, props.r.term))
const aria = computed(() => `${props.f.label}, ${props.r.label}: ${__('message.pricing_included_amount')}`)
const text = v => (v === null || v === undefined ? '' : String(v))

// A feature with set choices lists them in place of "Included". The trial sells nothing: no add-on there.
const valued = computed(() => props.f.type === 'select' && props.f.options?.length > 0)
const choices = computed(() => [
    ...(valued.value ? props.f.options.map(o => ({ id: `value:${o}`, name: o, value: o })) : [{ id: 'included', name: __('message.pricing_mode_included') }]),
    ...(canBeAddon(props.f) && !props.r.term.is_trial ? [{ id: 'optional', name: __('message.pricing_paid_addon') }] : []),
    { id: 'none', name: __('message.pricing_excluded') },
])
const chosen = computed(() => choices.value.find(c => c.id === (valued.value && cell.value.mode === 'included' ? `value:${cell.value.value}` : cell.value.mode)) ?? null)
function pick(o) {
    if (!o) return
    p.setCell(props.f, props.r.term, o.value === undefined ? o.id : 'included')
    if (o.value !== undefined) cell.value.value = o.value
}
</script>
