<template>
    <div>
        <!-- Search at the start, "Give a feature" at the end -->
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
            <!-- The same search box as every table -->
            <input v-model="search" type="search" class="form-control globe-search" name="feature_search"
                   :placeholder="__('message.entitlement_search')" :aria-label="__('message.entitlement_search')"
                   autocomplete="off" spellcheck="false" />
            <action-button v-if="available.length" action="add" :label="__('message.entitlement_give')" @click="startGive" />
        </div>

        <!-- Grouped as on the plan's pricing page: usage limits, then each category in the admin's order, dates last -->
        <div v-if="groups.length" class="table-responsive">
            <table class="table table-bordered table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col">{{ __('message.pricing_feature') }}</th>
                        <th scope="col">{{ __('message.entitlement_final') }}</th>
                        <th scope="col">{{ __('message.entitlement_from') }}</th>
                        <th scope="col" class="text-nowrap" style="width: 1%">{{ __('message.action') }}</th>
                    </tr>
                </thead>
                <tbody v-for="g in groups" :key="g.name">
                    <tr class="table-light"><th colspan="4" scope="colgroup" class="text-uppercase small text-muted">{{ g.name }}</th></tr>
                    <tr v-for="row in g.rows" :key="row.isDate ? `date-${row.code}` : row.id">
                        <td>
                            <span class="fw-bold" :title="row.code">{{ row.label }}</span>
                            <span v-if="row.is_active === false" class="badge text-bg-secondary ms-1">{{ __('message.entitlement_archived') }}</span>
                        </td>
                        <!-- A date: when the right ends -->
                        <td v-if="row.isDate">
                            {{ row.ends_at ? formatDate(row.ends_at) : __('message.order_date_never') }}
                            <span v-if="row.hint" class="badge ms-1" :class="{ good: 'bg-success', warn: 'bg-warning text-dark', bad: 'bg-danger' }[row.tone]">{{ row.hint }}</span>
                        </td>
                        <td v-else :class="{ 'text-muted': row.value === false }">{{ show(row, row.value) }}</td>
                        <td>
                            <span v-if="row.isDate" class="badge text-bg-light border">{{ __('message.entitlement_source_plan') }}</span>
                            <span v-for="part in (row.isDate ? [] : sources(row))" :key="part.text" class="badge me-1" :class="part.class">{{ part.text }}</span>
                        </td>
                        <td class="text-nowrap">
                            <action-button v-if="row.isDate" action="edit" :label="`${__('message.order_change_date')}: ${row.label}`" v-tooltip="__('message.order_change_date')"
                                           @click="emit('edit-date', dates.find(d => d.code === row.code))" />
                            <template v-else>
                                <action-button action="edit" :label="`${__('message.edit')} ${row.label}`" v-tooltip="__('message.edit')" @click="openEditor(row)" />
                                <action-button v-if="row.overridden" variant="light" class="table_btn" icon="fas fa-rotate-left" :iconOnly="true"
                                               :label="`${__('message.entitlement_reset')} ${row.label}`" v-tooltip="__('message.entitlement_reset')" @click="resetting = row" />
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p v-else class="text-muted text-center py-3 mb-0">
            {{ items.length || dates.length ? __('message.entitlement_no_match') : __('message.entitlement_none_for_order') }}
        </p>

        <!-- Override editor (also for "Give a feature") -->
        <AppModal :showModal="!!editing" :onClose="closeEditor" classname="modal-md">
            <template #title><h4>{{ editing?.giving ? __('message.entitlement_give') : editing?.label }}</h4></template>
            <template #alert><AppAlert :componentName="EDITOR" /></template>
            <template #fields>
                <template v-if="editing">
                    <!-- Giving: which feature first -->
                    <DynamicSelect v-if="editing.giving" name="give" :label="__('message.pricing_feature')" :required="true"
                                   :elements="availableOptions" :value="availableOptions.find(o => o.id === String(editing.id)) ?? null"
                                   :onChange="o => give(o?.id)" />
                    <p v-if="editing.id != null" class="text-muted">{{ __('message.entitlement_plan_value_is', { value: showPlan(editing) }) }}</p>
                    <template v-if="editing.id != null">
                    <DynamicSelect v-if="editing.type === 'boolean' || editing.type === 'select'" name="value"
                                   :label="__('message.entitlement_override')" :required="true" :elements="choices(editing)"
                                   :value="choices(editing).find(o => o.id === editing.value) ?? null" :clearable="false"
                                   :onChange="(o) => set(o?.id ?? '', 'value')" />
                    <!-- A number is Limited (its limit beside it) or Unlimited, chosen -->
                    <div v-else-if="editing.type === 'number'" class="row">
                        <RadioButton name="value_kind" :label="__('message.entitlement_override')" :value="editing.unlimited ? 'unlimited' : 'limited'"
                                     :options="LIMIT_KINDS" :onChange="(k) => setLimit(editing.value, k === 'unlimited')" classname="col-md-6 mb-3" />
                        <TextField v-if="!editing.unlimited" name="value" type="number" :label="__('message.entitlement_limit')" :required="true"
                                   :value="String(editing.value ?? '')" :error="errors.value" :onChange="set" classname="col-md-6" />
                    </div>
                    <TextField v-else name="value" :label="__('message.entitlement_override')" :required="true"
                               :value="String(editing.value ?? '')" :onChange="set" />
                    <DatePicker name="until" :label="__('message.entitlement_until')" :value="editing.until"
                                :disabledDate="d => d < today" :onChange="set" />
                    <small class="text-muted">{{ __('message.entitlement_until_help') }}</small>
                    </template>
                </template>
            </template>
            <template #controls>
                <action-button action="save" :loading="saving" :disabled="editing?.id == null" @click="save" />
            </template>
        </AppModal>

        <DeleteModal
            v-if="resetting"
            :showModal="true"
            :onClose="() => (resetting = null)"
            :deleteUrl="`/order/${orderId}/entitlements/${resetting.id}`"
            :componentName="COMPONENT"
            :title="__('message.entitlement_reset_title', { name: resetting.label })"
            :message="__('message.entitlement_reset_body', { value: showPlan(resetting) })"
            :btnLabel="__('message.entitlement_reset')"
            btnVariant="primary"
            btnIcon="fa-rotate-left"
            @deleted="emit('changed')"
        />
    </div>
