<template>
    <div>
        <AppAlert componentName="orders-index" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ __('message.orders') }}</h4>
                <div class="card-tools">
                    <button
                        class="btn btn-tool"
                        v-tooltip="__('message.filter')"
                        @click="showFilter = !showFilter"
                    >
                        <i class="fas fa-filter"></i>
                    </button>
                    <button
                        class="btn btn-tool"
                        v-tooltip="__('message.export')"
                        @click="exportOrders"
                        :disabled="exporting"
                    >
                        <spinner-loader v-if="exporting" :size="18" />
                        <i v-else class="fas fa-paper-plane"></i>
                    </button>
                </div>
            </div>

            <div class="card-body">
                <OrderFilter
                    :show="showFilter"
                    :baseUrl="baseUrl"
                    :initialValues="activeFilters"
                    @apply="onFilterApply"
                    @reset="onFilterReset"
                    @close="showFilter = false"
                />
                <DataTable
                    ref="dtRef"
                    :url="apiUrl"
                    :dataColumns="columns"
                    :option="tableOptions"
                >
                    <template #table-tools>
                        <ColumnSelector
                            :entityType="'orders'"
                            :labels="columnLabels"
                            componentName="orders-index"
                            @change="onColumnsChange"
                        />
                    </template>
                    <template #bulk-actions>
                        <BulkActionIcons v-if="selectedOrders.length > 0" :actions="[{ icon: 'fas fa-trash', label: __('message.Delete'), onClick: confirmBulkDelete }]" />
                    </template>
                </DataTable>
            </div>
        </div>
    </div>

    <OrderFeaturesModal v-if="featuresOrder" :order="featuresOrder" @close="featuresOrder = null" />

    <DeleteModal
        v-if="pendingBulkDelete"
        :showModal="true"
        :onClose="() => pendingBulkDelete = null"
        :deleteUrl="`${baseUrl}/orders`"
        :deleteData="pendingBulkDelete"
        :title="__('message.Delete')"
        :message="__('message.order_delete_selected', { count: pendingBulkDelete.order_ids.length })"
        componentName="orders-index"
        @deleted="() => { pendingBulkDelete = null; selectedOrders = []; dtRef?.refresh() }"
    />
</template>

<script setup>
import { h, ref, reactive, computed, watch, withDirectives, resolveDirective } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import http from '@/plugins/axios'
import { errorHandler, successHandler } from '@/helpers/responseHandler.js'

import { useDateTime } from '@/core/composables/useDateTime'
import OrderTableActions from './components/OrderTableActions.vue'
import OrderFilter from './components/OrderFilter.vue'
import OrderFeaturesModal from './components/OrderFeaturesModal.vue'
import { dateHint } from './dateHint.js'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'
import ColumnSelector from '@/components/Reusable/ColumnSelector.vue'
import BulkActionIcons from '@/components/Reusable/BulkActionIcons.vue'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import { useTableSelection } from '@/core/composables/useTableSelection'
import { makeRequestAdapter } from '@/helpers/tableUtils'

const { formatDate } = useDateTime()

const vTooltipDirective = resolveDirective('tooltip')

const baseUrl = useBaseUrl()
const apiUrl = `/orders`
const route = useRoute()

const dtRef = ref(null)
const { selected: selectedOrders, allSelected, toggleRow, toggleAll } = useTableSelection(dtRef)
const showFilter = ref(false)

const allowedOrderFilters = [
    'order_no', 'product_id', 'plan_id', 'kind', 'from', 'till', 'country',
    'state', 'ends_from', 'ends_till', 'trial', 'cancelling',
    'auto_renewal', 'auto_renewal_gateway', 'act_ins', 'version', 'license_mode', 'domain',
]

function parseOrderQuery(query) {
    const params = {}
    allowedOrderFilters.forEach(k => { if (query[k]) params[k] = query[k] })
    return params
}

const activeFilters = ref(parseOrderQuery(route.query))
const exporting = ref(false)

// The order whose features are shown in the pop-up.
const featuresOrder = ref(null)

