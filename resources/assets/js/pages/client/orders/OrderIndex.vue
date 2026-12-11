<template>
    <div>
        <!-- Outside the delete modal, so the result survives the modal closing. -->
        <Alert componentName="client-orders" />
        <section class="order-panel">
            <!-- Status tabs (the same Active / Expired the order page shows), with counts -->
            <ListTabs :tabs="tabs" :active="state" :label="__('message.status')" :filtered="filters.activeCount.value > 0"
                      @select="setState" @clear="filters.clear" />
            <div class="order-panel-body">
                <DataTable :key="apiUrl" :url="apiUrl" :dataColumns="columns" :option="tableOptions" @data="onData">
                    <template #table-tools>
                        <FilterButton controls="orders-filter" :open="filters.open.value" :count="filters.activeCount.value" @click="filters.open.value = !filters.open.value" />
                    </template>
                    <template #below-toolbar>
                        <FilterPanel id="orders-filter" :open="filters.open.value" @apply="filters.apply" @reset="filters.reset">
                            <DynamicSelect name="kind" :label="__('message.type')" :elements="kindOptions" :searchable="false"
                                           :placeholder="__('message.account_all_types')"
                                           :value="pick(kindOptions, filters.draft.kind)" :onChange="o => (filters.draft.kind = o?.id ?? '')" />
                            <DynamicSelect name="product" :label="__('message.product')" :elements="products"
                                           :placeholder="__('message.all_products')"
                                           :value="pick(products, filters.draft.product)" :onChange="o => (filters.draft.product = o ? String(o.id) : '')" />
                            <DynamicSelect name="ends_within" :label="__('message.ends_within')" :elements="endsOptions" :searchable="false"
                                           :placeholder="__('message.any_time')"
                                           :value="pick(endsOptions, filters.draft.ends_within)" :onChange="o => (filters.draft.ends_within = o?.id ?? '')" />
                            <DatePicker name="ends" :label="__('message.ends_between')" range
                                        :value="dateRange(filters.draft.ends_from, filters.draft.ends_to)"
                                        :onChange="v => ([filters.draft.ends_from, filters.draft.ends_to] = v?.[0] ? v : ['', ''])" />
                            <DatePicker name="ordered" :label="__('message.ordered_between')" range
                                        :value="dateRange(filters.draft.ordered_from, filters.draft.ordered_to)"
                                        :onChange="v => ([filters.draft.ordered_from, filters.draft.ordered_to] = v?.[0] ? v : ['', ''])" />
                            <DynamicSelect name="auto_renew" :label="__('message.auto_renewal')" :elements="autoRenewOptions" :searchable="false"
                                           :placeholder="__('message.any')"
                                           :value="pick(autoRenewOptions, filters.draft.auto_renew)" :onChange="o => (filters.draft.auto_renew = o?.id ?? '')" />
                        </FilterPanel>
                    </template>
                    <template #product_name="{ row }">
                        <div class="d-flex align-items-center gap-3">
                            <OrderThumb :order="row" />
                            <div class="min-w-0">
                                <RouterLink :to="'/my-order/' + row.id" class="account-row-title">{{ row.product_name || '—' }}</RouterLink>
                                <span class="account-row-hint">#{{ row.number }}</span>
                            </div>
                        </div>
                    </template>
                    <template #kind="{ row }">
                        <span class="order-type" :class="`order-type-${row.kind}`">{{ __(`message.order_type_${row.kind}`) }}</span>
                    </template>
                    <template #state="{ row }">
                        <StatePill :state="row.state" />
                        <!-- Otherwise Renew just vanishes with no explanation. -->
                        <span v-if="row.is_cloud_deleted && !row.is_terminated" class="account-row-hint">{{ __('message.instance_deleted') }}</span>
                    </template>
                    <template #ends_at="{ row }"><EndDate :date="row.ends_at" :never-label="__('message.account_never_ends')" /></template>
                    <template #action="{ row }">
                        <!-- The one thing to do now, then everything else in ⋯ (same place on every row) -->
                        <div class="account-actions">
                            <button v-if="row.can_renew" type="button" class="btn btn-light btn-sm" :aria-label="`${__('message.renew')} – ${row.product_name} #${row.number}`" @click="openRenewModal(row)">{{ __('message.renew') }}</button>
                            <RowMenu :items="menuItems(row)" :label="`${__('message.actions')}: #${row.number}`" />
                        </div>
                    </template>
                </DataTable>
            </div>
        </section>

        <DownloadModal :order="downloadRow" @close="downloadRow = null" @renew="openRenewModal" />

        <!-- Renew Modal (shared with the order view page) -->
        <RenewModal v-model:show="showRenewModal" :order="renewRow" />

        <!-- Delete Cloud Confirmation Modal -->
        <AppModal
            :showModal="showDeleteModal"
            :onClose="closeDeleteModal"
            :showCloseBtn="false"
        >
            <template #title>
                <h2 class="modal-title h5 fw-bold">{{ __('message.delete_confirm') }}</h2>
            </template>
            <template #fields>
                <Alert componentName="order-delete" />
                <p class="mb-0">{{ __('message.delete_cloud') }}</p>
            </template>
            <template #controls>
                <action-button action="cancel" @click="closeDeleteModal" />
                <action-button action="delete" :label="__('message.delete_cloud_instance')" :loading="deleteLoading" @click="confirmDelete" />
            </template>
        </AppModal>
    </div>
