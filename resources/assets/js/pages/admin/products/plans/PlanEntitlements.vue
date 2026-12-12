<template>
    <div>
        <div v-if="loading" class="card card-light"><div class="card-body text-center py-3"><loader /></div></div>
        <div v-else class="card card-light">
            <div class="card-header">
                <h4 class="card-title">
                    {{ __('message.features') }}
                    <ToolTip :message="`${__('message.plan_mode_help_included')} ${__('message.plan_mode_help_optional', { period: periodText })}`" size="small" />
                </h4>
                <div v-if="addable.length || otherPlans.length" class="card-tools">
                    <button v-if="otherPlans.length" type="button" class="btn btn-tool" v-tooltip="__('message.plan_copy_title')" :aria-label="__('message.plan_copy_title')"
                            @click="openCopy">
                        <i class="fas fa-copy" aria-hidden="true"></i>
                    </button>
                    <button v-if="addable.length" type="button" class="btn btn-tool" v-tooltip="__('message.plan_add_features')" :aria-label="__('message.plan_add_features')" @click="openPicker">
                        <i class="fas fa-plus" aria-hidden="true"></i>
                    </button>
                </div>
            </div>
            <div class="card-body">
                <!-- Toolbar as on every DataTable: bulk actions (once rows are ticked), then search -->
                <div v-if="rows.length" class="d-flex justify-content-end mb-3">
                    <div class="d-flex align-items-center gap-2">
                        <BulkActionIcons v-if="selectedRows.length" :actions="[
                            { key: 'included', icon: 'fas fa-check', label: __('message.plan_make_included'), onClick: bulkIncluded },
                            { key: 'addon', icon: 'fas fa-tag', label: __('message.plan_make_addon'), onClick: openBulkAddon },
                            { key: 'remove', icon: 'fas fa-trash', label: __('message.plan_feature_remove'), onClick: bulkRemove },
                        ]" />
                        <input v-model="searchInput" type="text" class="form-control globe-search" name="plan_feature_search" @keyup.enter="search = searchInput"
                               :placeholder="__('message.search_placeholder')" :aria-label="__('message.entitlement_search')"
                               autocomplete="off" spellcheck="false" />
                    </div>
                </div>

                <!-- Narrow by category -->
                <div v-if="categories.length > 1" class="d-flex flex-wrap gap-2 mb-3" role="group" :aria-label="__('message.entitlement_category')">
                    <action-button v-for="c in ['', ...categories]" :key="c" variant="light" class="btn-xs" :class="{ active: category === c }"
                                   :label="c || __('message.entitlement_all')" :aria-pressed="category === c" @click="category = c" />
                </div>

                <!-- Just removed: a way back (nothing is saved until the plan is) -->
                <div v-if="removed" class="alert alert-light border d-flex align-items-center flex-wrap gap-2 py-2" role="status" aria-live="polite">
                    <span>{{ removed.text }}</span>
                    <button type="button" class="btn btn-link btn-sm p-0" @click="undoRemove">{{ __('message.plan_undo') }}</button>
                </div>

                <p v-if="!rows.length" class="text-center text-muted py-4 mb-0">{{ __('message.plan_features_none_yet') }}</p>
                <v-client-table v-else ref="tableRef" :data="filtered" :columns="COLUMNS" :options="tableOptions" @pagination="p => (page = p)">
                    <template #select="{ row }">
                        <input type="checkbox" :name="`select_${row.id}`" :checked="selected.includes(row.id)"
                               :aria-label="__('message.plan_select_row', { name: row.label })" @change="toggleRow(row.id, $event.target.checked)" />
                    </template>
                    <template #label="{ row }">
                        <span class="text-break">
                            {{ row.label }}
                            <span v-if="!row.is_active" class="badge bg-secondary ms-1">{{ __('message.entitlement_archived') }}</span>
                            <small class="d-block text-muted" translate="no">{{ row.code }}</small>
                        </span>
                    </template>
                    <template #category="{ row }">{{ categoryOf(row) }}</template>
                    <template #mode="{ row }">
                        <span class="badge" :class="row.mode === 'optional' ? 'bg-info' : 'bg-success'">
                            {{ row.mode === 'optional' ? __('message.plan_mode_optional_short') : __('message.plan_mode_included') }}
                        </span>
                    </template>
                    <template #gives="{ row }">
                        <span :class="{ 'text-muted': row.mode === 'optional' }">{{ givesText(row) }}</span>
                    </template>
                    <template #price="{ row }">
                        <template v-if="priceText(row)">
                            <span class="tabular-nums">{{ priceText(row) }}</span>
                            <small class="d-block text-muted">{{ priceLabel(row) }}</small>
                        </template>
                        <span v-else class="text-muted">—</span>
                    </template>
                    <!-- Cells get a copy of the row: every action finds the real feature by id -->
                    <template #action="{ row }">
                        <span class="text-nowrap">
                            <action-button action="edit" :label="`${__('message.edit')} ${row.label}`" v-tooltip="__('message.edit')" @click="openEditor(row)" />
                            <action-button variant="light" class="table_btn ms-1" icon="fas fa-trash" :iconOnly="true"
                                           :label="`${__('message.plan_feature_remove')}: ${row.label}`" v-tooltip="__('message.plan_feature_remove')"
                                           @click="removeRows([row])" />
                        </span>
                    </template>
                </v-client-table>
            </div>
        </div>

        <!-- Copy another plan's features: this plan's list becomes the same (saved with the plan) -->
        <AppModal :showModal="copying" :onClose="() => (copying = false)" classname="modal-md">
            <template #title><h4>{{ __('message.plan_copy_title') }}</h4></template>
            <template #fields>
                <template v-if="copying">
                    <p class="text-muted small">{{ __('message.plan_copy_help') }}</p>
                    <DynamicSelect name="copy_from" :label="__('message.plan_copy_from')" :required="true" :elements="otherPlans"
                                   :value="otherPlans.find(p => p.id === copyFrom) ?? null" :onChange="(o) => (copyFrom = o?.id ?? null)" :error="copyError" />
                </template>
            </template>
            <template #controls>
                <action-button action="confirm" icon="fas fa-copy" :label="__('message.plan_copy')" :loading="copyBusy" @click="copyFeatures" />
            </template>
        </AppModal>

        <!-- Make the ticked rows add-ons, all at one price -->
        <AppModal :showModal="bulkAddon" :onClose="() => (bulkAddon = false)" classname="modal-md">
            <template #title><h4>{{ __('message.plan_bulk_addon_title', { count: selectedRows.length }) }}</h4></template>
            <template #fields>
                <template v-if="bulkAddon">
                    <p class="text-muted small">{{ __('message.plan_bulk_addon_help') }}</p>
                    <p v-if="!currencies.length" class="text-muted mb-0">{{ __('message.plan_no_currencies') }}</p>
                    <div v-else class="row g-2">
                        <div v-for="cur in currencies" :key="cur" class="col-sm-6">
                            <TextField :name="`bulk_${cur}`" :id="`bulk_${cur}`" type="number" inputmode="decimal" autocomplete="off" :label="cur" classname="mb-0"
                                       :value="String(bulkPrices[cur] ?? '')" :placeholder="__('message.entitlement_not_sold')"
                                       :onChange="(v) => (bulkPrices[cur] = v)" />
                        </div>
                    </div>
                    <div v-if="bulkError" class="text-danger small mt-2" role="alert">{{ bulkError }}</div>
                </template>
            </template>
            <template #controls>
                <action-button action="apply" @click="bulkMakeAddon" />
            </template>
        </AppModal>

        <PlanFeaturePicker v-if="picking" :addable="addable" :currencies="currencies" @add="addPicked" @close="picking = false" />

        <PlanFeatureEditor v-if="editing" :key="editorKey" :item="editing" :currencies="currencies" @apply="applyEditor" @close="editing = null" />
    </div>
