<template>
    <div>
        <AppAlert componentName="groups-index" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ __('message.product_groups') }}</h4>
                <div class="card-tools">
                    <button type="button" class="btn btn-tool" v-tooltip="__('message.filter')" :aria-label="__('message.filter')" @click="showFilter = !showFilter">
                        <i class="fas fa-filter"></i>
                    </button>
                    <router-link to="/products/groups/create" class="btn btn-tool" v-tooltip="__('message.create_group')">
                        <i class="fas fa-plus"></i>
                    </router-link>
                </div>
            </div>

            <div class="card-body">
                <TableFilter v-if="showFilter" @apply="applyFilters" @reset="resetFilters">
                    <div class="col-md-4">
                        <DynamicSelect name="store" :label="__('message.store_title')" :elements="STORE" :searchable="false" :value="form.store" :onChange="v => form.store = v" />
                    </div>
                    <div class="col-md-4">
                        <DynamicSelect name="products" :label="__('message.products')" :elements="PRODUCTS" :searchable="false" :value="form.products" :onChange="v => form.products = v" />
                    </div>
                </TableFilter>

                <DataTable
                    ref="dtRef"
                    :url="apiUrl"
                    :dataColumns="columns"
                    :option="tableOptions"
                >
                    <template #table-tools>
                        <ColumnSelector entityType="product_groups" :pinStart="['select']" :labels="tableOptions.headings" componentName="groups-index" @change="onColumnsChange" />
                    </template>
                    <template #bulk-actions>
                        <BulkActionIcons v-if="selectedGroups.length > 0" :actions="[{ icon: 'fas fa-trash', label: __('message.Delete'), onClick: confirmBulkDelete }]" />
                    </template>
                </DataTable>
            </div>
        </div>
    </div>

    <DeleteModal
        v-if="pendingBulkDelete"
        :showModal="true"
        :onClose="() => pendingBulkDelete = null"
        :deleteUrl="`${baseUrl}/group`"
        :deleteData="pendingBulkDelete"
        :title="__('message.Delete')"
        :message="__('message.delete_selected_product_groups_confirm', { count: pendingBulkDelete.select.length })"
        componentName="groups-index"
        @deleted="() => { pendingBulkDelete = null; selectedGroups = []; dtRef?.refresh() }"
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
import { useDateTime } from '@/core/composables/useDateTime'
import { makeRequestAdapter } from '@/helpers/tableUtils'

const baseUrl = useBaseUrl()
const apiUrl = `/groups`

const { formatDate } = useDateTime()
const dtRef = ref(null)
const { selected: selectedGroups, allSelected, toggleRow, toggleAll } = useTableSelection(dtRef)
const pendingBulkDelete = ref(null)

function confirmBulkDelete() {
    if (!selectedGroups.value.length) return
    pendingBulkDelete.value = { select: [...selectedGroups.value] }
}

const STORE = [{ id: 'shown', name: __('message.store_shown') }, { id: 'hidden', name: __('message.store_hidden') }]
const PRODUCTS = [{ id: 'with', name: __('message.group_with_products') }, { id: 'without', name: __('message.group_without_products') }]
const { showFilter, form, filters, applyFilters, resetFilters } = useTableFilters(dtRef, ['store', 'products'])

// Same names as this list's report_columns, so the column picker's choice is used as is
const DEFAULT_COLUMNS = ['select', 'name', 'products_count', 'store', 'action']
const columns = ref([...DEFAULT_COLUMNS])

function onColumnsChange(keys) {
    columns.value = keys.length ? keys : [...DEFAULT_COLUMNS]
}

const tableOptions = reactive({
    headings: {
        select: () => h('input', { type: 'checkbox', checked: allSelected.value, onChange: toggleAll }),
        name:   __('message.name'),
        products_count: __('message.products'),
        store:  __('message.store_title'),
        created_at: __('message.created_at'),
        action: __('message.actions'),
    },
    columnsClasses: {
        select: 'dt-select',
        name: 'dt-name',
        products_count: 'dt-code',
        store: 'dt-status',
        created_at: 'dt-date',
        action: 'dt-action',
    },
    templates: {
        select: (f, row) => h('input', { type: 'checkbox', checked: selectedGroups.value.includes(row.id), onChange: () => toggleRow(row.id) }),
        name:   (f, row) => row.name || '—',
        store:  (f, row) => h('span', { class: row.hidden ? 'badge bg-secondary' : 'badge bg-success' }, row.hidden ? __('message.store_hidden') : __('message.store_shown')),
        created_at: (f, row) => row.created_at ? formatDate(row.created_at) : '—',
        action: (f, row) => h('div', { class: 'd-flex gap-1' }, [
            h(RouterLink, { to: `/products/groups/${row.id}/edit`, class: 'btn btn-light table_btn', title: __('message.edit'), 'aria-label': __('message.edit') }, () => h('i', { class: 'fas fa-edit', 'aria-hidden': 'true' })),
        ]),
    },
    sortable: ['name', 'products_count', 'created_at'],
    filterable: true,
    requestAdapter: makeRequestAdapter('created_at', filters),
    orderBy: { column: 'created_at', ascending: false },
})
</script>
