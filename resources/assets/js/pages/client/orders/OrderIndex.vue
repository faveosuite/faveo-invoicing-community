<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <!-- Outside the delete modal, so the result survives the modal closing. -->
        <alert componentName="client-orders" />

        <PageHeader :title="__('message.my_orders')" heading-id="orders" />

        <!-- Status tabs (the same Active / Expired the order page shows), with counts; Active first -->


        <!-- One card: status tabs on top, then the table: one toolbar, the filter box under it
             (search, Sort By, Filter | per page, pager) -->
        <div class="flex min-h-0 min-w-0 flex-1 flex-col overflow-hidden rounded-lg border border-solid border-rule-soft bg-surface">
            <div class="shrink-0 border-0 border-b border-solid border-rule-soft px-6 pt-4">
                <ListTabs class="!border-0" :tabs="tabs" :active="state" :label="__('message.status')"
                          :filtered="filters.activeCount.value > 0" @select="setState" @clear="filters.clear" />
            </div>
            <div id="my_orders_table" class="dt-sticky-shell min-w-0 flex-1">
                <data-table :key="apiUrl" :url="apiUrl" :dataColumns="columns" :option="tableOptions"
                            scroll_to="orders" alertComponentName="client-orders" :top-pager="true"
                            @row-click="openOrder">
                    <template #afterSearch>
                        <FilterButton controls="orders-filter" :open="filters.open.value" :count="filters.activeCount.value"
                                  @click="filters.open.value = !filters.open.value" />
                    </template>
                    <template v-if="filters.open.value" #belowToolbar>
                        <FilterPanel id="orders-filter" :open="filters.open.value" @apply="filters.apply" @reset="filters.reset">
                            <dynamic-select name="kind" :label="__('message.type')" :elements="kindOptions" panel="client" :searchable="false"
                                            :placeholder="__('message.account_all_types')"
                                            :value="pick(kindOptions, filters.draft.kind)" :onChange="o => (filters.draft.kind = o?.id ?? '')" />
                            <dynamic-select name="product" :label="__('message.product')" :elements="products" panel="client" multiple
                                            :placeholder="__('message.all_products')"
                                            :value="pickMany(products, filters.draft.product)"
                                            :onChange="list => (filters.draft.product = (list ?? []).map(o => o.id).join(','))" />
                            <dynamic-select name="ends_within" :label="__('message.ends_within')" :elements="endsOptions" panel="client" :searchable="false"
                                            :placeholder="__('message.any_time')"
                                            :value="pick(endsOptions, filters.draft.ends_within)" :onChange="o => (filters.draft.ends_within = o ? String(o.id) : '')" />
                            <date-time-picker name="ends" :label="__('message.ends_between')" type="date" range :required="false" clearable
                                              :value="dateRange(filters.draft.ends_from, filters.draft.ends_to)" outputFormat="YYYY-MM-DD"
                                              :onChange="v => ([filters.draft.ends_from, filters.draft.ends_to] = v?.[0] ? v : ['', ''])" />
                            <date-time-picker name="ordered" :label="__('message.ordered_between')" type="date" range :required="false" clearable
                                              :value="dateRange(filters.draft.ordered_from, filters.draft.ordered_to)" outputFormat="YYYY-MM-DD"
                                              :onChange="v => ([filters.draft.ordered_from, filters.draft.ordered_to] = v?.[0] ? v : ['', ''])" />
                            <dynamic-select name="auto_renew" :label="__('message.auto_renewal')" :elements="autoRenewOptions" panel="client" :searchable="false"
                                            :placeholder="__('message.any')"
                                            :value="pick(autoRenewOptions, filters.draft.auto_renew)" :onChange="o => (filters.draft.auto_renew = o?.id ?? '')" />
                        </FilterPanel>
                    </template>
                </data-table>
            </div>
        </div>

        <DownloadModal :order="downloadRow" @close="downloadRow = null" @renew="openRenewModal" />

        <!-- Renew Modal (shared with the order view page) -->
        <RenewModal v-model:show="showRenewModal" :order="renewRow" />

        <!-- Delete Cloud Confirmation Modal -->
        <modal v-if="showDeleteModal" :showModal="showDeleteModal" :onClose="closeDeleteModal" :showCloseBtn="false">
            <template #title><h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.delete_confirm') }}</h2></template>
            <template #fields>
                <alert componentName="order-delete" />
                <p class="m-0 text-sm text-ink-2">{{ __('message.delete_cloud') }}</p>
            </template>
            <template #controls>
                <button type="button" class="client-btn-alt" @click="closeDeleteModal">{{ __('message.cancel') }}</button>
                <button type="button" class="client-btn border-state-bad bg-state-bad" :disabled="deleteLoading" @click="confirmDelete">
                    <mat-icon v-if="deleteLoading" icon="fas fa-circle-notch fa-spin" />{{ __('message.delete_cloud_instance') }}
                </button>
            </template>
        </modal>
    </div>