// One part of a feature's match (min, in, …); a list is sent as one parameter per value
function appendMatchPart(params, name, value) {
    const key = Array.isArray(value) ? `${name}[]` : name
    ;[value].flat().forEach(one => params.append(key, one))
}

async function exportOrders() {
    exporting.value = true
    try {
        const params = new URLSearchParams()
        Object.entries(activeFilters.value).forEach(([k, v]) => {
            if (v === '' || v === null) return
            if (typeof v !== 'object') return params.append(k, v)
            // feature_filter: { code: 'yes' | 'no' | { min, max, in: [], contains, from, till } }
            Object.entries(v).forEach(([code, match]) => {
                if (typeof match !== 'object') return params.append(`${k}[${code}]`, match)
                Object.entries(match).forEach(([part, x]) => appendMatchPart(params, `${k}[${code}][${part}]`, x))
            })
        })
        selectedReportColumns.value.forEach(col => params.append('selected_columns[]', col))

        const res = await http.get(`/export-orders?${params.toString()}`)
        successHandler(res, 'orders-index')
    } catch (e) {
        errorHandler(e, 'orders-index')
    } finally {
        exporting.value = false
    }
}

// Skip the change caused by navigating away (the route updates before this page unmounts).
const ownPath = route.path
watch(() => route.query, (newQuery) => {
    if (route.path !== ownPath) return
    activeFilters.value = parseOrderQuery(newQuery)
    dtRef.value?.refresh()
}, { deep: true })
const pendingBulkDelete = ref(null)

function setFilters(params) {
    activeFilters.value = params
    dtRef.value?.refresh()
}

function onFilterApply(params) {
    showFilter.value = false
    setFilters(params)
}

function onFilterReset() {
    setFilters({})
}

function confirmBulkDelete() {
    if (!selectedOrders.value.length) return
    pendingBulkDelete.value = { order_ids: [...selectedOrders.value] }
}

// report_columns keys (type 'orders') ↔ this table's internal column names.
const REPORT_TO_COL = {
    checkbox:       'select',
    number:         'number',
    client:         'client',
    email:          'email',
    mobile:         'mobile',
    country:        'country',
    product_name:   'product_name',
    plan_name:      'plan',
    group_name:     'group',
    kind:           'kind',
    state:          'state',
    update_ends_at: 'update_ends_at',
    renewal:        'renewal',
    installs:       'installs',
    features:       'features',
    next_charge:    'next_charge',
    gateway:        'gateway',
    version:        'version',
    license_mode:   'license_mode',
    order_date:     'order_date',
    action:         'action',
}

const HEADINGS = {
    client:         'message.order_col_customer',
    email:          'message.email',
    mobile:         'message.mobile',
    country:        'message.country',
    number:         'message.order_no',
    product_name:   'message.product',
    plan:           'message.plan',
    group:          'message.group',
    kind:           'message.order_col_kind',
    state:          'message.order_col_state',
    update_ends_at: 'message.order_ends',
    renewal:        'message.order_col_renewal',
    installs:       'message.order_col_installs',
    features:       'message.order_col_features',
    next_charge:    'message.order_col_next_charge',
    gateway:        'message.order_col_gateway',
    version:        'message.version',
    license_mode:   'message.order_col_license_mode',
    order_date:     'message.order_col_ordered',
    action:         'message.actions',
}

// Labels shown in the ColumnSelector dropdown (keyed by report_columns key).
const columnLabels = Object.fromEntries(Object.entries(REPORT_TO_COL)
    .filter(([, col]) => HEADINGS[col] && col !== 'action')
    .map(([key, col]) => [key, __(HEADINGS[col])]))

const DEFAULT_COLUMNS = ['select', 'number', 'client', 'product_name', 'kind', 'state', 'update_ends_at', 'renewal', 'installs', 'features', 'action']
const columns = ref([...DEFAULT_COLUMNS])

// Report_columns keys currently selected in the ColumnSelector — this is what
// gets sent to the export endpoint so the export matches what's on screen.
const selectedReportColumns = ref([])

