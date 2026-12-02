<template>
    <!-- One editor per feature: as little text as possible; the explanations sit in tooltips and the
         summary at the top says what the customer gets. -->
    <AppModal :showModal="true" :onClose="() => emit('close')" :containerStyle="{ maxWidth: '680px' }" modalBodyClass="plan-feature-body">
        <template #title>
            <h4>{{ editing.label }} <small v-if="editing.code" class="text-muted fw-normal" translate="no">{{ editing.code }}</small></h4>
        </template>
        <template #fields>
            <!-- The result first, as a short list that updates while the admin edits below -->
            <div v-if="summaryLines.length" class="bg-light border rounded p-3 mb-3" role="status" aria-live="polite">
                <h6 class="text-uppercase text-muted small fw-bold mb-2">{{ __('message.plan_customers_get') }}</h6>
                <ul class="list-unstyled mb-0">
                    <li v-for="line in summaryLines" :key="line.text" class="d-flex align-items-baseline gap-2" :class="line.cls">
                        <i :class="line.icon" class="fa-fw" aria-hidden="true"></i><span>{{ line.text }}</span>
                    </li>
                </ul>
            </div>

            <!-- Three short sections, each under a small heading: availability, what the plan gives, pricing -->
            <!-- 1. Included or Add-on: one choice, explained on hover -->
            <section v-if="modes.length > 1" class="mb-3">
                <h6 class="text-uppercase text-muted small fw-bold mb-2">{{ __('message.plan_section_availability') }}</h6>
                <div class="btn-group w-100" role="radiogroup" :aria-label="__('message.plan_feature_how')">
                    <template v-for="m in modes" :key="m.id">
                        <input :id="`mode-${m.id}`" v-model="editing.mode" type="radio" class="btn-check" name="mode" :value="m.id" autocomplete="off" />
                        <label class="btn" :class="editing.mode === m.id ? 'btn-primary' : 'btn-light border'" :for="`mode-${m.id}`" v-tooltip="m.desc">
                            {{ m.name }}
                        </label>
                    </template>
                </div>
            </section>

            <!-- 2. What the plan gives (an on/off feature is simply on) -->
            <section v-if="editing.mode === 'included' && editing.type !== 'boolean'" :class="{ 'border-top pt-3': modes.length > 1 }">
                <h6 class="text-uppercase text-muted small fw-bold mb-2">{{ __('message.plan_mode_value') }}</h6>
                <div class="row">
                    <template v-if="editing.type === 'number'">
                        <div class="col-md-6">
                            <RadioButton name="value_kind" :label="editing.code === 'agents' ? __('message.plan_agents_included') : __('message.entitlement_limit')"
                                         :value="editing.unlimited ? 'unlimited' : 'limited'" :options="LIMIT_KINDS"
                                         :onChange="(k) => setLimit(editing.value, k === 'unlimited')" />
                        </div>
                        <div v-if="!editing.unlimited" class="col-md-6">
                            <TextField name="value" type="number" inputmode="numeric" autocomplete="off" :required="true" :value="String(editing.value ?? '')"
                                       :error="valueError" :label="__('message.plan_feature_amount')" :onChange="(v) => (editing.value = v)" />
                        </div>
                    </template>
                    <div v-else class="col-md-6">
                        <DynamicSelect v-if="editing.type === 'select'" name="value" :label="__('message.plan_feature_value')" :elements="choices"
                                       :value="choices.find(o => o.id === editing.value) ?? null" :clearable="false"
                                       :onChange="(o) => (editing.value = o?.id ?? '')" />
                        <DynamicSelect v-else-if="editing.type === 'date'" name="ends" :label="__('message.plan_date_ends')" :elements="endOptions"
                                       :value="endOptions.find(o => o.id === (editing.value?.ends ?? 'subscription')) ?? null" :clearable="false"
                                       :onChange="(o) => o && setEnds({ ends: o.id })" />
                        <TextField v-else name="value" :label="__('message.plan_feature_value')" :value="String(editing.value ?? '')"
                                   :onChange="(v) => (editing.value = v)" />
                    </div>
                    <!-- A date on its own schedule: every N days / months / years, or a fixed date -->
                    <template v-if="editing.type === 'date' && editing.value?.ends === 'custom'">
                        <div class="col-md-3">
                            <TextField name="every" type="number" inputmode="numeric" :label="__('message.plan_date_every')" :value="String(editing.value.every ?? '')"
                                       :onChange="(v) => setEnds({ every: v })" />
                        </div>
                        <div class="col-md-3">
                            <DynamicSelect name="unit" :label="__('message.plan_date_unit')" :elements="unitOptions" :clearable="false" :searchable="false"
                                           :value="unitOptions.find(o => o.id === (editing.value.unit ?? 'day')) ?? null"
                                           :onChange="(o) => o && setEnds({ unit: o.id })" />
                        </div>
                    </template>
                    <div v-if="editing.type === 'date' && editing.value?.ends === 'fixed'" class="col-md-6">
                        <TextField name="date" type="date" :label="__('message.date')" :value="editing.value.date ?? ''"
                                   :onChange="(v) => setEnds({ date: v })" />
                    </div>
                </div>
            </section>

            <!-- 3. Pricing: sell extra units of a limited number, or the add-on's price -->
            <section v-if="canBuyMore(editing) || pricesShown(editing)" class="border-top pt-3">
                <h6 class="text-uppercase text-muted small fw-bold mb-2">{{ __('message.plan_section_pricing') }}</h6>
                <Checkbox v-if="canBuyMore(editing)" name="buy_more" classname="mb-3" :label="__('message.plan_feature_buy_more')"
                          :hint="__('message.plan_feature_buy_more_help')" :value="!!editing.buyMore" :onChange="(v) => (editing.buyMore = v)" />

                <!-- One row per currency; what each column means is on its header -->
                <template v-if="pricesShown(editing)">
                    <p v-if="agentsAll(editing)" class="small text-muted mb-2">{{ __('message.plan_price_agents_all') }}</p>
                    <p v-if="!currencies.length" class="text-muted mb-0">{{ __('message.plan_no_currencies') }}</p>
                    <div v-else class="table-responsive">
                        <table class="table table-bordered align-middle mb-0">
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('message.currency') }}</th>
                                    <th scope="col">{{ priceTitle }} <ToolTip :message="priceHelp" size="small" /></th>
                                    <th scope="col">{{ __('message.renew-price') }} <ToolTip :message="__('message.plan_renew_help')" size="small" /></th>
                                    <th scope="col">{{ __('message.plan_offer_percent') }} <ToolTip :message="__('message.plan_offer_help')" size="small" /></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="cur in currencies" :key="cur">
                                    <th scope="row" translate="no">{{ cur }}</th>
                                    <td><TextField :name="`unit_${cur}`" :id="`unit_${cur}`" type="number" inputmode="decimal" autocomplete="off" :ariaLabel="`${priceTitle} (${cur})`" classname="mb-0" :value="String(editing.prices[cur].unit_price ?? '')" :placeholder="__('message.entitlement_not_sold')"
                                                   :onChange="(v) => (editing.prices[cur].unit_price = v)" /></td>
                                    <td><TextField :name="`renew_${cur}`" type="number" inputmode="decimal" autocomplete="off" :ariaLabel="`${__('message.renew-price')} (${cur})`" classname="mb-0" :value="String(editing.prices[cur].renew_price ?? '')" :placeholder="__('message.entitlement_same_as_price')"
                                                   :onChange="(v) => (editing.prices[cur].renew_price = v)" /></td>
                                    <td><TextField :name="`offer_${cur}`" type="number" inputmode="decimal" autocomplete="off" :ariaLabel="`${__('message.plan_offer_percent')} (${cur})`" classname="mb-0" :value="String(editing.prices[cur].offer_percent ?? '')" :placeholder="__('message.plan_no_offer')"
                                                   :onChange="(v) => (editing.prices[cur].offer_percent = v)" /></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div v-if="priceError" class="text-danger small mt-2" role="alert">{{ priceError }}</div>
                </template>
            </section>
        </template>
        <template #controls>
            <action-button action="apply" @click="applyEditor" />
        </template>
    </AppModal>