</template>

<script setup>
import { h, ref, computed } from 'vue'
import RowActions from '@/themes/client/components/table/RowActions.vue'
import { openRow, clickableRow } from '@/themes/client/components/table/rowClick'
import PageHeader from '@/pages/client/components/PageHeader.vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { __ } from '@/plugins/i18n'
import { lang } from '@/themes/client/helpers/common.js'
import RenewModal from './components/RenewModal.vue'
import DownloadModal from './components/DownloadModal.vue'
import OrderThumb from './components/OrderThumb.vue'
import StatePill from './components/StatePill.vue'
import KindLabel from './components/KindLabel.vue'
import EndDate from './components/EndDate.vue'
import ListTabs from '@/pages/client/components/ListTabs.vue'
import FilterPanel from '@/pages/client/components/FilterPanel.vue'
import FilterButton from '@/pages/client/components/FilterButton.vue'
import { useListFilters, dateRange, pick } from '@/pages/client/components/useListFilters'
import { makeRequestAdapter } from '@/helpers/tableUtils'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'

const route   = useRoute()
const router  = useRouter()
const KINDS = ['self_hosted', 'cloud', 'service']
const kindOptions = KINDS.map(k => ({ id: k, name: __(`message.order_type_${k}`) }))
const endsOptions = [
    ...['30', '60', '90'].map(d => ({ id: d, name: __('message.days_count', { count: d }) })),
    { id: 'never', name: __('message.never_ends') },
]
const autoRenewOptions = ['on', 'off'].map(v => ({ id: v, name: __(`message.auto_renewal_${v}`) }))
const filters = useListFilters(['kind', 'product', 'ends_within', 'ends_from', 'ends_to', 'ordered_from', 'ordered_to', 'auto_renew'])

// Several products are kept comma-joined in the address (?product=3,7)
const pickMany = (options, ids) => {
    const wanted = String(ids ?? '').split(',').filter(Boolean)
    return options.filter(o => wanted.includes(String(o.id)))
}

// ?state= from the tabs (and the dashboard cards). Active is the default; "all" shows everything;
// ?renewal=1 from older links keeps working.
const state = computed(() => {
    if (['active', 'expired', 'all'].includes(route.query.state)) return route.query.state
    return route.query.renewal ? '' : 'active'
})
function setState(id) {
    const query = { ...route.query, state: id === 'active' ? undefined : id }
    delete query.renewal
    delete query.page
    router.replace({ query })
}

// Tab counts and the product list come back with each page of the list
const counts   = ref({})
const products = ref([])
const tabs = computed(() => [
    { id: 'active', label: __('message.account_filter_active'), count: counts.value.active },
    { id: 'expired', label: __('message.account_filter_expired'), count: counts.value.expired },
    { id: 'all', label: __('message.account_filter_all'), count: counts.value.all },
])

const apiUrl = computed(() => {
    const q = new URLSearchParams()
    if (state.value === 'active' || state.value === 'expired') q.set('state', state.value)
    else if (route.query.renewal) q.set('renewal', '1')
    for (const [k, v] of Object.entries(filters.applied.value)) {
        if (!v) continue
        if (k === 'product') v.split(',').filter(Boolean).forEach(id => q.append('product[]', id))
        else q.set(k, v)
    }
    const qs = q.toString()
    return qs ? `get-my-orders?${qs}` : 'get-my-orders'
})


const columns = ['product_name', 'kind', 'state', 'ends_at', 'action']
const link = 'text-portal-header font-medium no-underline hover:underline'

