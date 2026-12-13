<template>
    <!-- One feature with something to set: its value (included) and its prices (extra units or add-on).
         An add-on folds to one line with its prices in the previewed currency. -->
    <li class="list-group-item">
        <div class="row g-2 align-items-center">
            <div class="col-12 col-md">
                <button v-if="addon" type="button" class="btn btn-link p-0 text-reset text-decoration-none text-start d-flex align-items-center gap-2"
                        :aria-expanded="open" :aria-controls="open ? `addon_${feature.id}` : undefined" @click="open = !open">
                    <i class="fas small text-muted" :class="open ? 'fa-chevron-down' : 'fa-chevron-right'" aria-hidden="true"></i>
                    <span class="text-break fw-bold">{{ feature.label }}</span>
                </button>
                <span v-else class="text-break fw-bold">{{ feature.label }}</span>
                <span v-if="!feature.is_active" class="badge bg-secondary ms-1">{{ __('message.entitlement_archived') }}</span>
                <small v-if="addon" class="d-block text-muted">
                    {{ categoryOf(feature) }} · <span :class="{ 'text-danger': summary.missing }">{{ summary.text }}</span>
                </small>
            </div>

            <div class="col-auto text-nowrap">
                <button v-if="feature.mode === 'included' && canBeAddon(feature)" type="button" class="btn btn-tool" :aria-label="`${__('message.pricing_sell_addon')}: ${feature.label}`"
                        @click="emit('addon')"><i class="fas fa-tag me-1" aria-hidden="true"></i>{{ __('message.pricing_sell_addon') }}</button>
                <button v-if="addon" type="button" class="btn btn-tool" :aria-label="`${__('message.pricing_move_included')}: ${feature.label}`"
                        @click="emit('include')"><i class="fas fa-check me-1" aria-hidden="true"></i>{{ __('message.pricing_move_included') }}</button>
                <button type="button" class="btn btn-tool" v-tooltip="__('message.plan_feature_remove')"
                        :aria-label="`${__('message.plan_feature_remove')}: ${feature.label}`" @click="emit('remove')"><i class="fas fa-trash" aria-hidden="true"></i></button>
            </div>
        </div>


        <!-- What the plan includes, as labelled fields under the name -->
        <div v-if="feature.mode === 'included'" class="row g-3 mt-0 align-items-start">
            <template v-if="feature.type === 'number'">
                <div class="col-md-4">
                    <TextField v-if="feature.value !== null" :name="`value_${feature.id}`" type="number" classname="mb-1" :label="__('message.pricing_included_amount')"
                               :value="String(feature.value ?? '')" :onChange="v => (feature.value = v)" />
                    <template v-else>
                        <span class="form-label fw-bold d-block small">{{ __('message.pricing_included_amount') }}</span>
                    </template>
                    <Checkbox :name="`unl_${feature.id}`" classname="mb-0" :label="__('message.unlimited')" :value="feature.value === null"
                              :onChange="on => emit('unlimited', on)" />
                </div>
                <div v-if="trial?.status" class="col-md-4">
                    <TextField :name="`trial_${feature.id}`" type="number" classname="mb-0" :label="__('message.pricing_during_trial')" :placeholder="__('message.pricing_same_as_plan')"
                               :value="String(feature.trial_value ?? '')" :onChange="v => (feature.trial_value = v)" />
                </div>
                <div v-if="feature.value !== null" class="col-md-4">
                    <span class="form-label fw-bold d-block small">{{ __('message.pricing_extra') }}</span>
                    <Checkbox :name="`more_${feature.id}`" classname="mb-0" :label="__('message.plan_feature_buy_more')"
                              :value="!!feature.buyMore" :onChange="on => (feature.buyMore = on)" />
                </div>
            </template>
            <template v-else>
                <div class="col-md-6">
                    <DynamicSelect v-if="feature.type === 'select'" :name="`value_${feature.id}`" classname="mb-0" :label="__('message.pricing_included_amount')"
                                   :elements="choices" :value="choices.find(o => o.id === feature.value) ?? null" :clearable="false" :onChange="o => o && (feature.value = o.id)" />
                    <TextField v-else :name="`value_${feature.id}`" classname="mb-0" :label="__('message.pricing_included_amount')" :value="String(feature.value ?? '')" :onChange="v => (feature.value = v)" />
                </div>
                <div v-if="trial?.status" class="col-md-6">
                    <DynamicSelect v-if="feature.type === 'select'" :name="`trial_${feature.id}`" classname="mb-0" :label="__('message.pricing_during_trial')"
                                   :placeholder="__('message.pricing_same_as_plan')" :elements="choices" :value="choices.find(o => o.id === feature.trial_value) ?? null"
                                   :onChange="o => (feature.trial_value = o?.id ?? '')" />
                    <TextField v-else :name="`trial_${feature.id}`" classname="mb-0" :label="__('message.pricing_during_trial')" :placeholder="__('message.pricing_same_as_plan')"
                               :value="String(feature.trial_value ?? '')" :onChange="v => (feature.trial_value = v)" />
                </div>
            </template>
        </div>

        <template v-if="priced && open">
            <span class="form-label fw-bold d-block mt-3 mb-0">{{ priceLabel }}</span>
            <p class="text-muted small mb-2">{{ __('message.pricing_blank_not_sold') }}</p>
        </template>
        <PriceMatrix v-if="priced && open" :id="`addon_${feature.id}`" :name="`f_${feature.id}`" :priceLabel="priceLabel" :rows="rows"
                     :currencies="currencies" :price="price" :keys="KEYS" :placeholder="__('message.pricing_not_sold_placeholder')" :detailed="detailed" />
    </li>