</template>
<script setup>
import { ref, computed, watch } from 'vue'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import RadioButton from '@/components/Reusable/FormField/RadioButton.vue'
import Checkbox from '@/components/Reusable/FormField/Checkbox.vue'
import ToolTip from '@/components/Reusable/Tooltip.vue'
import { validateForm } from '@/helpers/formUtils.js'
import { planFeatureSchema } from '@/validations/admin/planValidations'
import { isEmpty, endsText, canBeAddon } from './planFeatures'

/**
 * Edits a copy of one plan feature; Apply emits { mode, value, prices } for the parent to write back.
 * Prices hold one row per plan currency (a currency added later gets an empty row).
 */
const props = defineProps({
    item:       { type: Object, required: true },
    currencies: { type: Array, default: () => [] },
})
const emit = defineEmits(['apply', 'close'])

const priceError = ref('')
const valueError = ref('')

const editing = ref({
    ...props.item,
    value: props.item.value && typeof props.item.value === 'object' ? { ...props.item.value } : props.item.value,
    unlimited: props.item.type === 'number' && isEmpty(props.item.value), // unlimited is stored as an empty value
    prices: Object.fromEntries(Object.entries(props.item.prices ?? {}).map(([cur, p]) => [cur, { ...p }])),
})
editing.value.buyMore = props.currencies.some(c => !isEmpty(editing.value.prices[c]?.unit_price)) // a price sells more

