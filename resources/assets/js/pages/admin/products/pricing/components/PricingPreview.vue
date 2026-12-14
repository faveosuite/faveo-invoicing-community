<template>
    <!-- The store as a customer sees it, in one currency: a card per billing option with its price, what it
         includes and the add-ons it sells -->
    <div class="card card-light mb-0">
        <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div>
                <h5 class="card-title">{{ __('message.pricing_store_preview') }}</h5>
                <div class="text-muted" style="font-size: .75rem">{{ info.label || currency }}</div>
            </div>
            <div class="d-flex align-items-center gap-2">
                <div class="btn-group btn-group-sm" role="group" :aria-label="__('message.pricing_preview_currency')">
                    <button v-for="c in p.currencies.value" :key="c" type="button" class="btn d-inline-flex align-items-center px-2" style="height: 28px; font-size: .74rem" translate="no"
                            :class="c === currency ? 'btn-primary' : 'btn-light border text-secondary'" :aria-pressed="c === currency" @click="emit('update:currency', c)">{{ c }}</button>
                </div>
                <action-button v-if="collapsible"  v-tooltip="__('message.pricing_hide_preview')" :label="__('message.pricing_hide_preview')" @click="emit('collapse')" variant="light" class="table_btn" icon="fas fa-angles-right" :iconOnly="true" />
            </div>
        </div>
        <div class="card-body d-flex flex-column gap-3">
            <div v-if="trial?.status" class="alert alert-success border py-2 px-3 mb-0 small d-flex align-items-center gap-2 rounded-2">
                <i class="fas fa-wand-magic-sparkles" aria-hidden="true"></i>
                <strong>{{ trialOk ? __('message.pricing_trial_banner', { days: trial.days }) : __('message.pricing_trial_bad') }}</strong>
            </div>

            <div v-if="!p.pricedRows.value.length" class="p-4 text-center text-muted small bg-light border rounded-2">{{ __('message.pricing_preview_empty') }}</div>

            <div v-for="r in p.pricedRows.value" :key="r.key" class="p-3 rounded-2 border bg-light bg-opacity-50">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div>
                        <div class="fw-semibold small text-body">{{ r.label }}</div>
                        <div v-if="r.term.price_description" class="text-muted" style="font-size: .78rem">{{ r.term.price_description }}</div>
                    </div>
                    <div class="text-end tabular-nums">
                        <template v-if="has(r)">
                            <span v-if="offer(r)" class="badge text-bg-success me-1" style="font-size: .68rem">{{ __('message.pricing_off_first', { percent: offer(r) }) }}</span>
                            <div class="fw-bold fs-6 text-body">{{ symbol }}{{ price(r).add_price }}</div>
                        </template>
                        <span v-else class="badge text-bg-warning">{{ __('message.pricing_missing') }}</span>
                        <div v-if="renews(r)" class="text-muted" style="font-size: .72rem">{{ __('message.pricing_renews_at', { price: `${symbol}${price(r).renew_price}` }) }}</div>
                    </div>
                </div>

                <ul v-if="includes(r).length" class="list-unstyled mb-0 mt-2 pt-2 border-top d-flex flex-column gap-1" style="font-size: .8rem">
                    <li v-for="(x, i) in includes(r)" :key="i" class="d-flex align-items-start gap-1">
                        <i class="fas fa-check text-success mt-1" style="font-size: .7rem" aria-hidden="true"></i>
                        <span>{{ x.text }} <span v-if="x.sub" class="text-muted">{{ x.sub }}</span></span>
                    </li>
                </ul>

                <div v-if="sells(r).length" class="mt-2 pt-2 border-top">
                    <div class="text-uppercase text-muted fw-semibold mb-1" style="font-size: .68rem">{{ __('message.pricing_addons', { count: sells(r).length }) }}</div>
                    <div v-for="a in sells(r)" :key="a.id" class="d-flex justify-content-between" style="font-size: .78rem">
                        <span>+ {{ a.label }}</span>
                        <span class="tabular-nums fw-semibold" :class="{ 'text-warning-emphasis': !a.price }">{{ a.price ? `${symbol}${a.price}` : __('message.pricing_missing') }}</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { isEmpty } from '../../plans/planFeatures'
import { describeRule } from '../dateRules'

const props = defineProps({
    p:           { type: Object, required: true },  // usePricing
    all:         { type: Array, required: true },   // every enabled currency: { id, symbol, label }
    currency:    { type: String, required: true },
    collapsible: { type: Boolean, default: false },
})
const emit = defineEmits(['update:currency', 'collapse'])

const p = props.p
const info = computed(() => props.all.find(c => c.id === props.currency) ?? {})
const symbol = computed(() => info.value.symbol || `${props.currency} `)
const trial = computed(() => p.trial.value)
const trialOk = computed(() => Number(trial.value?.days) >= 1 && Number(trial.value?.days) <= 365)

const price = r => p.priceOf(r.term, props.currency)
const has = r => !isEmpty(price(r).add_price)
const offer = r => (Number(price(r).offer_price) > 0 ? price(r).offer_price : 0)
const renews = r => r.label !== 'One Time' && !isEmpty(price(r).renew_price) && String(price(r).renew_price) !== String(price(r).add_price)
const unitPrice = (f, r) => f.prices[r.term.key]?.[props.currency]?.unit_price

// What an option includes, in the words of a store card: "5 Agents (+$5 / extra)", "Support: Priority", "Updates: 365 days"
function includes(r) {
    const feats = p.listed.value.flatMap(f => {
        const cell = p.cellOf(f, r.term)
        if (cell.mode !== 'included') return []
        if (f.type === 'number') {
            if (cell.value === null || cell.value === '') return [{ text: __('message.pricing_unlimited_of', { feature: f.label }) }]
            const extra = f.buyMore && !isEmpty(unitPrice(f, r)) ? __('message.pricing_extra_sub', { price: `${symbol.value}${unitPrice(f, r)}` }) : ''
            return [{ text: `${cell.value} ${f.label}`, sub: extra }]
        }
        if (f.type === 'boolean') return [{ text: f.label }]
        return [{ text: cell.value ? `${f.label}: ${cell.value}` : f.label }]
    })
    const dates = p.listedDates.value.filter(d => r.term.dates[d.id]?.ends).map(d => ({ text: `${d.label}: ${describeRule(r.term.dates[d.id])}` }))
    return [...feats, ...dates]
}

// The add-ons it sells, with their price in the currency (none yet: missing)
const sells = r => p.listed.value.filter(f => p.cellOf(f, r.term).mode === 'optional').map(f => ({ id: f.id, label: f.label, price: unitPrice(f, r) }))
</script>