</template>

<script setup>
import { ref, computed } from 'vue'
import { useForm } from 'vee-validate'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { validateForm } from '@/helpers/formUtils.js'
import { entitlementOverrideSchema } from '@/validations/admin/orderValidations'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import DatePicker from '@/components/Reusable/FormField/DatePicker.vue'
import RadioButton from '@/components/Reusable/FormField/RadioButton.vue'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'
import { useDateTime } from '@/core/composables/useDateTime'

// The order page loads the rights once (GET /order/{id}/entitlements) and passes them in.
const props = defineProps({
    orderId:   { type: [String, Number], required: true },
    items:     { type: Array, default: () => [] },
    available: { type: Array, default: () => [] },
    // End dates other than the license's own, with the page's hint/tone ({ code, label, ends_at, hint, tone })
    dates:     { type: Array, default: () => [] },
    // Category names in the admin's order (Features page)
    categories: { type: Array, default: () => [] },
})
const emit = defineEmits(['changed', 'edit-date'])
const { formatDate } = useDateTime()
const { errors, setErrors } = useForm()

const COMPONENT = 'orders-show'
const EDITOR    = 'order-entitlement-editor'

const today     = new Date(new Date().setHours(0, 0, 0, 0))
const saving    = ref(false)
const editing   = ref(null)
const resetting = ref(null)

// A number with no value is unlimited.
function show(item, value) {
    if (item.type === 'boolean') return value ? __('message.entitlement_on') : __('message.entitlement_off')
    if (item.type === 'number' && value === null) return __('message.unlimited')
    return value === null || value === '' ? '—' : String(value)
}

// What the plan gives; a feature the plan doesn't have gives nothing.
const showPlan = item => (item.in_plan ? show(item, item.plan_value) : '—')

