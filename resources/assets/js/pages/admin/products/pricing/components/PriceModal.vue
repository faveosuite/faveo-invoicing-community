<template>
    <!-- What the price table's buttons open: one billing option, one currency, or either list -->
    <AppModal :showModal="true" :onClose="() => emit('close')" :modalBodyClass="kind === 'options' || kind === 'currencies' ? '' : 'pp-modal-body'">
        <template #title><h4>{{ title }}</h4></template>
        <template #fields>
            <template v-if="kind === 'option' && row?.term">
                <div class="pp-row mb-3">
                    <span class="pp-tag" :class="{ amber: !row.on }">{{ __(row.on ? 'message.pricing_on_sale' : 'message.pricing_off_sale_state') }}</span>
                    <small>{{ __('message.pricing_licenses', { count: row.term.live_licenses || 0 }) }}</small>
                </div>
                <TextField :id="`note-${row.key}`" :name="`option_note_${row.key}`" type="textarea" rows="3" :length="255" :label="__('message.pricing_description')" :placeholder="__('message.pricing_note_placeholder')"
                           :error="p.problemAt(`note-${row.key}`, tried) ?? undefined" :value="row.term.price_description ?? ''" :onChange="v => (row.term.price_description = v)" />
                <p>{{ __('message.pricing_description_help') }}</p>
                <hr>
                <h2>{{ __('message.pricing_availability') }}</h2>
                <p>{{ __('message.pricing_availability_help') }}</p>
                <div class="pp-row pp-opt">
                    <div v-if="!row.on"><b>{{ __('message.pricing_restore') }}</b><p>{{ __('message.pricing_restore_help') }}</p></div>
                    <div v-else-if="row.term.in_use"><b>{{ __('message.pricing_take_off_sale') }}</b><p>{{ __('message.pricing_take_off_help') }}</p></div>
                    <div v-else><b>{{ __('message.remove') }}</b><p>{{ __('message.pricing_remove_help') }}</p></div>
                    <action-button v-if="!row.on" variant="light" class="border" :label="__('message.pricing_restore')" @click="() => { p.setOption(row, true); emit('close') }" />
                    <action-button v-else-if="row.term.in_use" variant="light" class="border" :label="__('message.pricing_take_off_sale')" @click="emit('remove-option', row)" />
                    <action-button v-else variant="outline-danger" :label="__('message.remove')" @click="emit('remove-option', row)" />
                </div>
                <p v-if="row.term.in_use" class="pp-opt">{{ __('message.pricing_in_use_help') }}</p>
            </template>

            <template v-else-if="kind === 'currency'">
                <p>{{ info(cur).label }}</p>
                <!-- Empty prices worked out from the main currency, at a rate typed here (rates aren't stored) -->
                <form v-if="cur !== main" class="pp-fill" novalidate @submit.prevent="Number(rate) > 0 && emit('fill', cur, Number(rate))">
                    <hr>
                    <h2>{{ __('message.pricing_fill_title', { currency: cur }) }}</h2>
                    <p>{{ __('message.pricing_fill_note') }}</p>
                    <div class="pp-row mt-3">
                        <label for="fill_rate" class="mb-0">1 {{ main }} =</label>
                        <TextField id="fill_rate" name="fill_rate" type="number" inputmode="decimal" classname="mb-0" inputClass="text-end" autocomplete="off" :inputStyle="{ width: '110px' }"
                                   :placeholder="__('message.pricing_fill_example')" :value="rate" :onChange="v => (rate = String(v))" />
                        <span>{{ cur }}</span>
                        <action-button type="submit" action="apply" class="ms-auto" :label="__('message.pricing_fill_empty')" :disabled="!(Number(rate) > 0)" />
                    </div>
                </form>
                <hr>
                <div class="pp-row pp-opt">
                    <div><b>{{ __('message.pricing_remove_currency', { currency: cur }) }}</b><p>{{ __(currencies.length > 1 ? 'message.pricing_remove_currency_help' : 'message.pricing_last_currency') }}</p></div>
                    <action-button v-if="currencies.length > 1" variant="outline-danger" :label="__('message.remove')" @click="emit('remove-currency', cur)" />
                </div>
            </template>

            <!-- Everything on sale, off sale, and what can be added -->
            <template v-else-if="kind === 'options' || kind === 'currencies'">
                <p>{{ __(kind === 'options' ? 'message.pricing_options_help' : 'message.pricing_currencies_help') }}</p>
                <!-- Several at once, found by typing -->
                <div v-if="addable.length" class="pp-add">
                    <DynamicSelect name="pick_new" classname="mb-0" :label="__(kind === 'options' ? 'message.pricing_add_option' : 'message.pricing_add_currency')" :elements="addable" :multiple="true" :closeOnSelect="false"
                                   :value="picked" :onChange="v => (picked = v ?? [])" />
                    <action-button action="add" :disabled="!picked.length" @click="addPicked" />
                </div>
                <!-- Scrolls by itself, so the dropdown above isn't cut off -->
                <div class="pp-list">
                    <template v-for="g in catalog" :key="g.name">
                        <template v-if="g.items.length">
                            <h3>{{ g.name }}</h3>
                            <div v-for="x in g.items" :key="x.id" class="pp-row pp-item">
                                <div><b>{{ x.name }}</b><small>{{ x.meta }}</small></div>
                                <action-button variant="light" size="sm" class="border ms-auto" :label="__('message.pricing_manage')"
                                               @click="emit('open', kind === 'options' ? { kind: 'option', key: x.id } : { kind: 'currency', cur: x.id })"><span class="visually-hidden">{{ x.name }}</span></action-button>
                            </div>
                        </template>
                    </template>
                </div>
            </template>
        </template>
    </AppModal>
</template>

<script setup>
import { ref, computed } from 'vue'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'

const props = defineProps({
    p:              { type: Object, required: true },  // usePricing
    all:            { type: Array, required: true },   // every enabled currency: { id, symbol, label }
    addableOptions: { type: Array, required: true },   // { id, name, meta } of billing options not on the product
    kind:           { type: String, required: true },  // option | currency | options | currencies
    optionKey:      { type: String, default: '' },     // the billing option, for 'option'
    cur:            { type: String, default: '' },     // the currency, for 'currency'
    tried:          { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'open', 'add-option', 'remove-option', 'add-currency', 'remove-currency', 'fill'])

const p = props.p
const row = computed(() => p.optionRows.value.find(r => r.key === props.optionKey))
const currencies = computed(() => p.currencies.value)
const main = computed(() => currencies.value[0])
const info = cur => props.all.find(c => c.id === cur) ?? {}
const title = computed(() => ({
    option: row.value?.label ?? '', currency: props.cur, options: __('message.pricing_billing_options'), currencies: __('message.pricing_currencies'),
}[props.kind]))

const rate = ref('')
// What can still be added, and what's picked of it
const addable = computed(() => (props.kind === 'options' ? props.addableOptions
    : props.all.filter(c => !currencies.value.includes(c.id)).map(c => ({ id: c.id, name: c.label && c.label !== c.id ? `${c.id} — ${c.label}` : c.id }))))
const picked = ref([])
function addPicked() {
    picked.value.forEach(x => emit(props.kind === 'options' ? 'add-option' : 'add-currency', x.id))
    picked.value = []
}

const optionItem = r => ({ id: r.key, name: r.label, meta: __('message.pricing_licenses', { count: r.term.live_licenses || 0 }) })
const currencyItem = id => ({ id, name: id, meta: info(id).label })
const catalog = computed(() => (props.kind === 'options' ? [
    { name: __('message.pricing_on_sale'), items: p.pricedRows.value.map(optionItem) },
    { name: __('message.pricing_off_sale_state'), items: p.optionRows.value.filter(r => r.term && !r.on).map(optionItem) },
] : [
    { name: __('message.pricing_on_sale'), items: currencies.value.map(currencyItem) },
]))
</script>
