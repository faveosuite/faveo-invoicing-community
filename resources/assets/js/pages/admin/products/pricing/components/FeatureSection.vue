<template>
    <!-- What each billing option gives: features down, options across (and the trial's own column).
         Add-on and extra-unit prices sit in their cell, one box per currency. -->
    <div id="sec-features" class="card card-light mb-3">
        <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
            <h5 class="card-title">{{ __('message.pricing_sec_features') }}</h5>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <!-- A quick start for the trial: copies one option's features into its column, once -->
                <action-button v-if="trial?.status && rows.length && features.length" variant="light" size="sm" class="border" icon="fas fa-copy" :label="__('message.pricing_trial_copy')" @click="copying = true" />
                <action-button v-if="addable.length" variant="light" size="sm" class="border" icon="fas fa-plus" :label="__('message.pricing_feature')" @click="picking = true" />
            </div>
        </div>

        <div class="card-body">
            <CopyTrialModal v-if="copying" :rows="rows" @copy="r => { emit('copy-trial', r); copying = false }" @close="copying = false" />

            <!-- Several features at once: included, or sold as add-ons (each priced in its cell) -->
            <PickModal v-if="picking" :title="__('message.plan_add_features')" :items="addable" :searchText="__('message.plan_find_feature')"
                       :choices="HOW" :choiceTitle="__('message.pricing_how_title')" :listTitle="__('message.pricing_pick_features')" :note="sellNote"
                       :addLabel="n => __('message.pricing_add_features_count', { count: n })"
                       @pick="(ids, how) => { p.addPicked({ ids, asAddon: how === 'addon' }); picking = false }" @close="picking = false" />

            <div v-if="!features.length" class="p-4 text-center text-muted small border rounded-2 bg-light">{{ __('message.plan_features_none_yet') }}</div>

            <!-- Phones: a card per feature, a box per option -->
            <div v-else-if="mobile" class="d-flex flex-column gap-3">
                <div v-for="f in features" :key="f.id" class="p-3 rounded-2 border bg-light bg-opacity-50 d-flex flex-column gap-2">
                    <div class="d-flex align-items-center justify-content-between">
                        <span class="fw-semibold small">{{ f.label }} <span v-if="!f.is_active" class="badge text-bg-secondary">{{ __('message.entitlement_archived') }}</span></span>
                        <action-button v-tooltip="__('message.plan_feature_remove')" :label="`${__('message.plan_feature_remove')}: ${f.label}`" @click="emit('remove', f)" variant="light" class="table_btn" icon="fas fa-trash" :iconOnly="true" />
                    </div>
                    <div v-for="r in rows" :key="r.key" class="p-2 rounded-2 border bg-body">
                        <div class="fw-semibold text-secondary mb-1" style="font-size: .76rem">{{ r.label }}</div>
                        <Cell :f="f" :r="r" />
                    </div>
                    <div v-if="trial?.status" class="p-2 rounded-2 border border-success-subtle bg-success-subtle">
                        <div class="fw-semibold text-success-emphasis mb-1" style="font-size: .76rem">{{ trialHead }}</div>
                        <Cell :f="f" :r="trialRow" />
                    </div>
                </div>
            </div>

            <div v-else class="table-responsive">
                <table class="pp-dt table table-bordered table-striped table-hover align-top mb-0">
                    <thead class="bg-body">
                        <tr>
                            <th>{{ __('message.pricing_col_feature') }}</th>
                            <th v-for="r in rows" :key="r.key" :title="r.label">{{ r.label }}</th>
                            <th v-if="trial?.status" class="text-success-emphasis bg-success-subtle" :title="trialHead">{{ trialHead }}</th>
                            <th class="text-center">{{ __('message.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="f in features" :key="f.id">
                            <td>
                                <div class="fw-semibold">{{ f.label }}
                                    <span v-if="!f.is_active" class="badge text-bg-secondary ms-1" style="font-size: .68rem">{{ __('message.entitlement_archived') }}</span>
                                </div>
                                <div class="text-muted" style="font-size: .74rem">{{ typeName(f) }}</div>
                            </td>
                            <td v-for="r in rows" :key="r.key"><Cell :f="f" :r="r" /></td>
                            <td v-if="trial?.status" class="bg-success-subtle bg-opacity-25"><Cell :f="f" :r="trialRow" /></td>
                            <td class="text-center">
                                <action-button v-tooltip="__('message.plan_feature_remove')" :label="`${__('message.plan_feature_remove')}: ${f.label}`" @click="emit('remove', f)" variant="light" class="table_btn" icon="fas fa-trash" :iconOnly="true" />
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
import { canBeAddon, categoryOf } from '../../plans/planFeatures'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import CopyTrialModal from './CopyTrialModal.vue'
import PickModal from './PickModal.vue'

const props = defineProps({
    p:      { type: Object, required: true },  // usePricing
    all:    { type: Array, required: true },   // every enabled currency: { id, symbol, label }
    tried:  { type: Boolean, default: false },
    mobile: { type: Boolean, default: false },
})
const emit = defineEmits(['remove', 'copy-trial'])

const p = props.p
const rows = computed(() => p.pricedRows.value)
const trial = computed(() => p.trial.value)
const trialHead = computed(() => __('message.pricing_trial_col', { days: trial.value?.days || '?' }))
// The trial's copy pop-up is open
const copying = ref(false)

// The trial as one more column: it sets each feature itself, as the customer picks no plan before trying
const trialRow = computed(() => ({ key: 'trial', label: trialHead.value, term: trial.value }))
// Limits first, then the rest
const features = computed(() => [...p.listed.value.filter(f => f.type === 'number'), ...p.listed.value.filter(f => f.type !== 'number')])
// What can still be added, by category; an add-on can only be a feature that's sold (addPicked includes the rest)
const addable = computed(() => p.addable.value.filter(f => f.type !== 'date').map(f => ({ id: f.id, name: f.label, meta: typeName(f), group: categoryOf(f) })))
const picking = ref(false)
// How the picked features reach customers, each said in full
const HOW = [
    { id: 'included', label: __('message.pricing_how_included'), help: __('message.pricing_how_included_help') },
    { id: 'addon', label: __('message.pricing_how_addon'), help: __('message.pricing_how_addon_help') },
]
// As an add-on, a feature that can't be sold is included instead: said beside it
const sellNote = (item, how) => (how === 'addon' && !canBeAddon(p.features.value.find(f => f.id === item.id) ?? {}) ? __('message.pricing_not_sellable') : '')

const TYPES = { boolean: 'pricing_type_switch', number: 'pricing_type_number', select: 'pricing_type_choice', text: 'pricing_type_text' }
const typeName = f => __(`message.${TYPES[f.type] ?? 'pricing_type_text'}`)
const symbol = cur => props.all.find(c => c.id === cur)?.symbol || cur
const text = v => (v === null || v === undefined ? '' : String(v))
const empty = v => text(v).trim() === ''

// A feature's price on an option, in one currency (an add-on's price, or an extra unit's)
function priceIn(f, r, cur) {
    const byCur = (f.prices[r.term.key] ??= {})
    return (byCur[cur] ??= { unit_price: '', renew_price: '', offer_percent: '' })
}

// One box per currency, the symbol before it
function CurrencyBoxes({ f, r, kind }) {
    return p.currencies.value.flatMap(cur => {
        const pr = priceIn(f, r, cur)
        const id = `${kind}-${f.id}-${r.key}-${cur}`
        const note = p.problemAt(id, props.tried)
        const missing = kind === 'addon' && empty(pr.unit_price)
        return [h('div', { class: 'input-group input-group-sm' }, [
            h('span', { class: ['input-group-text', missing ? 'bg-warning-subtle text-warning-emphasis border-warning' : 'bg-light text-muted'], translate: 'no' }, symbol(cur)),
            h('input', {
                id, name: `price_${f.id}_${r.key}_${cur}`, type: 'number', step: 'any', min: 0, inputmode: 'decimal', autocomplete: 'off',
                class: ['form-control text-end tabular-nums', { 'fw-semibold': kind === 'addon', 'pp-warn bg-warning-subtle border-warning': missing && !note, 'is-invalid': note }], placeholder: kind === 'addon' ? cur : '—',
                'aria-label': `${f.label}, ${r.label}: ${__(kind === 'addon' ? 'message.pricing_addon_price' : 'message.pricing_extra_unit')} ${cur}`,
                value: text(pr.unit_price), onInput: e => { pr.unit_price = e.target.value; if (kind === 'extra') f.buyMore = true },
            }),
        ]), note ? h('div', { class: 'text-danger small fw-semibold' }, note) : null]
    }).filter(Boolean)
}
CurrencyBoxes.props = ['f', 'r', 'kind']


// One feature on one option: included (with its value), a paid add-on, or not offered
function Cell({ f, r }) {
    const cell = p.cellOf(f, r.term)
    const isTrial = !!r.term.is_trial // sells nothing: no add-on, no extra units
    const modes = [
        { id: 'included', name: __('message.pricing_mode_included') },
        ...(canBeAddon(f) && !isTrial ? [{ id: 'optional', name: __('message.pricing_mode_addon') }] : []),
        { id: 'none', name: '—' },
    ]
    // The app's select, coloured by what's chosen (pp-mode-*)
    const parts = [h(DynamicSelect, {
        name: `mode_${f.id}_${r.key}`, classname: `mb-0 pp-mode pp-mode-${cell.mode}`, ariaLabel: `${f.label}, ${r.label}`, elements: modes,
        clearable: false, searchable: false, appendToBody: true,
        value: modes.find(m => m.id === cell.mode) ?? null, onChange: o => o && p.setCell(f, r.term, o.id),
    })]
    if (cell.mode === 'included') {
        const aria = `${f.label}, ${r.label}: ${__('message.pricing_included_amount')}`
        if (f.type === 'number') {
            // Empty: unlimited. A limit can sell extra units; empty price: not sold.
            parts.push(h(TextField, { id: `amount-${f.id}-${r.key}`, name: `amount_${f.id}_${r.key}`, type: 'number', inputmode: 'numeric', autocomplete: 'off', classname: 'mb-0', inputClass: 'form-control-sm text-end fw-semibold tabular-nums',
                error: p.problemAt(`amount-${f.id}-${r.key}`, props.tried) ?? undefined,
                placeholder: __('message.unlimited'), ariaLabel: aria, value: text(cell.value), onChange: v => (cell.value = v === '' ? null : v) }))
            if (cell.value !== null && !isTrial) parts.push(h('div', { class: 'small text-muted mt-1' }, __('message.pricing_extra_each')), ...CurrencyBoxes({ f, r, kind: 'extra' }))
        } else if (f.type === 'select') {
            const options = (f.options ?? []).map(o => ({ id: o, name: o }))
            parts.push(h(DynamicSelect, { name: `value_${f.id}_${r.key}`, classname: 'mb-0', ariaLabel: aria, elements: options, clearable: false, searchable: false, appendToBody: true,
                value: options.find(o => o.id === cell.value) ?? null, onChange: o => o && (cell.value = o.id) }))
        } else if (f.type !== 'boolean') {
            parts.push(h(TextField, { name: `value_${f.id}_${r.key}`, classname: 'mb-0', inputClass: 'form-control-sm', placeholder: __('message.pricing_value'), ariaLabel: aria,
                value: text(cell.value), onChange: v => (cell.value = v) }))
        }
    } else if (cell.mode === 'optional') {
        parts.push(...CurrencyBoxes({ f, r, kind: 'addon' }))
    }
    return h('div', { class: 'd-flex flex-column gap-1' }, parts)
}
Cell.props = ['f', 'r']

</script>
