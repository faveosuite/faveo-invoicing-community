<template>
    <div>
        <AppAlert componentName="products-index" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ __('message.products') }}</h4>
                <div class="card-tools">
                    <button type="button" class="btn btn-tool" v-tooltip="__('message.filter')" :aria-label="__('message.filter')" @click="showFilter = !showFilter">
                        <i class="fas fa-filter"></i>
                    </button>
                    <router-link to="/products/apply-build" class="btn btn-tool" v-tooltip="__('message.apply_build_to_products') || 'Shared Build Release'">
                        <i class="fas fa-upload"></i>
                    </router-link>
                    <router-link to="/products/create" class="btn btn-tool" v-tooltip="__('message.add_product')">
                        <i class="fas fa-plus"></i>
                    </router-link>
                </div>
            </div>

            <div class="card-body">
                <TableFilter v-if="showFilter" @apply="applyFilters" @reset="resetFilters">
                    <div class="col-md-4">
                        <DynamicSelect name="group" :label="__('message.group')" apiEndpoint="/dependency/product-groups" dataKey="product_groups" :value="form.group" :onChange="v => form.group = v" />
                    </div>
                    <div class="col-md-4">
                        <DynamicSelect name="kind" :label="__('message.type')" :elements="KINDS" :searchable="false" :value="form.kind" :onChange="v => form.kind = v" />
                    </div>
                    <div class="col-md-4">
                        <DynamicSelect name="store" :label="__('message.store_title')" :elements="STORE" :searchable="false" :value="form.store" :onChange="v => form.store = v" />
                    </div>
                </TableFilter>

                <DataTable
                    ref="dtRef"
                    :url="apiUrl"
                    :dataColumns="columns"
                    :option="tableOptions"
                >
                    <template #table-tools>
                        <ColumnSelector entityType="products" :pinStart="['select']" :labels="tableOptions.headings" componentName="products-index" @change="onColumnsChange" />
                    </template>
                    <template #bulk-actions>
                        <BulkActionIcons v-if="selectedProducts.length > 0" :actions="[{ icon: 'fas fa-trash', label: __('message.Delete'), onClick: confirmBulkDelete }]" />
                    </template>
                </DataTable>
            </div>
        </div>
    </div>

    <DeleteModal
        v-if="pendingBulkDelete"
        :showModal="true"
        :onClose="() => pendingBulkDelete = null"
        :deleteUrl="`${baseUrl}/products`"
        :deleteData="pendingBulkDelete"
        :title="__('message.Delete')"
        :message="__('message.delete_selected_products_confirm', { count: pendingBulkDelete.product_ids.length })"
        componentName="products-index"
        @deleted="() => { pendingBulkDelete = null; selectedProducts = []; dtRef?.refresh() }"
    />
</template>

<script setup>
import { h, ref, reactive } from 'vue'

import ProductTableActions from './components/ProductTableActions.vue'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'
import BulkActionIcons from '@/components/Reusable/BulkActionIcons.vue'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import { useTableSelection } from '@/core/composables/useTableSelection'
import ColumnSelector from '@/components/Reusable/ColumnSelector.vue'
import TableFilter from '@/components/Reusable/TableFilter.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import { useTableFilters } from '@/core/composables/useTableFilters'
import { useDateTime } from '@/core/composables/useDateTime'
import { makeRequestAdapter } from '@/helpers/tableUtils'

const baseUrl = useBaseUrl()
const apiUrl = `/products`

const { formatDate } = useDateTime()
const dtRef = ref(null)
const { selected: selectedProducts, allSelected, toggleRow, toggleAll } = useTableSelection(dtRef)
const pendingBulkDelete = ref(null)

function confirmBulkDelete() {
    if (!selectedProducts.value.length) return
    pendingBulkDelete.value = { product_ids: [...selectedProducts.value] }
}

const KINDS = ['self_hosted', 'cloud', 'service'].map(id => ({ id, name: __('message.order_type_' + id) }))
const STORE = [{ id: 'shown', name: __('message.store_shown') }, { id: 'hidden', name: __('message.store_hidden') }]
const { showFilter, form, filters, applyFilters, resetFilters } = useTableFilters(dtRef, ['group', 'kind', 'store'])

// Same names as this list's report_columns, so the column picker's choice is used as is
const DEFAULT_COLUMNS = ['select', 'name', 'image', 'group', 'kind', 'store', 'action']
const columns = ref([...DEFAULT_COLUMNS])

function onColumnsChange(keys) {
    columns.value = keys.length ? keys : [...DEFAULT_COLUMNS]
}

const tableOptions = reactive({
    headings: {
        select:        () => h('input', { type: 'checkbox', checked: allSelected.value, onChange: toggleAll }),
        name:          __('message.name'),
        image:         __('message.image'),
        group:         __('message.group'),
        kind:          __('message.type'),
        store:         __('message.store_title'),
        product_sku:   __('message.product_sku'),
        created_at:    __('message.created_at'),
        action:        __('message.actions'),
    },

    columnsClasses: {
        select: 'dt-select',
        name: 'dt-name',
        image: 'dt-code',
        group: 'dt-name',
        kind: 'dt-code',
        store: 'dt-status',
        product_sku: 'dt-code',
        created_at: 'dt-date',
        action: 'dt-action',
    },

    templates: {
        select:       (f, row) => h('input', { type: 'checkbox', checked: selectedProducts.value.includes(row.id), onChange: () => toggleRow(row.id) }),
        name:         (f, row) => row.name || '—',
        image:        (f, row) => row.image ? h('img', { src: row.image, alt: row.name, style: 'width:50px;height:50px;object-fit:cover;border-radius:4px;' }) : '—',
        group:        (f, row) => row.group || '—',
        kind:         (f, row) => __('message.order_type_' + row.kind),
        store:        (f, row) => h('span', { class: row.hidden ? 'badge bg-secondary' : 'badge bg-success' }, row.hidden ? __('message.store_hidden') : __('message.store_shown')),
        product_sku:  (f, row) => row.product_sku || '—',
        created_at:   (f, row) => row.created_at ? formatDate(row.created_at) : '—',
        action:       (f, row) => h(ProductTableActions, { productId: row.id, downloadUrl: row.action?.download_url, productName: row.name }),
    },

    sortable: ['name', 'group', 'created_at'],
    filterable: true,

    requestAdapter: makeRequestAdapter('created_at', filters),

    orderBy: { column: 'created_at', ascending: false },
})
</script>
