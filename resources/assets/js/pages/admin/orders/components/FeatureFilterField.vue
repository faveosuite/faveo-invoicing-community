<template>
    <div class="mb-3">
        <label class="form-label fw-bold" :for="id">
            {{ __('message.order_filter_by_feature') }}
            <i class="fas fa-question-circle text-muted ms-1" v-tooltip="__('message.order_filter_by_feature_hint')"></i>
        </label>
        <div class="dropdown">
            <!-- Looks like the other fields; shows what is picked -->
            <button
                :id="id"
                ref="toggleButton"
                type="button"
                class="form-select text-start text-truncate"
                data-bs-toggle="dropdown"
                data-bs-auto-close="outside"
                aria-expanded="false"
                :title="summary"
            >
                <span :class="{ 'text-muted': !model.length }">{{ summary || __('message.order_filter_features_any') }}</span>
            </button>

            <!-- One panel of a fixed size: the list, or one feature's options in the same space -->
            <div class="dropdown-menu p-0 shadow-sm" style="width: 600px; max-width: calc(100vw - 2rem); min-width: 100%; overflow: visible">
                <template v-if="!openItem">
                    <div class="d-flex align-items-center px-2 border-bottom" :style="{ height: HEAD_HEIGHT }">
                        <input
                            v-model="search"
                            type="search"
                            class="form-control form-control-sm"
                            :placeholder="__('message.order_feature_search_count', { count: items.length })"
                            :aria-label="__('message.order_feature_search')"
                        />
                    </div>

                    <!-- Phone: the categories as a select -->
                    <div class="d-sm-none p-2 border-bottom">
                        <select v-model="view" class="form-select form-select-sm" :aria-label="__('message.category')">
                            <option v-for="c in categories" :key="c.key" :value="c.key">{{ c.name }} ({{ c.picked ? `${c.picked}/${c.count}` : c.count }})</option>
                        </select>
                    </div>

                    <div class="d-flex" :style="{ height: BODY_HEIGHT }">
                        <!-- Categories -->
                        <div class="d-none d-sm-block border-end bg-light flex-shrink-0 overflow-auto py-1" style="width: 170px">
                            <button
                                v-for="c in categories"
                                :key="c.key"
                                type="button"
                                :class="['btn btn-sm w-100 d-flex justify-content-between align-items-center border-0 rounded-0 px-3 py-2 text-start',
                                         view === c.key ? 'bg-primary text-white' : 'text-body']"
                                :aria-pressed="view === c.key"
                                @click="view = c.key"
                            >
                                <span class="text-truncate">{{ c.name }}</span>
                                <span :class="['small', view === c.key ? 'text-white' : (c.picked ? 'text-primary fw-bold' : 'text-muted')]">{{ c.picked ? `${c.picked}/${c.count}` : c.count }}</span>
                            </button>
                        </div>

                        <!-- Features: name on the left, its control in one right-hand column -->
                        <div class="flex-grow-1 overflow-auto" style="min-width: 0">
                            <template v-for="group in groups" :key="group.name">
                                <div v-if="groups.length > 1" class="bg-light border-bottom px-3 py-1 small fw-bold text-muted sticky-top">{{ group.name }} ({{ group.items.length }})</div>
                                <div v-for="item in group.items" :key="item.code" class="d-flex align-items-center border-bottom px-3" style="min-height: 40px">
                                    <span :class="['flex-grow-1 text-truncate pe-2', { 'fw-bold': row(item) }]" :title="item.label">{{ item.label }}</span>
                                    <div class="d-flex justify-content-end flex-shrink-0" style="width: 150px">
                                        <div v-if="item.type === 'boolean'" class="btn-group btn-group-sm" role="group" :aria-label="item.label">
                                            <button
                                                type="button"
                                                style="width: 62px"
                                                :class="['btn', row(item)?.has === 'yes' ? 'btn-primary' : 'btn-outline-secondary']"
                                                :aria-pressed="row(item)?.has === 'yes'"
                                                @click="setHas(item, 'yes')"
                                            >{{ __('message.order_filter_feature_have') }}</button>
                                            <button
                                                type="button"
                                                style="width: 62px"
                                                :class="['btn', row(item)?.has === 'no' ? 'btn-danger' : 'btn-outline-secondary']"
                                                :aria-pressed="row(item)?.has === 'no'"
                                                @click="setHas(item, 'no')"
                                            >{{ __('message.order_filter_feature_dont') }}</button>
                                        </div>
                                        <button
                                            v-else
                                            type="button"
                                            class="btn btn-sm btn-outline-secondary d-flex justify-content-between align-items-center gap-2"
                                            :class="{ 'border-primary text-primary': row(item) }"
                                            style="width: 124px"
                                            :aria-label="`${__('message.order_filter_feature_how')}: ${item.label}`"
                                            :title="row(item) ? rule(row(item)) : ''"
                                            @click="edit(item)"
                                        >
                                            <span class="text-truncate">{{ row(item) ? rule(row(item)) : __(`message.order_feature_type_${item.type}`) }}</span>
                                            <i class="fas fa-chevron-right small" aria-hidden="true"></i>
                                        </button>
                                    </div>
                                </div>
                            </template>
                            <div v-if="!groups.length" class="text-center text-muted small py-5">
                                <div class="mb-2">{{ __('message.no_records_found') }}</div>
                                <button v-if="search" type="button" class="btn btn-sm btn-light border" @click="search = ''">{{ __('message.order_feature_clear_search') }}</button>
                            </div>
                        </div>
                    </div>

                    <div class="d-flex align-items-center gap-3 border-top bg-light px-3 py-2">
                        <span class="small text-muted">{{ model.length ? __('message.order_filter_features_picked', { count: model.length }) : __('message.order_filter_features_any') }}</span>
                        <button v-if="model.length" type="button" class="btn btn-link btn-sm p-0" @click="model = []">{{ __('message.order_clear_filters') }}</button>
                        <button type="button" class="btn btn-primary btn-sm ms-auto" @click="close">{{ __('message.done') }}</button>
                    </div>
                </template>

                <!-- One feature: how it must match. A draft: nothing changes until Apply. -->
                <div v-else role="group" :aria-label="openItem.label" @keydown.esc.stop.prevent="back" @keydown.enter.prevent="apply">
                    <div class="d-flex align-items-center gap-2 px-2 border-bottom" :style="{ height: HEAD_HEIGHT }">
                        <button type="button" class="btn btn-link btn-sm text-body" :aria-label="__('message.back')" @click="back">
                            <i class="fas fa-arrow-left" aria-hidden="true"></i>
                        </button>
                        <span class="fw-bold text-truncate">{{ openItem.label }}</span>
                        <span class="small text-muted text-nowrap ms-auto pe-2">{{ categoryOf(openItem) }} · {{ __(`message.order_feature_type_${openItem.type}`) }}</span>
                    </div>

                    <div class="p-3 overflow-auto" :style="{ height: BODY_HEIGHT }">
                        <span class="form-label fw-bold small d-inline-block">{{ __('message.order_filter_feature_how') }}</span>
                        <div class="btn-group btn-group-sm d-flex mb-3" role="group" :aria-label="openItem.label">
                            <button
                                v-for="o in ops"
                                :key="o.id"
                                type="button"
                                :class="['btn flex-fill', draft.op === o.id ? (o.id === 'no' || o.id === 'ended' ? 'btn-danger' : 'btn-primary') : 'btn-outline-secondary']"
                                :aria-pressed="draft.op === o.id"
                                @click="draft.op = o.id; error = ''"
                            >{{ o.name }}</button>
                        </div>

                        <!-- Number: one box per bound; unlimited counts above any number -->
                        <template v-if="openItem.type === 'number' && ['min', 'max', 'between'].includes(draft.op)">
                            <div class="row g-3">
                                <div v-if="draft.op !== 'max'" class="col-6">
                                    <label class="form-label fw-bold small" :for="`${id}-min`">{{ __('message.order_filter_feature_min') }}</label>
                                    <input :id="`${id}-min`" v-model="draft.min" type="number" min="0" class="form-control form-control-sm" />
                                </div>
                                <div v-if="draft.op !== 'min'" class="col-6">
                                    <label class="form-label fw-bold small" :for="`${id}-max`">{{ __('message.order_filter_feature_max') }}</label>
                                    <input :id="`${id}-max`" v-model="draft.max" type="number" min="0" class="form-control form-control-sm" />
                                </div>
                            </div>
                            <div class="small text-muted mt-2">{{ __(draft.op === 'min' ? 'message.order_filter_unlimited_in' : 'message.order_filter_unlimited_out') }}</div>
                        </template>

                        <!-- Choice: any of the ticked options -->
                        <template v-else-if="openItem.type === 'select' && draft.op === 'yes' && openItem.options?.length">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="form-label fw-bold small mb-0">{{ __('message.order_filter_feature_in') }}</span>
                                <span class="d-flex gap-3">
                                    <button type="button" class="btn btn-link btn-sm p-0" @click="draft.in = [...openItem.options]">{{ __('message.select_all') }}</button>
                                    <button type="button" class="btn btn-link btn-sm p-0 text-secondary" @click="draft.in = []">{{ __('message.clear') }}</button>
                                </span>
                            </div>
                            <div v-for="opt in openItem.options" :key="opt" class="form-check mb-1">
                                <input :id="`${id}-opt-${opt}`" v-model="draft.in" type="checkbox" class="form-check-input" :value="opt" />
                                <label class="form-check-label" :for="`${id}-opt-${opt}`">{{ opt }}</label>
                            </div>
                        </template>

                        <!-- Text: containing -->
                        <template v-else-if="openItem.type === 'text' && draft.op === 'yes'">
                            <label class="form-label fw-bold small" :for="`${id}-contains`">{{ __('message.order_filter_feature_contains') }}</label>
                            <input :id="`${id}-contains`" v-model="draft.contains" type="text" class="form-control form-control-sm" />
                        </template>

                        <!-- Date: ending between two days (either may be left open), with quick ranges -->
                        <template v-else-if="openItem.type === 'date' && draft.op === 'between'">
                            <div class="row g-3">
                                <div class="col-6">
                                    <DatePicker name="feature_ends_from" classname="mb-0" :label="__('message.order_filter_ends_from')" :value="draft.from || null" :onChange="(val) => draft.from = val ?? ''" />
                                </div>
                                <div class="col-6">
                                    <DatePicker name="feature_ends_till" classname="mb-0" :label="__('message.order_filter_ends_till')" :value="draft.till || null" :onChange="(val) => draft.till = val ?? ''" />
                                </div>
                            </div>
                            <div class="d-flex gap-2 mt-2">
                                <button v-for="days in [30, 90]" :key="days" type="button" class="btn btn-sm btn-outline-secondary" @click="nextDays(days)">
                                    {{ __('message.order_filter_next_days', { days }) }}
                                </button>
                            </div>
                        </template>

                        <div v-if="error" class="text-danger small mt-2" role="alert">{{ error }}</div>
                    </div>

                    <div class="d-flex align-items-center gap-2 border-top bg-light px-3 py-2">
                        <button v-if="row(openItem)" type="button" class="btn btn-link btn-sm text-danger p-0" @click="remove(openItem)">{{ __('message.remove') }}</button>
                        <button type="button" class="btn btn-secondary btn-sm ms-auto" @click="back">{{ __('message.cancel') }}</button>
                        <button type="button" class="btn btn-primary btn-sm" @click="apply">{{ __('message.apply') }}</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed } from 'vue'
