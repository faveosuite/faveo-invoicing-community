<template>
    <!-- Price matrix: a row per billing option, a column per currency, so prices compare side by side.
         By default only the price is edited (offer and renewal show as a note); `detailed` edits all three. -->
    <div class="table-responsive">
        <table class="table table-bordered align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th scope="col" class="position-sticky start-0 z-1 text-nowrap">{{ __('message.pricing_option') }}</th>
                    <th v-for="cur in currencies" :key="cur" scope="col" class="text-nowrap" translate="no">{{ cur }}</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="row in rows" :key="row.key">
                    <th scope="row" class="position-sticky start-0 z-1 fw-normal" style="min-width: 11rem">
                        <div class="d-flex align-items-center gap-2">
                            <Switch v-if="enable" :name="`${name}_on_${row.key}`" :value="row.on" :labelledby="`${name}_label_${row.key}`"
                                    :onChange="on => on !== row.on && emit('toggle', row, on)" />
                            <span :id="`${name}_label_${row.key}`" class="fw-bold" :class="{ 'text-muted': !row.on }">{{ row.label }}</span>
                        </div>
                        <slot name="option" :row="row" />
                    </th>
                    <template v-if="row.on">
                        <td v-for="cur in currencies" :key="cur" style="min-width: 8rem">
                            <div v-if="detailed" class="row g-2">
                                <div class="col-12">
                                    <TextField :name="`${name}_price_${row.key}_${cur}`" type="number" inputmode="numeric" autocomplete="off" classname="mb-0" inputClass="pm-num" :label="priceLabel" :placeholder="placeholder"
                                               :ariaLabel="`${row.label} ${cur} ${priceLabel}`" :error="error(row, cur)"
                                               :value="text(get(row, cur, 'price'))" :onChange="v => set(row, cur, 'price', v)" />
                                </div>
                                <div v-for="k in ['renew', 'offer']" :key="k" class="col-6">
                                    <TextField :name="`${name}_${k}_${row.key}_${cur}`" type="number" inputmode="numeric" autocomplete="off" classname="mb-0" inputClass="pm-num" :label="labels[k]"
                                               :ariaLabel="`${row.label} ${cur} ${labels[k]}`" :placeholder="k === 'renew' ? __('message.pricing_same_as_price') : ''"
                                               :value="text(get(row, cur, k))" :onChange="v => set(row, cur, k, v)" />
                                </div>
                            </div>
                            <template v-else>
                                <TextField :name="`${name}_price_${row.key}_${cur}`" type="number" inputmode="numeric" autocomplete="off" classname="mb-0" inputClass="pm-num" :placeholder="placeholder"
                                           :ariaLabel="`${row.label} ${cur} ${priceLabel}${note(row, cur) ? `, ${note(row, cur)}` : ''}`" :error="error(row, cur)" :value="text(get(row, cur, 'price'))" :onChange="v => set(row, cur, 'price', v)" />
                                <p v-if="note(row, cur)" class="text-muted small mb-0 mt-1">{{ note(row, cur) }}</p>
                            </template>
                        </td>
                    </template>
                    <td v-else :colspan="currencies.length" class="text-muted small">{{ row.offText ?? __('message.pricing_not_sold') }}</td>
                </tr>
            </tbody>
        </table>
    </div>
</template>

<script setup>
import Switch from '@/components/Reusable/FormField/Switch.vue'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import { isEmpty } from '../../plans/planFeatures'

/**
 * rows: [{ key, label, on, offText? }]. price(row, currency) returns the object to edit; keys names
 * its fields (a plan price: add_price / renew_price / offer_price, a feature's unit price:
 * unit_price / renew_price / offer_percent).
 */
const props = defineProps({
    name:        { type: String, required: true },
    rows:        { type: Array, required: true },
    currencies:  { type: Array, required: true },
    price:       { type: Function, required: true },
    keys:        { type: Object, default: () => ({ price: 'add_price', renew: 'renew_price', offer: 'offer_price' }) },
    priceLabel:  { type: String, default: () => __('message.price') },
    placeholder: { type: String, default: '' },
    enable:      { type: Boolean, default: false }, // a switch per row to sell it or not
    detailed:    { type: Boolean, default: false },
    // (row, currency) => true when that price is missing and must be filled in
    invalid:     { type: Function, default: null },
})
const emit = defineEmits(['toggle'])

const labels = { renew: __('message.pricing_renews'), offer: __('message.plan_offer_percent') }
const text = v => (v === null || v === undefined ? '' : String(v))
const get = (row, cur, k) => props.price(row, cur)[props.keys[k]]
const set = (row, cur, k, v) => { props.price(row, cur)[props.keys[k]] = v }
const error = (row, cur) => (props.invalid?.(row, cur) ? __('message.pricing_enter_price') : undefined)

function note(row, cur) {
    const [price, renew, offer] = ['price', 'renew', 'offer'].map(k => get(row, cur, k))
    return [
        Number(offer) > 0 ? __('message.plan_summary_offer', { percent: offer }) : '',
        !isEmpty(renew) && String(renew) !== String(price) ? __('message.plan_summary_renews', { price: renew }) : '',
    ].filter(Boolean).join(' · ')
}
</script>

<style scoped>
/* Prices compared down a column line up digit for digit */
:deep(.pm-num) { font-variant-numeric: tabular-nums; }
/* The sticky option column needs its own ground, or scrolled prices show through it: common.scss
   sets `.table-bordered th { background: inherit !important }`, hence the specificity and !important */
table.table-bordered > thead > tr > th.position-sticky { background-color: var(--bs-tertiary-bg) !important; }
table.table-bordered > tbody > tr > th.position-sticky { background-color: var(--bs-body-bg) !important; }
</style>
