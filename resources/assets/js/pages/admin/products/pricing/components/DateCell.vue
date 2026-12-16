<template>
    <!-- How long one date lasts on one billing option: not given, the subscription's length, its own length, a fixed day, or never ending -->
    <div class="pp-cell pp-date" :class="{ 'pp-changed-cell': p.isChanged(`date-${d.id}-${r.key}`), 'pp-off': !rule?.ends }">
        <DynamicSelect :name="`ends_${d.id}_${r.key}`" classname="mb-0 pp-ends" :ariaLabel="aria" :elements="ENDS" :clearable="false" :searchable="false" :appendToBody="true"
                       :value="ENDS.find(o => o.id === (rule?.ends ?? ''))" :onChange="o => o && p.setEnds(r.term, d.id, o.id)" />
        <template v-if="rule?.ends === 'custom'">
            <TextField :id="`every-${d.id}-${r.key}`" :name="`every_${d.id}_${r.key}`" type="number" inputmode="numeric" autocomplete="off" classname="mb-0 pp-amount" :ariaLabel="`${aria}: ${__('message.plan_date_every')}`"
                       :error="p.problemAt(`every-${d.id}-${r.key}`, tried) ?? undefined" :value="String(rule.every ?? '')" :onChange="v => (rule.every = v === '' ? '' : Number(v))" />
            <DynamicSelect :name="`unit_${d.id}_${r.key}`" classname="mb-0 pp-unit" :ariaLabel="`${aria}: ${__('message.plan_date_unit')}`" :elements="UNITS" :clearable="false" :searchable="false" :appendToBody="true"
                           :value="UNITS.find(u => u.id === (rule.unit ?? 'day'))" :onChange="o => o && (rule.unit = o.id)" />
        </template>
        <DatePicker v-else-if="rule?.ends === 'fixed'" classname="mb-0 pp-ends" :appendToBody="true" :name="`fixed_${d.id}_${r.key}`" :value="rule.date ?? null" :clearable="false" :onChange="v => (rule.date = v)"
                    :error="p.problemAt(`fixed_${d.id}_${r.key}`, tried) ?? undefined" />
    </div>
</template>

<script setup>
import { computed } from 'vue'
import DatePicker from '@/components/Reusable/FormField/DatePicker.vue'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import { endsChoices, unitChoices } from '../dateRules'

const props = defineProps({
    p:     { type: Object, required: true }, // usePricing
    d:     { type: Object, required: true }, // the date feature
    r:     { type: Object, required: true }, // the billing option: { key, label, term }
    tried: { type: Boolean, default: false },
})
const p = props.p
const rule = computed(() => props.r.term.dates[props.d.id])
const aria = computed(() => `${props.d.label}, ${props.r.label}`)
const ENDS = endsChoices()
const UNITS = unitChoices()
</script>