import DatePicker from '@/components/Reusable/FormField/DatePicker.vue'

// Picked rows: [{ code, has: 'yes' | 'no', min, max, in, contains, from, till }]
const model = defineModel({ type: Array, required: true })
const props = defineProps({
    // Every feature: { code, label, type, category }, in the admin's category order
    items: { type: Array, default: () => [] },
})

const id = 'order-feature-filter'
// The list and a feature's options share one height, so the panel never changes size.
const BODY_HEIGHT = '340px'
const HEAD_HEIGHT = '48px'
const toggleButton = ref(null)
// A date feature is "active" until it ends; the others are had or not.
const hasChoices = (item) => item.type === 'date'
    ? [{ id: 'yes', name: __('message.order_filter_feature_active') }, { id: 'no', name: __('message.order_filter_feature_ended') }]
    : [{ id: 'yes', name: __('message.order_filter_feature_yes') }, { id: 'no', name: __('message.order_filter_feature_no') }]
const blank = (code) => ({ code, has: 'yes', min: '', max: '', in: [], contains: '', from: '', till: '' })

const search = ref('')
const featureLabel = (code) => props.items.find(i => i.code === code)?.label ?? code
const row = (item) => model.value.find(r => r.code === item.code)
const categoryOf = (item) => item.category || __('message.features')
const picked = (item) => !!row(item)