</template>
<script setup>
import { ref, computed, watch, onMounted, h } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import http from '@/plugins/axios'
import { errorHandler } from '@/helpers/responseHandler.js'
import { validateForm } from '@/helpers/formUtils.js'
import { planBatchPriceSchema } from '@/validations/admin/planValidations'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import BulkActionIcons from '@/components/Reusable/BulkActionIcons.vue'
import ToolTip from '@/components/Reusable/Tooltip.vue'
import PlanFeaturePicker from './PlanFeaturePicker.vue'
import PlanFeatureEditor from './PlanFeatureEditor.vue'
import { isEmpty, categoryOf, endsText, canBeAddon } from './planFeatures'

/**
 * The plan's features, shown as a section of the plan form. The form's Save calls
 * save() after the plan itself is saved, so prices follow the plan's currencies.
 */
const props = defineProps({
    planId:     { type: [String, Number], required: true },
    currencies: { type: Array, default: () => [] }, // the plan's currency codes, live from the Pricing table
    period:     { type: String, default: '' },      // the plan's period name
})

const COMPONENT = 'plans-edit'

const loading      = ref(true)
const items        = ref([])
const liveLicenses = ref(0)
const editing      = ref(null) // the feature open in the editor (the editor works on a copy)
const editorKey    = ref(0)    // a fresh editor each time one is opened