/** Where the value comes from: the plan, bought units, an admin override (maybe until a date), or the license code. */
function sources(row) {
    if (row.from_code) return [{ text: __('message.entitlement_source_code'), class: 'text-bg-light border' }]
    const parts = []
    if (row.overridden) {
        parts.push({
            text: row.until ? __('message.entitlement_source_override_until', { date: formatDate(row.until) }) : __('message.entitlement_source_override'),
            class: 'text-bg-warning',
        })
    }
    if (row.extra) {
        parts.push({ text: row.type === 'number' ? __('message.entitlement_source_bought_units', { count: row.extra }) : __('message.entitlement_source_bought'), class: 'text-bg-info' })
    }
    if (row.in_plan && row.plan_value !== false && !row.overridden) {
        parts.push({ text: __('message.entitlement_source_plan'), class: 'text-bg-light border' })
    }
    return parts
}

function choices(item) {
    return item.type === 'boolean'
        ? [{ id: '1', name: __('message.entitlement_on') }, { id: '0', name: __('message.entitlement_off') }]
        : (item.options ?? []).map(o => ({ id: o, name: o }))
}

// Groups, as on the plan's pricing page: usage limits (numbers) first, then each category in the
// admin's order, then the dates. The search matches name or code.
const search  = ref('')
const matches = row => {
    const q = search.value.trim().toLowerCase()
    return !q || row.label.toLowerCase().includes(q) || row.code.includes(q)
}
const groups = computed(() => {
    const byName = new Map()
    const put = (name, row) => byName.set(name, [...(byName.get(name) ?? []), row])
    const rank = name => { const i = props.categories.indexOf(name); return i < 0 ? props.categories.length : i }
    const items = props.items.filter(matches)
    items.filter(r => r.type === 'number').forEach(r => put(__('message.pricing_group_limits'), r))
    items.filter(r => r.type !== 'number')
        .sort((a, b) => rank(a.category) - rank(b.category))
        .forEach(r => put(r.category || __('message.order_features'), r))
    props.dates.filter(matches).forEach(d => put(__('message.pricing_group_dates'), { ...d, isDate: true }))
    return [...byName].map(([name, rows]) => ({ name, rows }))
})

const availableOptions = computed(() => props.available.map(i => ({
    id: String(i.id),
    name: i.category ? `${i.label} (${i.category})` : i.label,
})))

// What the editor starts with: the override, else the plan's value (on/off as '1' or '0')
function currentValue(row) {
    if (row.overridden) return row.override
    if (row.type === 'boolean') return row.plan_value ? '1' : '0'
    return row.plan_value
}

function openEditor(row) {
    setErrors({ value: undefined })
    const current = currentValue(row)
    const unlimited = row.type === 'number' && (row.overridden || row.in_plan) && current === null
    editing.value = { ...row, value: current === null ? '' : String(current), unlimited, until: row.until }
}

// "Give a feature": the same editor, with the feature to pick first; it starts switched on / empty.
function startGive() {
    setErrors({ value: undefined })
    editing.value = { giving: true, id: null }
}

function give(id) {
    const item = props.available.find(i => String(i.id) === String(id))
    editing.value = item
        ? { ...item, giving: true, plan_value: null, in_plan: false, value: item.type === 'boolean' ? '1' : '', unlimited: false, until: null }
        : { giving: true, id: null }
}

function closeEditor() {
    if (!saving.value) editing.value = null
}

function set(value, name) {
    editing.value[name] = value
}

// A number is Limited (with its limit beside it) or Unlimited, saved as an empty value.
const LIMIT_KINDS = [{ value: 'limited', name: __('message.limited') }, { value: 'unlimited', name: __('message.unlimited') }]

function setLimit(value, unlimited) {
    editing.value.unlimited = unlimited
    editing.value.value = unlimited ? '' : value
}

async function save() {
    const e = editing.value
    if (!await validateForm(entitlementOverrideSchema, e, setErrors)) return
    saving.value = true
    try {
        const res = await http.put(`/order/${props.orderId}/entitlements/${e.id}`, {
            ...(e.unlimited ? { unlimited: true } : { value: e.value }),
            until: e.until || null,
        })
        successHandler(res, COMPONENT)
        editing.value = null
        emit('changed')
    } catch (e) {
        errorHandler(e, EDITOR)
    } finally {
        saving.value = false
    }
}

defineExpose({ groups, availableOptions, startGive, give, editing, search, sources, save, openEditor, resetting })
</script>