// One price row per plan currency, also for a currency added to the plan while this is open.
watch(() => props.currencies, list => list.forEach(cur => {
    editing.value.prices[cur] ??= { unit_price: '', renew_price: '', offer_percent: '' }
}), { immediate: true })

const choices = computed(() => (editing.value.options ?? []).map(o => ({ id: o, name: o })))

// Only numbers and on/off features can be bought, so only they can be optional. Not Agents.
const modes = computed(() => [
    { id: 'included', name: __('message.plan_mode_included'), desc: __('message.plan_feature_included_desc') },
    ...(canBeAddon(editing.value) ? [{ id: 'optional', name: __('message.plan_mode_addon'), desc: __('message.plan_feature_addon_desc') }] : []),
])

const endOptions  = ['subscription', 'custom', 'month_end', 'year_end', 'fixed', 'never'].map(k => ({ id: k, name: __(`message.plan_date_ends_${k}`) }))
const unitOptions = ['day', 'month', 'year'].map(u => ({ id: u, name: __(`message.plan_date_unit_${u}`) }))

function setEnds(patch) {
    const next = { ...(editing.value.value ?? {}), ...patch }
    if (patch.ends === 'custom') next.unit ??= 'day'
    editing.value.value = next
}

// A number is Limited (with its limit beside it) or Unlimited, saved as an empty value.
const LIMIT_KINDS = [{ value: 'limited', name: __('message.limited') }, { value: 'unlimited', name: __('message.unlimited') }]

function setLimit(value, unlimited) {
    editing.value.unlimited = unlimited
    editing.value.value = unlimited ? null : value
}

// ── What extra costs ──
const isLimited = e => e.type === 'number' && !e.unlimited
// A plan including 0 agents sells every agent, so its price can't be switched off.
const agentsAll = e => e.code === 'agents' && e.mode === 'included' && isLimited(e) && !isEmpty(e.value) && Number(e.value) === 0
// "Let customers buy more" is offered for an included, limited number.
const canBuyMore = e => e.mode === 'included' && isLimited(e) && !agentsAll(e)
const pricesShown = e => e.mode === 'optional' || agentsAll(e) || (canBuyMore(e) && !!e.buyMore)
const pricedIn = e => props.currencies.filter(c => !isEmpty(e.prices[c]?.unit_price))