</template>

<script setup>
import { ref, reactive, computed } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { __ } from '@/plugins/i18n'
import RenewModal from './components/RenewModal.vue'
import DownloadModal from './components/DownloadModal.vue'
import OrderThumb from './components/OrderThumb.vue'
import StatePill from './components/StatePill.vue'
import EndDate from './components/EndDate.vue'
import RowMenu from './components/RowMenu.vue'
import Alert from '@/components/Reusable/Alert.vue'
import ListTabs from '@/pages/client/components/ListTabs.vue'
import FilterPanel from '@/pages/client/components/FilterPanel.vue'
import FilterButton from '@/pages/client/components/FilterButton.vue'
import { useListFilters, pick, dateRange } from '@/pages/client/components/useListFilters'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import DatePicker from '@/components/Reusable/FormField/DatePicker.vue'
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

// ?state= from the tabs (and the dashboard cards); ?renewal=1 from older links.
const state = computed(() => (['active', 'expired'].includes(route.query.state) ? route.query.state : ''))
function setState(id) {
    const query = { ...route.query, state: id || undefined }
    delete query.renewal
    delete query.page
    router.replace({ query })
}

// Tab counts and the product list come back with each page of the list
const counts   = ref({})
const products = ref([])
function onData(res) {
    counts.value   = res.counts ?? {}
    products.value = res.products ?? []
}
const tabs = computed(() => [
    { id: '', label: __('message.account_filter_all'), count: counts.value.all },
    { id: 'active', label: __('message.account_filter_active'), count: counts.value.active },
    { id: 'expired', label: __('message.account_filter_expired'), count: counts.value.expired },
])

const apiUrl = computed(() => {
    const q = new URLSearchParams()
    if (state.value) q.set('state', state.value)
    else if (route.query.renewal) q.set('renewal', '1')
    for (const [k, v] of Object.entries(filters.applied.value)) if (v) q.set(k, v)
    return q.size ? `/get-my-orders?${q}` : '/get-my-orders'
})


const columns = ['product_name', 'kind', 'state', 'ends_at', 'action']

const tableOptions = reactive({
    headings: {
        product_name: () => __('message.product_name'),
        kind:         () => __('message.type'),
        state:        () => __('message.status'),
        ends_at:      () => __('message.order_ends'),
        action:       () => '',
    },
    columnsClasses: { kind: 'col-type', state: 'col-status', ends_at: 'col-date', action: 'col-actions' },
    sortable:      ['product_name', 'ends_at'],
    perPageValues: [10],
    filterable:    true,
    liveSearch:    true,
    toolbarPager: true,
    syncUrl:       true,
    searchPlaceholder: __('message.search_orders'),
    skin:          'table',
})

// Every action the row allows, for its ⋯ menu.
function menuItems(row) {
    return [
        { label: __('message.view'), icon: 'far fa-eye', to: '/my-order/' + row.id },
        row.can_renew && { label: __('message.renew'), icon: 'fas fa-rotate', action: () => openRenewModal(row) },
        row.can_download && { label: __('message.download'), icon: 'fas fa-download', action: () => openDownloadModal(row) },
        row.can_delete_cloud && { label: __('message.delete_cloud_instance'), icon: 'fas fa-trash', action: () => openDeleteModal(row), danger: true },
    ].filter(Boolean)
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