function onColumnsChange(reportKeys) {
    selectedReportColumns.value = reportKeys.filter(k => k !== 'checkbox' && k !== 'action')
    const mapped = reportKeys.map(k => REPORT_TO_COL[k]).filter(Boolean)
    columns.value = mapped.length ? mapped : [...DEFAULT_COLUMNS]
}

const STATE_BADGE = {
    active: 'bg-success', past_due: 'bg-warning text-dark', suspended: 'bg-danger',
    cancelled: 'bg-secondary', expired: 'bg-secondary', terminated: 'bg-danger',
}
const stateText = state => __(['past_due', 'suspended', 'cancelled'].includes(state) ? `message.billing_status_${state}` : `message.order_state_${state}`)
const KIND_ICON = { self_hosted: 'fas fa-server', cloud: 'fas fa-cloud', service: 'fas fa-handshake' }
const RENEWAL_HINT = { paused: 'message.order_renewal_paused_hint', manual: 'message.order_renewal_manual_hint' }
const tip = (vnode, text) => text ? withDirectives(vnode, [[vTooltipDirective, text]]) : vnode
const link = (to, text) => h(RouterLink, { to }, () => text)

const tableOptions = reactive({
    headings: computed(() => ({
        select: () => h('input', { type: 'checkbox', checked: allSelected.value, onChange: toggleAll }),
        ...Object.fromEntries(Object.entries(HEADINGS).map(([col, key]) => [col, __(key)])),
    })),

    columnsClasses: {
        select: 'dt-select',
        client: 'dt-name',
        email: 'dt-email',
        mobile: 'dt-mobile',
        country: 'dt-country',
        number: 'dt-number',
        product_name: 'dt-name',
        group: 'dt-name',
        plan: 'dt-name',
        kind: 'dt-status',
        state: 'dt-status',
        renewal: 'dt-status',
        installs: 'dt-code',
        features: 'dt-text',
        version: 'dt-code',
        order_date: 'dt-date',
        update_ends_at: 'dt-date',
        next_charge: 'dt-date',
        action: 'dt-action',
    },

    templates: computed(() => ({
        select:       (f, row) => h('input', { type: 'checkbox', checked: selectedOrders.value.includes(row.id), onChange: () => toggleRow(row.id) }),
        // Name, and the email under it to tell customers apart.
        client:       (f, row) => {
            if (!row.user) return '—'
            const fullName = `${row.user.first_name ?? ''} ${row.user.last_name ?? ''}`.trim() || row.user.email
            // A deleted customer's page can't load ("user not found"), so show the name without a link.
            const name = row.user.deleted_at || !row.user.id ? fullName : link('/users/' + row.user.id, fullName)
            return name
        },
        email:        (f, row) => {
            if (row.user?.email && row.user?.deleted_at) return row.user.email
            if (row.user?.email && row.user?.id) return link('/users/' + row.user.id, row.user.email)
            return '—'
        },
        mobile: (f, row) => {
            if (!row.user?.mobile?.trim()) return '—'
            const code = row.user.mobile_code?.trim()
            return code ? `+${code} ${row.user.mobile.trim()}` : row.user.mobile.trim()
        },
        country:      (f, row) => row.user?.country || '—',
        number:       (f, row) => row.number && row.id ? link('/orders/' + row.id, row.number) : '—',
        product_name: (f, row) => row.product_name && row.product_id ? link('/products/' + row.product_id + '/edit', row.product_name) : (row.product_name || '—'),
        group:        (f, row) => row.group && row.group_id ? link('/products/groups/' + row.group_id + '/edit', row.group) : (row.group || '—'),
        plan:         (f, row) => row.plan && row.plan_id ? link('/products/plans/' + row.plan_id + '/edit', row.plan) : (row.plan || '—'),
        kind:         (f, row) => h('span', { class: 'text-nowrap' }, [h('i', { class: `${KIND_ICON[row.kind]} text-muted me-1`, 'aria-hidden': 'true' }), __(`message.order_type_${row.kind}`)]),
        state:        (f, row) => h('div', { class: 'd-flex flex-wrap gap-1 align-items-center' }, [
            h('span', { class: `badge ${STATE_BADGE[row.state] ?? 'bg-secondary'}` }, stateText(row.state)),
            row.is_trial ? h('span', { class: 'badge bg-info text-dark' }, __('message.order_trial')) : null,
            row.cancel_at ? h('div', { class: 'small text-warning-emphasis w-100' }, __('message.order_cancels_on', { date: formatDate(row.cancel_at) })) : null,
        ]),
        // The day the term ends, and how far off it is.
        update_ends_at: (f, row) => {
            if (!row.update_ends_at) return '—'
            const hint = dateHint({ ends_at: String(row.update_ends_at).slice(0, 10) })
            return h('div', [formatDate(row.update_ends_at), hint ? h('div', { class: `small ${hint.class}` }, hint.text) : null])
        },
        renewal:      (f, row) => {
            if (!row.renewal) return '—'
            const hint = RENEWAL_HINT[row.renewal]
            return tip(h('span', { class: row.renewal === 'paused' ? 'text-warning-emphasis' : '' }, __(`message.order_renewal_${row.renewal}`)), hint ? __(hint) : '')
        },
        // Self-hosted: installs used of the limit. Cloud: its address. Service: nothing to install.
        installs:     (f, row) => {
            if (row.installs) {
                const { used, limit } = row.installs
                if (!limit) return __('message.order_installs_no_limit', { used })
                return h('span', { class: used >= limit ? 'text-danger fw-semibold' : '' }, `${used} / ${limit}`)
            }
            return row.domain || '—'
        },
        next_charge:  (f, row) => row.next_charge ? formatDate(row.next_charge) : '—',
        gateway:      (f, row) => row.gateway ? row.gateway.charAt(0).toUpperCase() + row.gateway.slice(1) : '—',
        license_mode: (f, row) => row.license_mode ? __(`message.order_license_mode_${row.license_mode}`) : '—',
        version: (f, row) => {
            if (!row.versions?.length) return '—'
            return h('div', { class: 'd-flex flex-wrap gap-1' },
                row.versions.map(({ version, active }) =>
                    tip(h('span', { class: `badge ${active ? 'bg-success' : 'bg-danger'}`, style: 'cursor:default' }, version), active ? 'Active' : 'Inactive')
                )
            )
        },
        order_date:   (f, row) => row.order_date ? formatDate(row.order_date) : '—',
        // The first few features as chips; "+N more" opens all of them.
        features: (f, row) => {
            if (!row.features?.count) return '—'
            const more = row.features.count - row.features.top.length
            return h('div', { class: 'd-flex flex-wrap align-items-center gap-1' }, [
                // The name in bold, its value (if any) in normal text: "Agents 10", "Live Chat"
                ...row.features.top.map(({ label, value }) => h('span', {
                    class: 'badge bg-light text-dark border fw-normal text-truncate',
                    style: 'max-width: 100%',
                    title: value ? `${label}: ${value}` : label,
                }, [h('span', { class: 'fw-bold' }, label), value ? ` ${value}` : null])),
                more > 0
                    ? h('button', { type: 'button', class: 'btn btn-link btn-sm p-0 text-nowrap', onClick: () => { featuresOrder.value = row } }, __('message.order_features_more', { count: more }))
                    : null,
            ])
        },
        action: (f, row) => h(OrderTableActions, { orderId: row.id, canRenew: !!row.can_renew, renewBlockedReason: row.renew_blocked_reason || '', baseUrl: baseUrl, showDelete: true }),
    })),

    sortable: ['client', 'email', 'mobile', 'country', 'number', 'product_name', 'group', 'plan', 'order_date', 'update_ends_at'],
    filterable: true,
    searchPlaceholder: __('message.order_search_hint'),

    requestAdapter: makeRequestAdapter('created_at', activeFilters, { order_date: 'created_at' }),

    orderBy: { column: 'order_date', ascending: false },
})
</script>