const priceTitle = computed(() => {
    const e = editing.value
    if (e.mode === 'optional') return e.type === 'number' ? __('message.plan_price_per_unit') : __('message.plan_price_addon')
    return e.code === 'agents' ? __('message.plan_price_per_agent') : __('message.plan_price_extra_unit')
})

const priceHelp = computed(() => {
    const e = editing.value
    if (agentsAll(e)) return __('message.plan_price_agents_all')
    if (e.mode === 'optional') return e.type === 'number' ? __('message.plan_price_unit_help') : __('message.plan_price_addon_help')
    return __('message.plan_price_extra_help')
})

// What customers get, as short lines with an icon each: included (✓), extra to buy (+), not offered (−),
// and what still needs filling in (!), e.g. ["✓ 10 Storage", "+ Extra: USD 2 each", "− Not sold in INR"].
const LINE = {
    gets:  { icon: 'fas fa-check', cls: 'text-success' },
    buy:   { icon: 'fas fa-plus', cls: 'text-primary' },
    not:   { icon: 'fas fa-minus', cls: 'text-muted' },
    todo:  { icon: 'fas fa-triangle-exclamation', cls: 'text-warning' },
}
const summaryLines = computed(() => {
    const e = editing.value
    const name = e.label
    const priced = pricedIn(e)
    const prices = priced.map(c => `${c} ${e.prices[c].unit_price}`).join(', ')
    const lines = []
    const add = (kind, text) => lines.push({ ...LINE[kind], text })
    const needsPrice = () => add('todo', __('message.plan_get_set_price'))

    if (e.mode === 'optional') {
        add('not', __('message.plan_get_not_included'))
        if (priced.length) add('buy', __(e.type === 'number' ? 'message.plan_get_addon_units' : 'message.plan_get_addon', { prices }))
        else needsPrice()
    } else if (agentsAll(e)) {
        priced.length ? add('buy', __('message.plan_get_agents_all', { prices })) : needsPrice()
    } else {
        if (e.type === 'boolean') add('gets', name)
        else if (e.type === 'date') add('gets', __('message.plan_get_ends', { name, when: endsText(e.value) }))
        else if (e.type === 'number' && e.unlimited) add('gets', __('message.plan_get_unlimited', { name }))
        else if (isEmpty(e.value)) add('todo', __('message.plan_get_set_amount'))
        else add('gets', e.type === 'number' ? `${e.value} ${name}` : `${name}: ${e.value}`)
        if (canBuyMore(e)) {
            if (!pricesShown(e)) add('not', __('message.plan_get_no_extra'))
            else priced.length ? add('buy', __('message.plan_get_extra', { name, prices })) : needsPrice()
        }
    }
    const missing = props.currencies.filter(c => !priced.includes(c))
    if (pricesShown(e) && priced.length && missing.length) add('not', __('message.plan_get_not_sold', { currencies: missing.join(', ') }))
    return lines
})

async function applyEditor() {
    const e = editing.value
    const shown = pricesShown(e)
    const ok = await validateForm(planFeatureSchema,
        { ...e, currencies: props.currencies, pricesShown: shown, agentsAll: agentsAll(e) },
        errs => {
            valueError.value = errs.value ?? ''
            priceError.value = errs.prices ?? ''
        })
    if (!ok) return
    // Nothing to sell (included on/off, unlimited, "buy more" off): no prices kept.
    if (!shown) Object.values(e.prices).forEach(p => Object.assign(p, { unit_price: '', renew_price: '', offer_percent: '' }))
    emit('apply', { mode: e.mode, value: e.value, prices: e.prices })
}

defineExpose({ editing, summaryLines, applyEditor })
</script>
