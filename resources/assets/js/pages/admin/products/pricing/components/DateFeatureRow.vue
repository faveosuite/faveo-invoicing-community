<template>
    <!-- A date feature (updates, support…): a feature like the others, but each billing option sets how long it lasts -->
    <li class="list-group-item">
        <span class="fw-bold d-block">{{ feature.label }}</span>
        <p class="text-muted small mb-2">{{ __('message.pricing_date_per_option') }}</p>
        <div class="row g-3">
            <div v-for="t in terms" :key="t.key" class="col-md-4">
                <DynamicSelect :name="`date_${feature.id}_${t.key}`" classname="mb-0" :label="termLabel(t)" :elements="ENDS" :clearable="false" :searchable="false"
                               :value="ENDS.find(o => o.id === (t.dates[feature.id]?.ends ?? '')) ?? null" :onChange="o => o && setEnds(t, feature.id, o.id)" />
                <div v-if="t.dates[feature.id]?.ends === 'custom'" class="row g-2 mt-0">
                    <div class="col-6">
                        <TextField :name="`every_${feature.id}_${t.key}`" type="number" classname="mb-0" :ariaLabel="`${feature.label}, ${termLabel(t)}: ${__('message.plan_date_every')}`"
                                   :value="String(t.dates[feature.id].every ?? '')" :onChange="v => (t.dates[feature.id].every = v === '' ? '' : Number(v))" />
                    </div>
                    <div class="col-6">
                        <DynamicSelect :name="`unit_${feature.id}_${t.key}`" classname="mb-0" :ariaLabel="`${feature.label}, ${termLabel(t)}: ${__('message.plan_date_unit')}`" :elements="UNITS" :clearable="false" :searchable="false"
                                       :value="UNITS.find(u => u.id === t.dates[feature.id].unit) ?? null" :onChange="o => o && (t.dates[feature.id].unit = o.id)" />
                    </div>
                </div>
                <TextField v-if="t.dates[feature.id]?.ends === 'fixed'" :name="`fixed_${feature.id}_${t.key}`" type="date" classname="mb-0 mt-2" :ariaLabel="`${feature.label}, ${termLabel(t)}: ${__('message.date')}`"
                           :value="t.dates[feature.id].date ?? ''" :onChange="v => (t.dates[feature.id].date = v)" />
            </div>
        </div>
    </li>
</template>

<script setup>
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import TextField from '@/components/Reusable/FormField/TextField.vue'

defineProps({
    feature:   { type: Object, required: true },   // { id, label }
    terms:     { type: Array, required: true },    // the options on sale and the trial
    termLabel: { type: Function, required: true },
    setEnds:   { type: Function, required: true },
})

const ENDS = [
    { id: '', name: __('message.pricing_date_not_given') },
    ...['subscription', 'custom', 'month_end', 'year_end', 'fixed', 'never'].map(k => ({ id: k, name: __(`message.plan_date_ends_${k}`) })),
]
const UNITS = ['day', 'month', 'year'].map(u => ({ id: u, name: __(`message.plan_date_unit_${u}`) }))
</script>
