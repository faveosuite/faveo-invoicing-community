<template>
    <!-- Billing options down, currencies across; one kind of amount at a time -->
    <section id="sec-prices" class="card card-light pp-card" tabindex="-1">
        <div class="card-header pp-pad pp-row">
            <div>
                <h2 id="prices-heading" class="pp-row"><i class="fas fa-tag text-primary" aria-hidden="true"></i>{{ __('message.pricing_matrix') }}<span class="pp-note">{{ rows.length }}</span></h2>
                <p>{{ __('message.pricing_matrix_count', { options: rows.length, currencies: currencies.length }) }}</p>
            </div>
            <div class="pp-row ms-auto">
                <action-button variant="light" class="border" icon="fas fa-sliders-h" :label="__('message.pricing_currencies')" @click="emit('open', { kind: 'currencies' })" />
                <action-button action="add" :label="__('message.pricing_billing_options')" @click="emit('open', { kind: 'options' })" />
            </div>
        </div>

        <template v-if="rows.length">
            <div class="pp-row pp-toolbar">
                <div class="pp-segment" role="group" :aria-label="__('message.pricing_matrix')">
                    <button v-for="v in VIEWS" :key="v.field" type="button" :class="{ selected: v.field === view }" :aria-pressed="v.field === view" @click="emit('update:view', v.field)">
                        {{ v.label }}<span v-if="v.field !== 'add_price' && setIn(v.field)" class="pp-count">{{ setIn(v.field) }}</span>
                    </button>
                </div>
                <p class="pp-view-help mb-0 ms-auto"><i class="fas fa-circle-info me-1" aria-hidden="true"></i>{{ now.help }}</p>
            </div>

            <div class="pp-scroll" tabindex="0" role="region" aria-labelledby="prices-heading">
                <table class="pp-table pp-prices" :style="{ '--cols': currencies.length }">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('message.pricing_billing_option') }}</th>
                            <th v-for="(cur, i) in currencies" :key="cur" scope="col">
                                <CurrencyHead :cur="cur" :main="i === 0" :title="info(cur).label" @edit="emit('open', { kind: 'currency', cur })" />
                            </th>
                            <th scope="col" class="pp-act">{{ __('message.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in rows" :key="r.key">
                            <th scope="row">
                                <b>{{ r.label }}</b>
                                <button type="button" class="pp-snippet" :class="{ 'text-danger': p.problemAt(`note-${r.key}`, tried) }" :title="r.term.price_description || __('message.pricing_add_description')" @click="manage(r)">
                                    {{ r.term.price_description || __('message.pricing_add_description') }}
                                </button>
                            </th>
                            <td v-for="cur in currencies" :key="cur" :data-label="cur">
                                <small v-if="view === 'renew_price' && isOnce(r)" class="text-muted">{{ __('message.pricing_no_renew') }}</small>
                                <MoneyBox v-else :id="`${now.id}-${r.key}-${cur}`" :name="`option_${now.id}_${r.key}_${cur}`" :prefix="view === 'offer_price' ? '%' : info(cur).symbol || cur"
                                          :label="`${r.label} ${cur} ${now.label}`" :value="p.boxValue(r.term, cur, view)" :step="view === 'offer_price' ? 'any' : 1"
                                          :placeholder="view === 'renew_price' ? __('message.pricing_same_as_price') : '—'"
                                          :note="p.problemAt(`${now.id}-${r.key}-${cur}`, tried)" :changed="p.isChanged(`${now.id}-${r.key}-${cur}`)"
                                          @input="v => p.setBox(r.term, cur, view, v)" />
                            </td>
                            <td class="pp-act"><button type="button" class="btn btn-link btn-sm" :aria-label="`${__('message.pricing_manage')}: ${r.label}`" @click="manage(r)">{{ __('message.pricing_manage') }}</button></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </template>

        <!-- Nothing on sale yet -->
        <div v-else class="pp-empty">
            <i class="fas fa-tags" aria-hidden="true"></i>
            <b>{{ __('message.pricing_no_options_title') }}</b>
            <p>{{ __('message.pricing_no_options_help') }}</p>
        </div>
    </section>

    <section v-if="offSale.length" class="card card-light pp-card">
        <div class="card-header pp-pad pp-row">
            <h2 class="pp-row"><i class="fas fa-pause-circle text-warning" aria-hidden="true"></i>{{ __('message.pricing_inactive') }}<span class="pp-note">{{ offSale.length }}</span></h2>
        </div>
        <div v-for="r in offSale" :key="r.key" class="pp-row pp-inactive">
            <b>{{ r.label }}</b>
            <span class="pp-tag amber">{{ __('message.pricing_off_sale_state') }}</span>
            <small>{{ __('message.pricing_licenses', { count: r.term.live_licenses || 0 }) }}</small>
            <div class="ms-auto">
                <button type="button" class="btn btn-link btn-sm" @click="p.setOption(r, true)">{{ __('message.pricing_restore') }}</button>
                <action-button variant="light" size="sm" class="border" :label="__('message.pricing_manage')" @click="manage(r)" />
            </div>
        </div>
        <div class="pp-foot">{{ __('message.pricing_inactive_help') }}</div>
    </section>
</template>

<script setup>
import { computed } from 'vue'
import { isOnce } from '../usePricing'
import MoneyBox from './MoneyBox.vue'
import CurrencyHead from './CurrencyHead.vue'

const props = defineProps({
    p:     { type: Object, required: true },  // usePricing
    all:   { type: Array, required: true },   // every enabled currency: { id, symbol, label }
    view:  { type: String, required: true },  // add_price | offer_price | renew_price
    tried: { type: Boolean, default: false }, // a save was tried: mark what's missing
})
const emit = defineEmits(['update:view', 'open'])

const p = props.p
const rows = computed(() => p.pricedRows.value)
const offSale = computed(() => p.optionRows.value.filter(r => r.term && !r.on))
const currencies = computed(() => p.currencies.value)
const info = cur => props.all.find(c => c.id === cur) ?? {}
const manage = r => emit('open', { kind: 'option', key: r.key })

// `id` starts each box's element id, which problems and changes name
const VIEWS = [
    { field: 'add_price', id: 'price', label: __('message.pricing_view_base'), help: __('message.pricing_view_base_help') },
    { field: 'offer_price', id: 'offer', label: __('message.pricing_view_offer'), help: __('message.pricing_view_offer_help') },
    { field: 'renew_price', id: 'renew', label: __('message.pricing_view_renew'), help: __('message.pricing_view_renew_help') },
]
const now = computed(() => VIEWS.find(v => v.field === props.view))
// How many offers or renewal prices are set: they're out of sight in the base view
const setIn = field => rows.value.reduce((n, r) => n + currencies.value.filter(c => !(field === 'renew_price' && isOnce(r)) && Number(p.boxValue(r.term, c, field)) > 0).length, 0)
</script>
