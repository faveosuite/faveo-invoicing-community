<template>
    <div>
        <AppAlert componentName="coupons-index" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ __('message.coupons') }}</h4>
                <div class="card-tools">
                    <button type="button" class="btn btn-tool" v-tooltip="__('message.filter')" :aria-label="__('message.filter')" @click="showFilter = !showFilter">
                        <i class="fas fa-filter"></i>
                    </button>
                    <router-link to="/products/coupons/create" class="btn btn-tool" v-tooltip="__('message.create_coupon_title')">
                        <i class="fas fa-plus"></i>
                    </router-link>
                </div>
            </div>

            <div class="card-body">
                <TableFilter v-if="showFilter" @apply="applyFilters" @reset="resetFilters">
                    <div class="col-md-4">
                        <DynamicSelect name="type" :label="__('message.type')" apiEndpoint="/dependency/promotion-types" dataKey="promotion_types" :value="form.type" :onChange="v => form.type = v" />
                    </div>
                    <div class="col-md-4">
                        <TreeSelect name="product_id" :label="__('message.product')" apiEndpoint="/dependency/products?include_hidden=1" dataKey="products" :value="form.product_id" :onChange="v => form.product_id = v" />
                    </div>
                    <div class="col-md-4">
                        <DynamicSelect name="state" :label="__('message.status')" :elements="STATES" :searchable="false" :value="form.state" :onChange="v => form.state = v" />
                    </div>
                </TableFilter>

                <DataTable
                    ref="dtRef"
                    :url="apiUrl"
                    :dataColumns="columns"
                    :option="tableOptions"
                >
                    <template #table-tools>
                        <ColumnSelector entityType="coupons" :pinStart="['select']" :labels="tableOptions.headings" componentName="coupons-index" @change="onColumnsChange" />
                    </template>
                    <template #bulk-actions>
                        <BulkActionIcons v-if="selectedCoupons.length > 0" :actions="[{ icon: 'fas fa-trash', label: __('message.Delete'), onClick: confirmBulkDelete }]" />
                    </template>
                </DataTable>
            </div>
        </div>
    </div>

    <DeleteModal
        v-if="pendingBulkDelete"
        :showModal="true"
        :onClose="() => pendingBulkDelete = null"
        :deleteUrl="`${baseUrl}/promotions`"
        :deleteData="pendingBulkDelete"
        :title="__('message.Delete')"
        :message="__('message.delete_selected_coupons_confirm', { count: pendingBulkDelete.select.length })"
        componentName="coupons-index"
        @deleted="() => { pendingBulkDelete = null; selectedCoupons = []; dtRef?.refresh() }"
    />
</template>

<script setup>
import { h, ref, reactive } from 'vue'
import { RouterLink } from 'vue-router'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'
import BulkActionIcons from '@/components/Reusable/BulkActionIcons.vue'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import { useTableSelection } from '@/core/composables/useTableSelection'
import ColumnSelector from '@/components/Reusable/ColumnSelector.vue'
import TableFilter from '@/components/Reusable/TableFilter.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import { useTableFilters } from '@/core/composables/useTableFilters'
import TreeSelect from '@/components/Reusable/FormField/TreeSelect.vue'
import { makeRequestAdapter } from '@/helpers/tableUtils'
import { useDateTime } from '@/core/composables/useDateTime'

const baseUrl = useBaseUrl()
const { formatDate } = useDateTime()
const apiUrl = `/promotions`

const dtRef = ref(null)
const { selected: selectedCoupons, allSelected, toggleRow, toggleAll } = useTableSelection(dtRef)
const pendingBulkDelete = ref(null)

function confirmBulkDelete() {
    if (!selectedCoupons.value.length) return
    pendingBulkDelete.value = { select: [...selectedCoupons.value] }
}

const STATES = ['active', 'upcoming', 'expired'].map(id => ({ id, name: __('message.coupon_state_' + id) }))
const STATE_BADGE = { active: 'badge bg-success', upcoming: 'badge bg-info text-dark', expired: 'badge bg-secondary' }
const { showFilter, form, filters, applyFilters, resetFilters } = useTableFilters(dtRef, ['type', 'product_id', 'state'])

// Same names as this list's report_columns, so the column picker's choice is used as is
const DEFAULT_COLUMNS = ['select', 'code', 'type', 'value', 'products', 'uses', 'expiry', 'state', 'action']
const columns = ref([...DEFAULT_COLUMNS])

function onColumnsChange(keys) {
    columns.value = keys.length ? keys : [...DEFAULT_COLUMNS]
}

const tableOptions = reactive({
    headings: {
        select:   () => h('input', { type: 'checkbox', checked: allSelected.value, onChange: toggleAll }),
        code:     __('message.coupon-code'),
        type:     __('message.type'),
        value:    __('message.value'),
        products: __('message.products'),
        uses:     __('message.uses'),
        start:    __('message.start'),
        expiry:   __('message.expiry'),
        state:    __('message.status'),
        created_at: __('message.created_at'),
        action:   __('message.actions'),
    },
    columnsClasses: {
        select: 'dt-select',
        code: 'dt-code',
        type: 'dt-code',
        value: 'dt-amount',
        products: 'dt-name',
        uses: 'dt-code',
        start: 'dt-date',
        expiry: 'dt-date',
        state: 'dt-status',
        created_at: 'dt-date',
        action: 'dt-action',
    },
    templates: {
        select:   (f, row) => h('input', { type: 'checkbox', checked: selectedCoupons.value.includes(row.id), onChange: () => toggleRow(row.id) }),
        code:     (f, row) => row.code || '—',
        type:     (f, row) => row.promotion_type?.name || '—',
        value:    (f, row) => row.value || '—',
        products: (f, row) => {
            // `products` is a hasOneThrough relation, so the backend serializes
            // it as a single object (not an array). Normalize to an array.
            const items = row.products == null ? [] : [row.products].flat()
            if (!items.length) return '—'
            return h('span', {}, items.flatMap((p, i) => {
                const link = p.id ? h(RouterLink, { to: '/products/' + p.id + '/edit' }, () => p.name) : p.name
                return i < items.length - 1 ? [link, ', '] : [link]
            }))
        },
        uses:     (f, row) => row.uses ?? '—',
        start:    (f, row) => formatDate(row.start),
        expiry:   (f, row) => formatDate(row.expiry),
        state:    (f, row) => h('span', { class: STATE_BADGE[row.state] }, __('message.coupon_state_' + row.state)),
        created_at: (f, row) => row.created_at ? formatDate(row.created_at) : '—',
        action:   (f, row) => h(RouterLink, { to: `/products/coupons/${row.id}/edit`, class: 'btn btn-light table_btn', title: __('message.edit') }, () => h('i', { class: 'fas fa-edit' })),
    },
    sortable: ['code', 'type', 'products', 'uses', 'start', 'expiry', 'created_at'],
    filterable: true,
    requestAdapter: makeRequestAdapter('created_at', filters),
    orderBy: { column: 'created_at', ascending: false },
})
</script>