const periodText = computed(() => props.period || __('message.entitlement_billing_period'))
// Only the features this plan uses are listed; the rest are picked from "Add feature".
const shown      = computed(() => items.value.filter(i => i.mode !== 'none'))
// Features not on the plan yet, which can be added.
const addable    = computed(() => items.value.filter(i => i.mode === 'none' && i.is_active))

// ── The table: the plan's features; search, category and pages as on the order page ──
const rows       = shown
const categories = computed(() => [...new Set(rows.value.map(categoryOf))])

// Search, category and page live in the URL (?fq=, ?fcat=, ?fpage=) so a reload keeps them.
const route       = useRoute()
const router      = useRouter()
const search      = ref(route?.query?.fq ?? '') // applied on Enter, like DataTable
const searchInput = ref(search.value)
const category    = ref(route?.query?.fcat ?? '')
const filtered    = computed(() => {
    const q = search.value.trim().toLowerCase()
    return rows.value.filter(r => (!category.value || categoryOf(r) === category.value)
        && (!q || r.label.toLowerCase().includes(q) || String(r.code ?? '').includes(q)))
})

// The table pages the filtered rows itself; `page` follows it (and starts from the URL).
const PER_PAGE = 10
const tableRef = ref(null)
const page     = ref(Math.max(1, Number(route?.query?.fpage) || 1))
const pageRows = computed(() => filtered.value.slice((page.value - 1) * PER_PAGE, page.value * PER_PAGE))
const COLUMNS  = ['select', 'label', 'category', 'mode', 'gives', 'price', 'action']
const tableOptions = {
    skin:          'table table-hover table-striped table-bordered align-middle',
    headings: {
        // A render function, not an #h__select slot: v-tables-3 prints a Vue 3 header slot as its source text
        select:   () => pageRows.value.length ? h('input', {
            type: 'checkbox', name: 'select_all_rows', checked: allSelected.value,
            'aria-label': __('message.select_all'), onChange: e => selectAll(e.target.checked),
        }) : '',
        label:    __('message.entitlement_name'),
        category: __('message.entitlement_category'),
        mode:     __('message.plan_mode'),
        gives:    __('message.plan_mode_value'),
        price:    __('message.price'),
        action:   __('message.action'),
    },
    sortable:      [],
    filterable:    false,
    perPage:       PER_PAGE,
    perPageValues: [],
    initialPage:   page.value,
    pagination:    { chunk: 10, edge: false },
    texts: {
        count: [
            __('message.datatable_info').replace('_START_', '{from}').replace('_END_', '{to}').replace('_TOTAL_', '{count}'),
            __('message.x_records', { count: '{count}' }),
            __('message.one_record'),
        ].join('|'),
        noResults: __('message.entitlement_no_match'),
    },
}
watch([search, category], () => tableRef.value?.setPage(1))
watch([search, category, page], ([q, cat, p]) => {
    router?.replace({ query: { ...route?.query, fq: q.trim() || undefined, fcat: cat || undefined, fpage: p > 1 ? p : undefined } })
})

// What the plan gives, in words: "On", "10", "Unlimited", "Ends with the subscription"…
function givesText(item) {
    if (item.mode === 'optional') return __('message.plan_gives_nothing')
    if (item.type === 'date') return endsText(item.value)
    if (item.type === 'boolean') return __('message.entitlement_on')
    if (item.type === 'number') return isEmpty(item.value) ? __('message.unlimited') : String(item.value)
    return String(item.value || item.default_value || '—')
}

// One line per thing the customer gets, for the plan summary.
const summary = computed(() => {
    const lines = []
    // The features as counts: listing each one made the sticky summary taller than the screen
    const included = shown.value.filter(i => i.mode === 'included').length
    const optional = shown.value.filter(i => i.mode === 'optional').length
    if (included || optional) {
        lines.push({
            label: __('message.features'),
            value: __('message.plan_summary_included', { count: included }),
            extra: optional ? __('message.plan_summary_optional', { count: optional }) : '',
        })
    }
    return lines
})

const pricedIn = prices => props.currencies.filter(c => !isEmpty(prices[c]))

function makeAddon(item, prices) {
    item.mode = 'optional'
    item.prices = { ...item.prices, ...Object.fromEntries(pricedIn(prices).map(c => [c, { unit_price: prices[c], renew_price: '', offer_percent: '' }])) }
}

