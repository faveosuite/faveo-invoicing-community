<template>
    <!-- What each billing option costs, every currency side by side. Offer and renewal stay out of the way
         until switched on; one already set shows as a line under its price. -->
    <div id="sec-prices" class="card card-light mb-3">
        <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div class="d-flex flex-wrap align-items-center gap-3">
                <h5 class="card-title">{{ __('message.pricing_sec_prices') }}</h5>
                <div class="d-inline-flex align-items-center gap-2 small text-secondary">
                    <Switch name="show_extra" :value="extraOpen" :onChange="v => (extra = v)" labelledby="show_extra_label" />
                    <!-- The caption toggles too, as a label would -->
                    <span id="show_extra_label" role="button" tabindex="-1" style="cursor: pointer" @click="extra = !extraOpen">{{ __('message.pricing_offer_renewal') }}</span>
                </div>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <action-button v-if="addableCurrencies.length" variant="light" size="sm" class="border" icon="fas fa-plus" :label="__('message.pricing_currency')" @click="pickingCur = true" />
                <action-button v-if="addableOptions.length" action="add" size="sm" :label="__('message.pricing_billing_option')" @click="picking = true" />
            </div>
        </div>

        <div class="card-body">
            <!-- Fill one currency's empty prices from the main one, at a rate typed here (rates aren't stored) -->
            <form v-if="filling" class="pp-fill alert alert-primary border py-2 px-3 mb-3 d-flex flex-wrap align-items-center justify-content-between gap-2 small rounded-2" @submit.prevent="fill">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <label for="fill_rate" class="fw-semibold mb-0">{{ __('message.pricing_fill_title', { currency: filling }) }}:</label>
                    <span>1 {{ main }} =</span>
                    <TextField id="fill_rate" name="fill_rate" type="number" inputmode="decimal" classname="mb-0" inputClass="form-control-sm text-end tabular-nums fw-semibold" autocomplete="off"
                               :inputStyle="{ width: '90px' }" :placeholder="__('message.pricing_fill_example')" :value="rate" :onChange="v => (rate = v)" />
                    <span>{{ filling }}</span>
                    <action-button type="submit" action="apply" size="sm" :label="__('message.pricing_fill_empty')" :disabled="!(Number(rate) > 0)" />
                    <action-button action="cancel" variant="light" size="sm" class="border" @click="filling = null" />
                </div>
                <span class="text-secondary" style="font-size: .76rem">{{ __('message.pricing_fill_note') }}</span>
            </form>

            <!-- Nothing on sale yet -->
            <div v-if="!rows.length" class="p-4 text-center border rounded-2 bg-light">
                <div class="fw-semibold small">{{ __('message.pricing_no_options_title') }}</div>
                <p class="text-muted small mb-3">{{ __('message.pricing_no_options_help') }}</p>
                <div class="d-flex flex-wrap justify-content-center gap-2">
                    <action-button v-for="o in addableOptions.slice(0, 3)" :key="o.id" variant="light" size="sm" class="border" icon="fas fa-plus" :label="o.name" @click="emit('add-option', o.id)" />
                </div>
            </div>

            <!-- Phones: a card per billing option, a box per currency -->
            <div v-else-if="mobile" class="d-flex flex-column gap-3">
                <div v-for="r in rows" :key="r.key" class="p-3 rounded-2 border bg-light bg-opacity-50 d-flex flex-column gap-2">
                    <div class="d-flex align-items-center justify-content-between">
                        <div><span class="fw-semibold small">{{ r.label }}</span> <span class="text-muted ms-1" style="font-size: .76rem">{{ live(r) }}</span></div>
                        <action-button variant="light" class="table_btn" :icon="r.term.in_use ? 'fas fa-eye-slash' : 'fas fa-trash'" :iconOnly="true"
                                       :label="`${removeText(r)}: ${r.label}`" v-tooltip="removeText(r)" @click="emit('remove-option', r)" />
                    </div>
                    <NoteBox :r="r" />
                    <div v-for="(cur, i) in currencies" :key="cur" class="p-2 rounded-2 border bg-body">
                        <div class="d-flex align-items-center justify-content-between gap-2">
                            <span class="small fw-semibold" translate="no">{{ cur }} <span class="text-muted fw-normal">{{ symbol(cur) }}</span>
                                <span v-if="i === 0" class="badge text-bg-light border text-secondary ms-1">{{ __('message.pricing_cur_main') }}</span></span>
                            <PriceBox :r="r" :cur="cur" style="width: 124px" />
                        </div>
                        <ExtraBoxes v-if="extraOpen" :r="r" :cur="cur" />
                        <Summary v-else :r="r" :cur="cur" />
                    </div>
                </div>
            </div>

            <!-- Wide screens: billing options down, currencies across -->
            <div v-else class="table-responsive">
                <table class="pp-dt table table-bordered table-striped table-hover mb-0" :class="extraOpen ? 'align-top' : 'align-middle'">
                    <thead class="bg-body">
                        <tr class="align-middle">
                            <th :title="__('message.pricing_col_option')">{{ __('message.pricing_col_option') }}</th>
                            <th v-for="(cur, i) in currencies" :key="cur">
                                <div class="d-flex align-items-center justify-content-between gap-2">
                                    <span class="text-nowrap d-inline-flex align-items-center gap-1 text-truncate" :title="info(cur).label" translate="no">
                                        <span>{{ cur }}</span><span class="fw-normal text-muted">{{ symbol(cur) }}</span>
                                        <span v-if="i === 0" class="badge text-bg-light border text-secondary fw-normal" style="font-size: .68rem">{{ __('message.pricing_cur_main') }}</span>
                                    </span>
                                    <span class="d-inline-flex align-items-center gap-1 flex-shrink-0">
                                        <action-button v-if="i > 0" variant="light" class="table_btn" icon="fas fa-wand-magic-sparkles" :iconOnly="true" :label="__('message.pricing_fill_title', { currency: cur })"
                                                       v-tooltip="__('message.pricing_fill_title', { currency: cur })" @click="openFill(cur)" />
                                        <action-button v-if="currencies.length > 1" variant="light" class="table_btn" icon="fas fa-times" :iconOnly="true" :label="__('message.pricing_remove_currency', { currency: cur })"
                                                       v-tooltip="__('message.pricing_remove_currency', { currency: cur })" @click="emit('remove-currency', cur)" />
                                    </span>
                                </div>
                                <div class="fw-normal mt-1 text-nowrap" style="font-size: .73rem">
                                    <span v-if="missing(cur)" class="text-warning-emphasis fw-semibold"><i class="fas fa-circle-exclamation me-1" style="font-size: .65rem" aria-hidden="true"></i>{{ __('message.pricing_missing_count', { count: missing(cur) }) }}</span>
                                    <span v-else class="text-success"><i class="fas fa-circle-check me-1" style="font-size: .65rem" aria-hidden="true"></i>{{ __('message.pricing_all_priced') }}</span>
                                </div>
                            </th>
                            <th class="text-center">{{ __('message.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in rows" :key="r.key">
                            <td>
                                <div class="d-flex align-items-center gap-2">
                                    <span class="fw-semibold">{{ r.label }}</span>
                                    <span class="text-muted tabular-nums" style="font-size: .76rem">{{ live(r) }}</span>
                                </div>
                                <NoteBox :r="r" class="mt-1" />
                            </td>
                            <td v-for="cur in currencies" :key="cur">
                                <PriceBox :r="r" :cur="cur" />
                                <ExtraBoxes v-if="extraOpen" :r="r" :cur="cur" />
                                <Summary v-else :r="r" :cur="cur" />
                            </td>
                            <td class="text-center">
                                <action-button variant="light" class="table_btn" :icon="r.term.in_use ? 'fas fa-eye-slash' : 'fas fa-trash'" :iconOnly="true"
                                       :label="`${removeText(r)}: ${r.label}`" v-tooltip="removeText(r)" @click="emit('remove-option', r)" />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Several currencies at once -->
        <PickModal v-if="pickingCur" :title="__('message.pricing_add_currency')" :items="addableCurrencies" :intro="__('message.pricing_currency_intro', { main })"
                   :searchText="__('message.pricing_cur_find')" :addLabel="n => __('message.pricing_add_currencies_count', { count: n })"
                   @pick="codes => { codes.forEach(c => emit('add-currency', c)); pickingCur = false }" @close="pickingCur = false" />

        <!-- Several billing options at once -->
        <PickModal v-if="picking" :title="__('message.pricing_add_option')" :items="addableOptions" :intro="__('message.pricing_option_intro')"
                   :addLabel="n => __('message.pricing_add_options_count', { count: n })"
                   @pick="keys => { keys.forEach(k => emit('add-option', k)); picking = false }" @close="picking = false" />

        <!-- The free trial, and the options kept off sale -->
        <div class="card-footer d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div class="d-flex flex-wrap align-items-center gap-3">
                <div class="d-inline-flex align-items-center gap-2">
                    <!-- The switch also reports a value set from outside (Discard): only a real change turns the trial on or off -->
                    <Switch name="trial_on" :value="!!trial?.status" :onChange="v => v !== !!trial?.status && p.setTrial(v)" labelledby="trial_on_label" />
                    <span id="trial_on_label" class="fw-semibold small text-body" role="button" tabindex="-1" style="cursor: pointer" @click="p.setTrial(!trial?.status)">{{ __('message.pricing_free_trial') }}</span>
                </div>
                <div v-if="trial?.status" class="d-inline-flex align-items-start gap-2 small">
                    <TextField id="trial-days" name="trial_days" type="number" inputmode="numeric" classname="mb-0" inputClass="form-control-sm text-end fw-semibold tabular-nums" autocomplete="off"
                               :inputStyle="{ width: '70px' }" :ariaLabel="__('message.pricing_trial_days')" :error="p.problemAt('trial-days', tried) ?? undefined"
                               :value="String(trial.days ?? '')" :onChange="v => (trial.days = v === '' ? '' : Number(v))" />
                    <span class="text-secondary">{{ __('message.pricing_trial_days_hint') }}</span>
                    <span class="text-muted d-none d-md-inline" style="font-size: .78rem">{{ __('message.pricing_trial_note') }}</span>
                </div>
                <span v-else class="text-muted small">{{ __('message.pricing_trial_off') }}</span>
            </div>
            <div v-if="offSale.length" class="d-flex flex-wrap align-items-center gap-2 small">
                <span class="text-uppercase text-muted fw-semibold" style="font-size: .72rem">{{ __('message.pricing_off_sale') }}</span>
                <span v-for="r in offSale" :key="r.key" class="badge bg-body border text-body fw-normal py-1 px-2">
                    <strong>{{ r.label }}</strong> ({{ r.term.live_licenses || 0 }})
                    <button type="button" class="btn btn-link btn-sm p-0 ms-1 text-decoration-none fw-semibold" style="font-size: .76rem" @click="p.setOption(r, true)">{{ __('message.pricing_restore') }}</button>
                </span>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, h, nextTick } from 'vue'
import { isEmpty } from '../../plans/planFeatures'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import Switch from '@/components/Reusable/FormField/Switch.vue'
import PickModal from './PickModal.vue'

const props = defineProps({
    p:              { type: Object, required: true },  // usePricing
    all:            { type: Array, required: true },   // every enabled currency: { id, symbol, label }
    addableOptions: { type: Array, required: true },   // { id, name } of billing options not on the product
    tried:          { type: Boolean, default: false }, // a save was tried: mark what's missing
    mobile:         { type: Boolean, default: false },
})
const emit = defineEmits(['add-currency', 'remove-currency', 'add-option', 'remove-option', 'fill'])

const p = props.p
const rows = computed(() => p.pricedRows.value)
const offSale = computed(() => p.optionRows.value.filter(r => r.term && !r.on))
const currencies = computed(() => p.currencies.value)
const main = computed(() => currencies.value[0])
const trial = computed(() => p.trial.value)

const info = cur => props.all.find(c => c.id === cur) ?? {}
const symbol = cur => info(cur).symbol || cur
const addableCurrencies = computed(() => props.all.filter(c => !currencies.value.includes(c.id)).map(c => ({ id: c.id, name: `${c.id} — ${c.label ?? c.id}`, meta: c.symbol })))
const missing = cur => rows.value.filter(r => isEmpty(r.term.prices[cur]?.add_price)).length

const live = r => (r.term.live_licenses ? __('message.pricing_live_count', { count: r.term.live_licenses }) : __('message.pricing_no_orders'))
const removeText = r => (r.term.in_use ? __('message.pricing_take_off_sale') : __('message.pricing_remove_cycle'))
const oneTime = r => r.label === 'One Time'

// The billing option and currency pickers are open
const picking = ref(false)
const pickingCur = ref(false)

// Offer and renewal boxes: hidden until asked for, or until one of them has something to fix
const extra = ref(false)
const extraOpen = computed(() => extra.value || p.issues.value.some(x => /^(offer|renew)-/.test(x.id ?? '')))
// The note under a box, when it has something to fix
const noteAt = id => p.problemAt(id, props.tried)
const errorLine = note => (note ? h('div', { class: 'text-danger text-end fw-semibold mt-1', style: 'font-size: .72rem' }, note) : null)

// A renewal not set apart follows the price: it is kept empty, which means "same as the price"
const text = v => (v === null || v === undefined ? '' : String(v))
const price = (r, cur) => p.priceOf(r.term, cur)
const customRenew = (r, cur) => text(price(r, cur).renew_price) !== '' && text(price(r, cur).renew_price) !== text(price(r, cur).add_price)
function setPrice(r, cur, v) {
    const pr = price(r, cur)
    if (!customRenew(r, cur)) pr.renew_price = ''
    pr.add_price = v
}

// The fill strip
const filling = ref(null)
const rate = ref('')
function openFill(cur) {
    filling.value = filling.value === cur ? null : cur
    rate.value = ''
    nextTick(() => document.getElementById('fill_rate')?.focus())
}
function fill() {
    if (!(Number(rate.value) > 0)) return
    emit('fill', filling.value, Number(rate.value))
    filling.value = null
}

// The option's store note, the same in every currency
function NoteBox({ r }) {
    return h(TextField, { id: `note-${r.key}`, name: `option_note_${r.key}`, classname: 'mb-0', inputClass: 'form-control-sm', autocomplete: 'off', max: 255,
        error: noteAt(`note-${r.key}`) ?? undefined,
        placeholder: __('message.pricing_note_placeholder'), ariaLabel: `${r.label}: ${__('message.pricing_note_optional')}`,
        value: r.term.price_description ?? '', onChange: v => (r.term.price_description = v) })
}
NoteBox.props = ['r']

// One price box, the currency's symbol before it (TextField puts a unit after the box, not before)
function PriceBox({ r, cur }) {
    const note = noteAt(`price-${r.key}-${cur}`)
    const bad = !!note
    return h('div', [
        h('div', { class: 'input-group input-group-sm' }, [
            h('span', { class: 'input-group-text bg-light text-muted' }, symbol(cur)),
            h('input', {
                id: `price-${r.key}-${cur}`, name: `option_price_${r.key}_${cur}`, type: 'number', step: 1, min: 0, inputmode: 'numeric', autocomplete: 'off',
                class: ['form-control text-end fw-semibold tabular-nums', { 'is-invalid': bad }], placeholder: '0', 'aria-invalid': bad ? 'true' : undefined,
                'aria-label': `${r.label} ${cur} ${__('message.price')}`, value: text(price(r, cur).add_price), onInput: e => setPrice(r, cur, e.target.value),
            }),
        ]),
        errorLine(note),
    ])
}
PriceBox.props = ['r', 'cur']

// Offer % and renewal, when switched on
function ExtraBoxes({ r, cur }) {
    const pr = price(r, cur)
    const row = (label, box) => h('div', { class: 'd-flex align-items-center justify-content-between gap-2' }, [h('span', { class: 'text-muted', style: 'font-size: .72rem' }, label), box])
    const box = { class: 'form-control form-control-sm text-end tabular-nums py-0', style: 'width: 74px; font-size: .76rem', autocomplete: 'off' }
    return h('div', { class: 'mt-2 pt-2 border-top d-flex flex-column gap-1' }, [
        row(__('message.pricing_offer_pct'), h('input', { ...box, id: `offer-${r.key}-${cur}`, name: `option_offer_${r.key}_${cur}`, type: 'number', step: 'any', min: 0, max: 100, placeholder: '—',
            class: [box.class, { 'is-invalid': noteAt(`offer-${r.key}-${cur}`) }],
            'aria-label': `${r.label} ${cur} ${__('message.plan_offer_percent')}`, value: text(pr.offer_price), onInput: e => (pr.offer_price = e.target.value) })),
        errorLine(noteAt(`offer-${r.key}-${cur}`)),
        oneTime(r)
            ? h('div', { class: 'text-muted text-end', style: 'font-size: .72rem' }, __('message.pricing_no_renew'))
            : row(__('message.pricing_renews'), h('input', { ...box, id: `renew-${r.key}-${cur}`, name: `option_renew_${r.key}_${cur}`, type: 'number', step: 1, min: 0, inputmode: 'numeric', placeholder: __('message.pricing_same'),
                class: [box.class, { 'is-invalid': noteAt(`renew-${r.key}-${cur}`) }],
                'aria-label': `${r.label} ${cur} ${__('message.pricing_renews')}`, value: customRenew(r, cur) ? text(pr.renew_price) : '', onInput: e => (pr.renew_price = e.target.value) })),
        oneTime(r) ? null : errorLine(noteAt(`renew-${r.key}-${cur}`)),
    ])
}
ExtraBoxes.props = ['r', 'cur']

// With the boxes hidden: an offer or renewal already set, as a line that opens them
function Summary({ r, cur }) {
    const pr = price(r, cur)
    const offer = Number(pr.offer_price) > 0
    const renew = !oneTime(r) && customRenew(r, cur)
    if (!offer && !renew) return null
    return h('button', { type: 'button', class: 'btn btn-link btn-sm p-0 w-100 text-end text-decoration-none mt-1', style: 'font-size: .72rem', onClick: () => (extra.value = true) }, [
        offer ? h('span', { class: 'text-success fw-semibold d-block' }, __('message.pricing_off_first', { percent: pr.offer_price })) : null,
        renew ? h('span', { class: 'text-muted d-block' }, __('message.pricing_renews_at', { price: `${symbol(cur)}${pr.renew_price}` })) : null,
    ])
}
Summary.props = ['r', 'cur']
</script>