</template>

<script setup>
import { ref, computed } from 'vue'
import Checkbox from '@/components/Reusable/FormField/Checkbox.vue'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import PriceMatrix from './PriceMatrix.vue'
import { categoryOf, canBeAddon, isEmpty } from '../../plans/planFeatures'

const props = defineProps({
    feature:    { type: Object, required: true },
    rows:       { type: Array, required: true }, // the options on sale, as the price matrix lists them
    currencies: { type: Array, required: true },
    detailed:   { type: Boolean, default: false },
    trial:      { type: Object, default: null }, // the free trial: any feature can have its own value in it
    active:     { type: String, default: '' }, // the previewed currency
})
const emit = defineEmits(['unlimited', 'addon', 'include', 'remove'])

const f = computed(() => props.feature)
const KEYS = { price: 'unit_price', renew: 'renew_price', offer: 'offer_percent' }

// The feature's price on one option in one currency, kept by the option's key.
function price(row, cur) {
    const byCur = (f.value.prices[row.term.key] ??= {})
    return (byCur[cur] ??= { unit_price: '', renew_price: '', offer_percent: '' })
}
const addon = computed(() => f.value.mode === 'optional')

// "USD 5 / 1 Month · 1 Year: no price", in the previewed currency
const summary = computed(() => {
    const parts = props.rows.map(r => {
        const p = f.value.prices[r.term.key]?.[props.active]?.unit_price
        return isEmpty(p) ? { missing: true, text: __('message.pricing_no_price', { option: r.label }) } : { text: `${props.active} ${p} / ${r.label}` }
    })
    return { missing: parts.some(x => x.missing), text: parts.map(x => x.text).join(' · ') || __('message.pricing_not_sold') }
})
// An add-on opens when a price is missing; a filled one stays folded.
const open = ref(!addon.value || summary.value.missing)

const choices = computed(() => (f.value.options ?? []).map(o => ({ id: o, name: o })))
// An add-on is priced; an included number only when extra units are sold.
const priced = computed(() => f.value.mode === 'optional' || (f.value.type === 'number' && f.value.value !== null && f.value.buyMore))
const priceLabel = computed(() => {
    if (f.value.mode === 'optional') return f.value.type === 'number' ? __('message.plan_price_per_unit') : __('message.pricing_addon_price')
    return f.value.code === 'agents' ? __('message.plan_price_per_agent') : __('message.plan_price_extra_unit')
})
</script>

