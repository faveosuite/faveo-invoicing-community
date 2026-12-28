<template>
    <!-- What's sold on top of the plan: paid add-ons, and extra units of a limit. One group each, a row per
         billing option that sells it, a price per currency. -->
    <section class="card card-light pp-card">
        <div class="card-header pp-pad">
            <h2 id="addons-heading" class="pp-row"><i class="fas fa-puzzle-piece text-primary" aria-hidden="true"></i>{{ __('message.pricing_addon_title') }}<span class="pp-note">{{ groups.length }}</span></h2>
            <p>{{ __('message.pricing_addon_help') }}</p>
        </div>
        <section v-if="groups.length" class="pp-scroll" tabindex="0" aria-labelledby="addons-heading">
            <table class="pp-table pp-prices" :style="{ '--cols': p.currencies.value.length }">
                <thead>
                    <tr>
                        <th scope="col">{{ __('message.pricing_billing_option') }}</th>
                        <th v-for="(cur, i) in p.currencies.value" :key="cur" scope="col"><CurrencyHead :cur="cur" :main="i === 0" @edit="emit('open', { kind: 'currency', cur })" /></th>
                    </tr>
                </thead>
                <tbody v-for="g in groups" :key="g.key">
                    <tr class="pp-group pp-addon">
                        <th :colspan="p.currencies.value.length + 1" scope="colgroup"><span><b><i class="fas fa-cube me-1" aria-hidden="true"></i>{{ g.f.label }}</b><small>{{ g.help }}</small></span></th>
                    </tr>
                    <tr v-for="r in g.rows" :key="r.key">
                        <th scope="row">
                            {{ r.label }}
                            <small v-if="g.kind === 'extra'" class="d-block">{{ __('message.pricing_amount_included', { count: p.cellOf(g.f, r.term).value }) }}</small>
                        </th>
                        <td v-for="cur in p.currencies.value" :key="cur" :data-label="cur">
                            <MoneyBox :id="boxId(g, r, cur)" :name="`price_${g.f.id}_${r.key}_${cur}`" :prefix="all.find(c => c.id === cur)?.symbol || cur" step="any"
                                      :label="`${g.f.label}, ${r.label} ${cur}`" :value="String(g.f.prices[r.term.key]?.[cur]?.unit_price ?? '')"
                                      :placeholder="__(g.kind === 'extra' ? 'message.pricing_not_sold' : 'message.pricing_required')" :note="p.problemAt(boxId(g, r, cur), tried)" :changed="p.isChanged(boxId(g, r, cur))"
                                      @input="v => setPrice(g, r, cur, v)" />
                        </td>
                    </tr>
                </tbody>
            </table>
        </section>
        <div v-else class="pp-empty border-0"><i class="fas fa-puzzle-piece" aria-hidden="true"></i><b>{{ __('message.pricing_no_addons') }}</b></div>
    </section>
</template>

<script setup>
import { computed } from 'vue'
import MoneyBox from './MoneyBox.vue'
import CurrencyHead from './CurrencyHead.vue'

const props = defineProps({
    p:     { type: Object, required: true },  // usePricing
    all:   { type: Array, required: true },   // every enabled currency: { id, symbol, label }
    tried: { type: Boolean, default: false },
})
const emit = defineEmits(['open'])
const p = props.p

// A number can be an add-on on one billing option and sell extra units on another: a group for each
const groups = computed(() => p.listed.value.flatMap(f => [
    { f, kind: 'addon', help: __('message.pricing_addon_group'), rows: p.pricedRows.value.filter(r => p.cellOf(f, r.term).mode === 'optional') },
    { f, kind: 'extra', help: __('message.pricing_extra_group'), rows: p.pricedRows.value.filter(r => p.sellsExtra(f, r.term)) },
]).filter(g => g.rows.length).map(g => ({ ...g, key: `${g.kind}-${g.f.id}` })))
const boxId = (g, r, cur) => `${g.key}-${r.key}-${cur}`

function setPrice({ f, kind }, r, cur, v) {
    const byCur = (f.prices[r.term.key] ??= {})
    byCur[cur] ??= { unit_price: '', renew_price: '', offer_percent: '' }
    byCur[cur].unit_price = v
    if (kind === 'extra') f.buyMore = true
}
</script>