// What the left side lists: Picked (once any), All, then each category.
const view = ref('all')
// The search narrows every category; counts then say how many match, and empty ones go.
const matching = computed(() => {
    const q = search.value.trim().toLowerCase()
    return q ? props.items.filter(i => `${i.label} ${i.code} ${i.category ?? ''}`.toLowerCase().includes(q)) : props.items
})
const categories = computed(() => {
    const names = [...new Set(matching.value.map(categoryOf))]
    const pickedNow = matching.value.filter(picked).length
    return [
        ...(pickedNow ? [{ key: 'picked', name: __('message.order_feature_picked'), count: pickedNow, picked: 0 }] : []),
        { key: 'all', name: __('message.all'), count: matching.value.length, picked: 0 },
        ...names.map(name => {
            const inIt = matching.value.filter(i => categoryOf(i) === name)
            return { key: `c:${name}`, name, count: inIt.length, picked: inIt.filter(picked).length }
        }),
    ]
})

// The features shown, under their category, list order kept.
const groups = computed(() => {
    const key = categories.value.some(c => c.key === view.value) ? view.value : 'all'
    const list = matching.value.filter(i => key === 'all' || (key === 'picked' ? picked(i) : `c:${categoryOf(i)}` === key))
    const byName = new Map()
    list.forEach(i => byName.set(categoryOf(i), [...(byName.get(categoryOf(i)) ?? []), i]))
    return [...byName].map(([name, items]) => ({ name, items }))
})