function makeIncluded(item) {
    if (item.mode !== 'included' && item.type === 'boolean') {
        Object.values(item.prices ?? {}).forEach(p => Object.assign(p, { unit_price: '', renew_price: '', offer_percent: '' })) // nothing to buy
    }
    item.mode = 'included'
    item.value ??= startValue(item)
}

// ── Change ticked rows together ──
const selected     = ref([])
const selectedRows = computed(() => rows.value.filter(r => selected.value.includes(r.id)))
// As on every DataTable: "select all" means the rows on screen, and ticks on rows that leave the screen drop.
const allSelected  = computed(() => pageRows.value.length > 0 && pageRows.value.every(r => selected.value.includes(r.id)))
const selectAll    = on => {
    const ids = pageRows.value.map(r => r.id)
    selected.value = on ? [...new Set([...selected.value, ...ids])] : selected.value.filter(id => !ids.includes(id))
}
watch(pageRows, list => {
    const onScreen = new Set(list.map(r => r.id))
    if (selected.value.some(id => !onScreen.has(id))) selected.value = selected.value.filter(id => onScreen.has(id))
})
const toggleRow    = (id, on) => { selected.value = on ? [...new Set([...selected.value, id])] : selected.value.filter(x => x !== id) }
const itemOf       = row => items.value.find(i => i.id === row.id)

function bulkIncluded() {
    selectedRows.value.forEach(row => makeIncluded(itemOf(row)))
    selected.value = []
}

function bulkRemove() {
    removeRows(selectedRows.value)
    selected.value = []
}

// Removing is undoable until the next removal (and nothing is saved until the plan is).
const removed = ref(null)

function removeRows(list) {
    const before = list.map(row => itemOf(row)).map(item => ({ item, mode: item.mode, value: item.value, prices: JSON.parse(JSON.stringify(item.prices ?? {})) }))
    before.forEach(({ item }) => { item.mode = 'none' })
    removed.value = {
        before,
        text: before.length === 1 ? __('message.plan_removed_one', { name: before[0].item.label }) : __('message.plan_removed_many', { count: before.length }),
    }
}

function undoRemove() {
    removed.value?.before.forEach(({ item, mode, value, prices }) => Object.assign(item, { mode, value, prices }))
    removed.value = null
}

const bulkAddon  = ref(false)
const bulkPrices = ref({})
const bulkError  = ref('')

function openBulkAddon() {
    bulkPrices.value = {}
    bulkError.value = ''
    bulkAddon.value = true
}

async function bulkMakeAddon() {
    const ok = await validateForm(planBatchPriceSchema, { prices: bulkPrices.value, currencies: props.currencies, required: true },
        errs => { bulkError.value = errs.prices ?? '' })
    if (!ok) return
    selectedRows.value.map(itemOf).filter(canBeAddon).forEach(item => makeAddon(item, bulkPrices.value))
    bulkAddon.value = false
    selected.value = []
}

// ── Copy another plan's features ──
const otherPlans = ref([])
const copying    = ref(false)
const copyFrom   = ref(null)
const copyBusy   = ref(false)
const copyError  = ref('')

function openCopy() {
    copyFrom.value = null
    copyError.value = ''
    copying.value = true
}

async function copyFeatures() {
    if (!copyFrom.value) {
        copyError.value = __('message.plan_copy_pick')
        return
    }
    copyBusy.value = true
    try {
        const res = await http.get(`/plan/${copyFrom.value}/entitlements`)
        const source = new Map((res.data?.data?.entitlements ?? []).map(i => [i.id, i]))
        for (const item of items.value) {
            const from = source.get(item.id)
            if (!from || from.mode === 'none') {
                item.mode = 'none'
                continue
            }
            Object.assign(item, {
                mode:   from.mode,
                value:  from.value && typeof from.value === 'object' ? { ...from.value } : from.value,
                prices: JSON.parse(JSON.stringify(from.prices ?? {})),
            })
        }
        selected.value = []
        copying.value = false
    } catch (e) {
        copyError.value = e?.response?.data?.message ?? __('message.something_went_wrong')
    } finally {
        copyBusy.value = false
    }
}

// What a newly included feature starts with: on, its default, or (agents) one agent.
function startValue(item) {
    // Agents start at one: empty would be unlimited, 0000 on every license.
    return item.type === 'boolean' || item.code === 'agents' ? '1' : item.type === 'date' ? { ends: 'subscription' } : (item.default_value ?? '')
}