// Row actions: Renew as a labelled button when due, the rest behind "⋯"; the row opens the order
const openOrder = openRow(row => router.push('/my-order/' + row.id))

function actions(row) {
    return h(RowActions, {
        name: `${row.product_name} #${row.number}`,
        primary: row.can_renew ? { label: __('message.renew'), onClick: () => openRenewModal(row) } : null,
        items: [
            { label: __('message.view'), icon: 'far fa-eye', to: '/my-order/' + row.id },
            row.can_download && { label: __('message.download'), icon: 'fas fa-download', onClick: () => openDownloadModal(row) },
            row.can_delete_cloud && { label: __('message.delete_cloud_instance'), icon: 'fas fa-trash', danger: true, onClick: () => openDeleteModal(row) },
        ],
    })
}

const tableOptions = {
    headings: {
        product_name: __('message.product_name'),
        kind:         __('message.type'),
        state:        __('message.status'),
        ends_at:      __('message.order_ends'),
        action:       __('message.actions'),
    },
    templates: {
        product_name: (_, row) => h('div', { class: 'flex items-center gap-3' }, [
            h(OrderThumb, { order: row }),
            h('div', { class: 'flex min-w-0 flex-col' }, [
                h(RouterLink, { to: '/my-order/' + row.id, class: link }, () => row.product_name || '—'),
                h('span', { class: 'text-xs text-ink-4', translate: 'no' }, `#${row.number}`),
            ]),
        ]),
        kind: (_, row) => h(KindLabel, { kind: row.kind }),
        state: (_, row) => h('div', { class: 'flex flex-col items-start gap-1' }, [
            h(StatePill, { state: row.state }),
            // Otherwise Renew just vanishes with no explanation.
            row.is_cloud_deleted && !row.is_terminated && h('span', { class: 'text-xs text-ink-4' }, __('message.instance_deleted')),
        ]),
        ends_at: (_, row) => h(EndDate, { date: row.ends_at, neverLabel: __('message.account_never_ends') }),
        action: (_, row) => actions(row),
    },
    // Set shares that add up to the whole table: every column keeps its place whatever the rows hold,
    // and the spare width is spread across all of them instead of piling up after the last one
    columnsClasses: { product_name: 'w-[30%] whitespace-nowrap', kind: 'w-[18%] whitespace-nowrap', state: 'w-[16%] whitespace-nowrap', ends_at: 'w-[18%] whitespace-nowrap', action: 'w-[18%] whitespace-nowrap' },
    rowClassCallback: clickableRow,
    sortable: ['product_name', 'ends_at'],
    filterable: true,
    texts: { filter: '', limit: '' },
    pagination: { chunk: 5, nav: 'fixed', edge: true },
    orderBy: { column: 'order_date', ascending: false },
    requestAdapter: makeRequestAdapter('order_date'),
    responseAdapter({ data }) {
        const res = data.data
        counts.value   = res.counts ?? {}
        products.value = res.products ?? []
        return { data: res.data, count: res.total }
    },
}

// ─── Download Modal ──────────────────────────────────────────
const downloadRow = ref(null)
function openDownloadModal(row) {
    downloadRow.value = row
}

// ─── Renew Modal ─────────────────────────────────────────────
const showRenewModal = ref(false)
const renewRow       = ref(null)

function openRenewModal(row) {
    renewRow.value       = row
    showRenewModal.value = true
}

// ─── Delete Cloud Modal ──────────────────────────────────────
const showDeleteModal = ref(false)
const deleteRow       = ref(null)
const deleteLoading   = ref(false)

function openDeleteModal(row) {
    deleteRow.value      = row
    showDeleteModal.value = true
}

function closeDeleteModal() {
    showDeleteModal.value = false
}

async function confirmDelete() {
    if (!deleteRow.value?.number) return
    deleteLoading.value = true
    try {
        const res = await http.delete(`/delete/domain/${deleteRow.value.number}/1`)
        successHandler(res, 'client-orders')
        closeDeleteModal()
        globalThis.emitter?.emit('refreshData')
    } catch (e) { errorHandler(e, 'order-delete') }
    finally { deleteLoading.value = false }
}
</script>