function toggle(item) {
    model.value = row(item)
        ? model.value.filter(r => r.code !== item.code)
        : [...model.value, blank(item.code)]
}

/** Have / Don't: picks the feature that way; clicking the lit one again unpicks it. */
function setHas(item, has) {
    const r = row(item)
    if (r?.has === has) return toggle(item)
    model.value = r
        ? model.value.map(x => (x.code === item.code ? { ...x, has } : x))
        : [...model.value, { ...blank(item.code), has }]
}

// e.g. "Agents: ≥ 10, No Email Ticketing, Updates: ends 2027-01-01 – 2027-03-31"
const summary = computed(() => model.value.map(r => {
    if (r.has === 'no') return __('message.order_filter_feature_none', { feature: featureLabel(r.code) })
    const how = matchText(r)
    return how ? `${featureLabel(r.code)}: ${how}` : featureLabel(r.code)
}).join(', '))

// The feature whose options are shown (instead of the list), and the draft being edited.
const open = ref(null)
const openItem = computed(() => (open.value && props.items.find(i => i.code === open.value)) || null)
const draft = ref(null)
const error = ref('')

// The ways a feature can match, by type.
const OPS = {
    number: ['yes', 'min', 'max', 'between', 'no'],
    date: ['active', 'ended', 'between'],
    other: ['yes', 'no'],
}
const OP_TEXT = {
    yes: 'message.order_filter_feature_yes', no: 'message.order_filter_feature_no',
    min: 'message.order_filter_feature_min', max: 'message.order_filter_feature_max', between: 'message.order_filter_feature_between',
    active: 'message.order_filter_feature_active', ended: 'message.order_filter_feature_ended',
}
const ops = computed(() => (OPS[openItem.value?.type] ?? OPS.other).map(op => ({
    id: op,
    name: __(openItem.value?.type === 'date' && op === 'between' ? 'message.order_filter_feature_ends_between' : OP_TEXT[op]),
})))

/** A picked row as the editor's choice ("min", "between", "ended"…). */
function opOf(r, type) {
    if (type === 'date') {
        if (r.has === 'no') return 'ended'
        return r.from || r.till ? 'between' : 'active'
    }
    if (r.has === 'no') return 'no'
    if (type !== 'number') return 'yes'
    if (r.min !== '' && r.max !== '') return 'between'
    if (r.min !== '') return 'min'
    return r.max === '' ? 'yes' : 'max'
}