// ── Add features: the picker emits the ticked ones, as included or as add-ons with one price ──
const picking = ref(false)
const openPicker = () => { picking.value = true }

function addPicked({ ids, optional, prices }) {
    for (const id of ids) {
        const item = items.value.find(i => i.id === id)
        // The rest (agents, choices, text, dates) can't be add-ons: they're included.
        if (optional && canBeAddon(item)) makeAddon(item, prices)
        else makeIncluded(item)
    }
    picking.value = false
}

// Adds the feature as included, then opens it so its value and price can be set.
function addFeature(id) {
    const item = id && items.value.find(i => String(i.id) === String(id))
    if (!item) return
    item.mode = 'included'
    item.value ??= startValue(item)
    openEditor(item)
}

// What the price column means for this row, or null when there is nothing to price.
function priceLabel(item) {
    if (item.mode === 'optional') return item.type === 'number' ? __('message.plan_price_per_unit') : __('message.price')
    // Unlimited: nothing more to buy
    if (item.mode === 'included' && item.type === 'number') return isEmpty(item.value) ? null : __('message.plan_price_extra_unit')
    return null
}

function priceText(item) {
    if (!priceLabel(item)) return ''
    const set = Object.entries(item.prices ?? {}).filter(([cur, p]) => props.currencies.includes(cur) && !isEmpty(p.unit_price))
    return set.map(([cur, p]) => `${cur} ${p.unit_price}`).join(', ')
}

function openEditor(row) {
    editing.value = itemOf(row)
    editorKey.value++
}

// The editor's Apply: its copy written back to the feature.
function applyEditor({ mode, value, prices }) {
    const item = itemOf(editing.value)
    Object.assign(item, { mode, value, prices: { ...item.prices, ...prices } })
    editing.value = null
}

// What would be saved, to tell whether anything changed since load or the last save. Price rows
// with nothing in them count as absent and null as '', so an editor applied untouched (which
// adds a row per currency) doesn't mark the plan unsaved. A computed only reruns when read
// after a change.
const PRICE_KEYS = ['unit_price', 'renew_price', 'offer_percent']
const pricesKey  = prices => Object.entries(prices ?? {})
    .map(([cur, p]) => [cur, ...PRICE_KEYS.map(k => (isEmpty(p?.[k]) ? '' : String(p[k])))])
    .filter(([, ...v]) => v.some(x => x !== ''))
    .sort(([a], [b]) => a.localeCompare(b))
const snapshot = () => JSON.stringify(items.value.map(i => [i.id, i.mode, i.value ?? null, pricesKey(i.prices)]))
const baseline = ref('')
const dirty    = computed(() => !loading.value && baseline.value !== '' && snapshot() !== baseline.value)

async function load() {
    try {
        const res = await http.get(`/plan/${props.planId}/entitlements`)
        liveLicenses.value = res.data?.data?.live_licenses ?? 0
        otherPlans.value = res.data?.data?.other_plans ?? []
        items.value = (res.data?.data?.entitlements ?? []).map(i => ({
            ...i,
            // Show what the plan actually includes, not a placeholder (an empty number is unlimited).
            value: i.mode === 'included' && !['date', 'number'].includes(i.type) && isEmpty(i.value) ? (i.default_value ?? '') : i.value,
        }))
        baseline.value = snapshot()
        removed.value = null
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        loading.value = false
    }
}

/** Saves the plan's features. Throws on failure, so the form shows the error. */
async function save() {
    const entitlements = items.value.map(i => ({
        id:        i.id,
        mode:      i.mode,
        value:     i.type === 'boolean' && i.mode === 'included' ? '1'
            : i.type === 'date' ? (i.mode === 'included' ? i.value : null)
            : (isEmpty(i.value) ? null : String(i.value)),
        prices:    Object.fromEntries(Object.entries(i.prices ?? {}).filter(([cur]) => props.currencies.includes(cur))),
    }))
    const res = await http.post(`/plan/${props.planId}/entitlements`, { entitlements })
    await load()
    return res
}

onMounted(load)

defineExpose({ save, dirty, liveLicenses, summary, rows, pageRows, categories, category, search, searchInput, page, editing, openEditor, addFeature, givesText, priceText })
</script>

<style scoped>
/* Digits line up in the price column */
.tabular-nums { font-variant-numeric: tabular-nums; }
/* A long editor scrolls inside the popup instead of running off the screen */
:deep(.plan-feature-body) { max-height: 70vh; overflow-y: auto; overscroll-behavior: contain; }
</style>
