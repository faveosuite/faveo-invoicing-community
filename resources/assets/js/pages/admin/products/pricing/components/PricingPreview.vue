<template>
    <!-- The store as a customer sees it, in one currency: a card per billing option with its price, what it
         includes and the add-ons it sells -->
    <div class="pp-preview">
        <div class="pp-preview-head">
            <div class="pp-segment" role="group" :aria-label="__('message.pricing_preview_currency')">
                <button v-for="c in p.currencies.value" :key="c" type="button" translate="no" :class="{ selected: c === currency }" :aria-pressed="c === currency" @click="emit('update:currency', c)">{{ c }}</button>
            </div>
            <small><i class="fas fa-circle-info me-1" aria-hidden="true"></i>{{ info.label || currency }}</small>
        </div>
        <div class="d-flex flex-column gap-3">
            <div v-if="trial?.status" class="alert alert-success border py-2 px-3 mb-0 small d-flex align-items-center gap-2 rounded-2">
                <i class="fas fa-wand-magic-sparkles" aria-hidden="true"></i>
                <strong>{{ trialOk ? __('message.pricing_trial_banner', { days: trial.days }) : __('message.pricing_trial_bad') }}</strong>
            </div>

            <div v-if="!p.pricedRows.value.length" class="pp-preview-empty">
                <i class="fas fa-store" aria-hidden="true"></i>
                <b>{{ __('message.pricing_no_options_title') }}</b>
                <p class="mb-0">{{ __('message.pricing_preview_empty') }}</p>
            </div>

            <article v-for="r in p.pricedRows.value" :key="r.key" class="pp-preview-card">
                <div class="pp-preview-card-top">
                    <div class="pp-preview-main">
                        <div class="pp-preview-name">{{ r.label }}</div>
                        <div v-if="r.term.price_description" class="pp-preview-desc">{{ r.term.price_description }}</div>
                    </div>
                    <div class="pp-preview-side">
                        <template v-if="has(r)">
                            <span v-if="offer(r)" class="badge text-bg-success me-1">{{ __('message.pricing_off_first', { percent: offer(r) }) }}</span>
                            <div class="pp-preview-price">{{ symbol }}{{ price(r).add_price }}</div>
                        </template>
                        <span v-else class="badge text-bg-warning">{{ __('message.pricing_missing') }}</span>
                        <div v-if="renews(r)" class="pp-preview-renew">{{ __('message.pricing_renews_at', { price: `${symbol}${price(r).renew_price}` }) }}</div>
                    </div>
                </div>

                <div v-if="includes(r).length" class="pp-preview-section">
                    <div class="pp-preview-section-title"><i class="fas fa-check-circle" aria-hidden="true"></i>{{ __('message.pricing_included_in', { term: r.label }) }}</div>
                    <ul class="pp-preview-list list-unstyled mb-0">
                        <li v-for="(x, i) in includes(r)" :key="i" class="d-flex align-items-start gap-2">
                            <i class="fas fa-check mt-1" aria-hidden="true"></i>
                            <span>{{ x.text }} <span v-if="x.sub" class="text-muted">{{ x.sub }}</span></span>
                        </li>
                    </ul>
                </div>

                <div v-if="sells(r).length" class="pp-preview-section">
                    <div class="pp-preview-section-title"><i class="fas fa-plus-circle" aria-hidden="true"></i>{{ __('message.pricing_addons', { count: sells(r).length }) }}</div>
                    <div class="pp-preview-list">
                        <div v-for="a in sells(r)" :key="a.id" class="pp-preview-addon">
                            <span>+ {{ a.label }}</span>
                            <span class="fw-semibold tabular-nums" :class="{ 'text-warning-emphasis': !a.price }">{{ a.price ? `${symbol}${a.price}` : __('message.pricing_missing') }}</span>
                        </div>
                    </div>
                </div>
            </article>
        </div>
    </div>
</template>

<script setup>
import { isOnce } from '../usePricing'
import { computed } from 'vue'
import { isEmpty } from '../../plans/planFeatures'
import { describeRule } from '../dateRules'

const props = defineProps({
    p:        { type: Object, required: true }, // usePricing
    all:      { type: Array, required: true },  // every enabled currency: { id, symbol, label }
    currency: { type: String, required: true },
})
const emit = defineEmits(['update:currency'])

const p = props.p
const info = computed(() => props.all.find(c => c.id === props.currency) ?? {})
const symbol = computed(() => info.value.symbol || `${props.currency} `)
const trial = computed(() => p.trial.value)
const trialOk = computed(() => Number(trial.value?.days) >= 1 && Number(trial.value?.days) <= 365)

const price = r => p.priceOf(r.term, props.currency)
const has = r => !isEmpty(price(r).add_price)
const offer = r => (Number(price(r).offer_price) > 0 ? price(r).offer_price : 0)
const renews = r => !isOnce(r) && !isEmpty(price(r).renew_price) && String(price(r).renew_price) !== String(price(r).add_price)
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