/** Opens a feature's options on a copy of its row; the list stays as it is until Apply. */
function edit(item) {
    const r = row(item) ?? blank(item.code)
    draft.value = { ...r, in: [...(r.in ?? [])], op: opOf(r, item.type) }
    error.value = ''
    open.value = item.code
}

function back() {
    open.value = null
    draft.value = null
    error.value = ''
}

/** What is wrong with a number draft, or null. */
function numberProblem(d) {
    const num = v => v !== '' && v !== null && Number(v) >= 0
    if (['min', 'between'].includes(d.op) && !num(d.min)) return __('message.order_filter_feature_need_number')
    if (['max', 'between'].includes(d.op) && !num(d.max)) return __('message.order_filter_feature_need_number')
    if (d.op === 'between' && Number(d.min) > Number(d.max)) return __('message.order_filter_feature_min_over_max')
    return null
}

/** What is wrong with a draft's two days, or null; either may be left open. */
function daysProblem(d) {
    if (!d.from && !d.till) return __('message.order_filter_feature_need_date')
    if (d.from && d.till && d.from > d.till) return __('message.order_filter_feature_dates_order')
    return null
}

function draftProblem(d, type) {
    if (type === 'number') return numberProblem(d)
    return type === 'date' && d.op === 'between' ? daysProblem(d) : null
}

/** Checks the draft and saves it as the row: only the values its choice uses. */
function apply() {
    const d = draft.value
    const type = openItem.value.type
    const problem = draftProblem(d, type)
    if (problem !== null) {
        error.value = problem
        return
    }

    const saved = { ...blank(d.code), has: ['no', 'ended'].includes(d.op) ? 'no' : 'yes' }
    if (type === 'number' && ['min', 'between'].includes(d.op)) saved.min = String(d.min)
    if (type === 'number' && ['max', 'between'].includes(d.op)) saved.max = String(d.max)
    if (type === 'select' && d.op === 'yes') saved.in = [...d.in]
    if (type === 'text' && d.op === 'yes') saved.contains = d.contains.trim()
    if (type === 'date' && d.op === 'between') Object.assign(saved, { from: d.from, till: d.till })

    model.value = row(openItem.value)
        ? model.value.map(r => (r.code === d.code ? saved : r))
        : [...model.value, saved]
    back()
}

/** Quick range: ending between today and N days on. */
function nextDays(days) {
    const ymd = (t) => `${t.getFullYear()}-${String(t.getMonth() + 1).padStart(2, '0')}-${String(t.getDate()).padStart(2, '0')}`
    const now = new Date()
    draft.value.from = ymd(now)
    draft.value.till = ymd(new Date(now.getFullYear(), now.getMonth(), now.getDate() + days))
}

function remove(item) {
    back()
    model.value = model.value.filter(r => r.code !== item.code)
}

/** Done: closes the dropdown, as its own button does. */
function close() {
    back()
    toggleButton.value?.click()
}

/** A number row's bounds, or nothing when it has none. */
function numberText(r) {
    if (r.min !== '' && r.max !== '') return `${r.min} – ${r.max}`
    if (r.min !== '') return `≥ ${r.min}`
    return r.max === '' ? '' : `≤ ${r.max}`
}

/** Short text for a row, by type: "Don't have it", "6 – 20", "pro / basic", "“west”", "ends …"; nothing for plain "have it". */
function matchText(r) {
    const type = props.items.find(i => i.code === r.code)?.type
    if (r.has === 'no') return __(type === 'date' ? 'message.order_filter_feature_ended' : 'message.order_filter_feature_no')
    if (type === 'number') return numberText(r)
    if (type === 'select') return (r.in ?? []).join(' / ')
    if (type === 'text') return r.contains ? `“${r.contains}”` : ''
    if (type === 'date' && (r.from || r.till)) return `${__('message.order_filter_feature_ends_short')} ${r.from || '…'} – ${r.till || '…'}`
    return ''
}

/** The rule shown on a picked row: its match, or "Have it" / "Active" when plain. */
const rule = (r) => matchText(r) || hasChoices(props.items.find(i => i.code === r.code) ?? {})[0].name

defineExpose({ summary, groups, categories, view, toggle, setHas, edit, back, apply, remove, open, draft, error, nextDays, matchText, rule })
</script>
