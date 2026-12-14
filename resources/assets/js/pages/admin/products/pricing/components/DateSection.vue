<template>
    <!-- How long updates, support… last on each billing option. On the trial they end with it. -->
    <div id="sec-dates" class="card card-light mb-3">
        <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
            <h5 class="card-title">{{ __('message.pricing_sec_dates') }}</h5>
            <action-button v-if="addable.length" variant="light" size="sm" class="border" icon="fas fa-plus" :label="__('message.pricing_date')" @click="picking = true" />
        </div>

        <div class="card-body">
            <!-- Several dates at once; each starts as long as the subscription -->
            <PickModal v-if="picking" :title="__('message.pricing_add_dates')" :items="addable" :intro="__('message.pricing_date_intro')"
                       :addLabel="n => __('message.pricing_add_dates_count', { count: n })"
                       @pick="ids => { p.addPicked({ ids, asAddon: false }); picking = false }" @close="picking = false" />

            <div v-if="!dates.length" class="p-4 text-center text-muted small border rounded-2 bg-light">{{ __('message.pricing_no_dates') }}</div>

            <div v-else-if="mobile" class="d-flex flex-column gap-3">
                <div v-for="d in dates" :key="d.id" class="p-3 rounded-2 border bg-light bg-opacity-50 d-flex flex-column gap-2">
                    <div class="d-flex align-items-center justify-content-between">
                        <span class="fw-semibold small">{{ d.label }}</span>
                        <action-button v-tooltip="__('message.plan_feature_remove')" :label="`${__('message.plan_feature_remove')}: ${d.label}`" @click="emit('remove', d)" variant="light" class="table_btn" icon="fas fa-trash" :iconOnly="true" />
                    </div>
                    <div v-for="r in rows" :key="r.key" class="p-2 rounded-2 border bg-body">
                        <div class="fw-semibold text-secondary mb-1" style="font-size: .76rem">{{ r.label }}</div>
                        <Rule :d="d" :r="r" />
                    </div>
                    <div v-if="trial?.status" class="text-success-emphasis small">{{ __('message.pricing_free_trial') }}: {{ __('message.pricing_ends_with_trial') }}</div>
                </div>
            </div>

            <div v-else class="table-responsive">
                <table class="pp-dt table table-bordered table-striped table-hover align-top mb-0">
                    <thead class="bg-body">
                        <tr>
                            <th>{{ __('message.pricing_col_date') }}</th>
                            <th v-for="r in rows" :key="r.key" :title="r.label">{{ r.label }}</th>
                            <th v-if="trial?.status" class="text-success-emphasis bg-success-subtle">{{ __('message.pricing_free_trial') }}</th>
                            <th class="text-center">{{ __('message.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="d in dates" :key="d.id">
                            <td><span class="fw-semibold">{{ d.label }}</span></td>
                            <td v-for="r in rows" :key="r.key"><Rule :d="d" :r="r" /></td>
                            <td v-if="trial?.status" class="bg-success-subtle bg-opacity-25 text-success-emphasis">{{ __('message.pricing_ends_with_trial') }}</td>
                            <td class="text-center">
                                <action-button v-tooltip="__('message.plan_feature_remove')" :label="`${__('message.plan_feature_remove')}: ${d.label}`" @click="emit('remove', d)" variant="light" class="table_btn" icon="fas fa-trash" :iconOnly="true" />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, h } from 'vue'
import DatePicker from '@/components/Reusable/FormField/DatePicker.vue'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import PickModal from './PickModal.vue'
import { endsChoices, unitChoices } from '../dateRules'

const props = defineProps({
    p:      { type: Object, required: true }, // usePricing
    tried:  { type: Boolean, default: false }, // a save was tried: mark what's missing
    mobile: { type: Boolean, default: false },
})
const emit = defineEmits(['remove'])

const p = props.p
const rows = computed(() => p.pricedRows.value)
const trial = computed(() => p.trial.value)
const dates = computed(() => p.listedDates.value)
const addable = computed(() => p.addable.value.filter(f => f.type === 'date').map(f => ({ id: f.id, name: f.label })))

const picking = ref(false)
const ENDS = endsChoices()
const UNITS = unitChoices()

// How one date lasts on one option: not given, the subscription's length, a length given once, a fixed day, or never ending
function Rule({ d, r }) {
    const rule = r.term.dates[d.id]
    const aria = `${d.label}, ${r.label}`
    const parts = [h(DynamicSelect, { name: `ends_${d.id}_${r.key}`, classname: 'mb-0', ariaLabel: aria, elements: ENDS, clearable: false, searchable: false, appendToBody: true,
        value: ENDS.find(o => o.id === (rule?.ends ?? '')) ?? null, onChange: o => o && p.setEnds(r.term, d.id, o.id) })]
    if (rule?.ends === 'custom') {
        const bad = p.problemAt(`every-${d.id}-${r.key}`, props.tried)
        parts.push(h('div', { class: 'd-flex gap-1' }, [
            h(TextField, { id: `every-${d.id}-${r.key}`, name: `every_${d.id}_${r.key}`, type: 'number', inputmode: 'numeric', autocomplete: 'off', classname: 'mb-0', inputStyle: { width: '70px' },
                inputClass: `text-end tabular-nums${bad ? ' is-invalid' : ''}`, ariaLabel: `${aria}: ${__('message.plan_date_every')}`,
                value: String(rule.every ?? ''), onChange: v => (rule.every = v === '' ? '' : Number(v)) }),
            h(DynamicSelect, { name: `unit_${d.id}_${r.key}`, classname: 'mb-0 flex-grow-1', ariaLabel: `${aria}: ${__('message.plan_date_unit')}`, elements: UNITS, clearable: false, searchable: false, appendToBody: true,
                value: UNITS.find(u => u.id === (rule.unit ?? 'day')) ?? null, onChange: o => o && (rule.unit = o.id) }),
        ]))
    }
    if (rule?.ends === 'fixed') {
        parts.push(h(DatePicker, { name: `fixed_${d.id}_${r.key}`, value: rule.date ?? null, clearable: false, onChange: v => (rule.date = v),
            error: p.problemAt(`fixed_${d.id}_${r.key}`, props.tried) ?? undefined }))
    }
    const note = rule?.ends === 'custom' ? p.problemAt(`every-${d.id}-${r.key}`, props.tried) : null
    if (note) parts.push(h('div', { class: 'text-danger small fw-semibold' }, note))
    return h('div', { class: 'd-flex flex-column gap-1' }, parts)
}
Rule.props = ['d', 'r']
</script>
