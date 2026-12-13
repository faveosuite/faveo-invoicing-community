<template>
    <!-- What a customer sees in one currency, and which currencies are fully priced -->
    <div class="card card-light">
        <div class="card-header">
            <h4 class="card-title"><i class="fas fa-eye text-muted me-2" aria-hidden="true"></i>{{ __('message.pricing_preview') }}</h4>
        </div>
        <div v-if="currencies.length > 1" class="card-body pb-0">
            <DynamicSelect name="preview_currency" :label="__('message.currency')" :elements="choices" :clearable="false" :searchable="false"
                           :value="choices.find(c => c.id === shown) ?? null" :onChange="o => o && emit('pick', o.id)" />
        </div>
        <ul class="list-group list-group-flush">
            <li v-for="t in onSale" :key="t.key" class="list-group-item">
                <div class="d-flex justify-content-between gap-2">
                    <span class="text-break" style="min-width: 0">{{ termLabel(t) }} <small v-if="t.price_description" class="text-muted">({{ t.price_description }})</small></span>
                    <span class="fw-bold text-nowrap" style="font-variant-numeric: tabular-nums" :class="{ 'text-danger': !has(t) }">
                        {{ has(t) ? `${shown} ${priceOf(t, shown).add_price}` : __('message.pricing_missing') }}
                    </span>
                </div>
                <small class="text-muted">
                    <template v-if="Number(priceOf(t, shown).offer_price) > 0">{{ __('message.plan_summary_offer', { percent: priceOf(t, shown).offer_price }) }} · </template>
                    {{ __('message.plan_summary_renews', { price: `${shown} ${priceOf(t, shown).renew_price || '—'}` }) }}
                </small>
            </li>
            <li v-if="!onSale.length" class="list-group-item text-muted small">{{ __('message.pricing_warn_not_for_sale') }}</li>
            <li v-if="trial?.status" class="list-group-item small">
                <i class="fas fa-gift text-muted me-1" aria-hidden="true"></i>
                {{ __('message.pricing_preview_trial', { days: trial.days, price: `${shown} ${priceOf(trial, shown).renew_price || 0}` }) }}
            </li>
            <li class="list-group-item">
                <span class="form-label fw-bold d-block small mb-1">{{ __('message.pricing_included', { count: included.length }) }}</span>
                <div v-if="limits.length" class="mb-1">
                    <span v-for="f in limits" :key="f.id" class="badge bg-info me-1">{{ gives(f) }}</span>
                </div>
                <div class="small text-muted text-break">{{ switches.map(f => f.label).join(' · ') || (limits.length ? '' : '—') }}</div>
            </li>
            <li v-if="addons.length" class="list-group-item">
                <span class="form-label fw-bold d-block small mb-1">{{ __('message.pricing_addons', { count: addons.length }) }}</span>
                <div v-for="f in addons" :key="f.id" class="small d-flex justify-content-between gap-2">
                    <span class="text-break">{{ f.label }}</span>
                    <span class="text-muted text-nowrap">{{ addonPrice(f) }}</span>
                </div>
            </li>
            <li class="list-group-item">
                <span class="form-label fw-bold d-block small mb-0">{{ __('message.pricing_coverage') }}</span>
                <p class="text-muted small mb-1">{{ __('message.pricing_coverage_help') }}</p>
                <span v-for="c in currencies" :key="c" class="badge me-1" :class="isPriced(c) ? 'bg-success' : 'bg-warning text-dark'" translate="no">
                    <i class="fas me-1" :class="isPriced(c) ? 'fa-check' : 'fa-triangle-exclamation'" aria-hidden="true"></i>{{ c }}
                </span>
            </li>
            <li class="list-group-item small d-flex flex-wrap justify-content-between gap-2">
                {{ __('message.plan_summary_licenses', { count: liveLicenses }) }}
                <router-link :to="`/orders?product_id=${productId}`">{{ __('message.plan_view_orders') }}</router-link>
            </li>
        </ul>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import { isEmpty } from '../../plans/planFeatures'

const props = defineProps({
    productId:    { type: Number, required: true },
    currencies:   { type: Array, required: true },
    shown:        { type: String, required: true }, // the previewed currency
    paidTerms:    { type: Array, required: true },
    trial:        { type: Object, default: null },
    included:     { type: Array, required: true },
    addons:       { type: Array, required: true },
    liveLicenses: { type: Number, default: 0 },
    termLabel:    { type: Function, required: true },
    priceOf:      { type: Function, required: true },
    isPriced:     { type: Function, required: true },
})
const emit = defineEmits(['pick'])

const choices = computed(() => props.currencies.map(c => ({ id: c, name: c })))
const onSale = computed(() => props.paidTerms.filter(t => t.status))
const limits = computed(() => props.included.filter(f => f.type !== 'boolean'))
const switches = computed(() => props.included.filter(f => f.type === 'boolean'))
const has = t => !isEmpty(props.priceOf(t, props.shown).add_price)

function gives(f) {
    if (f.type === 'number') return `${f.label}: ${f.value === null ? __('message.unlimited') : f.value}`
    return `${f.label}: ${f.value || '—'}`
}

function addonPrice(f) {
    const first = onSale.value[0]
    const p = first && f.prices[first.key]?.[props.shown]?.unit_price
    return isEmpty(p) ? '—' : `+ ${props.shown} ${p} / ${props.termLabel(first)}`
}
</script>
