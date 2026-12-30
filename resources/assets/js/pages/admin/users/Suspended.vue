<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ __('message.suspended_users') }}</h4>
                <div class="card-tools">
                    <button type="button" class="btn btn-tool" v-tooltip="__('message.filter')" :aria-label="__('message.filter')" @click="showFilter = !showFilter">
                        <i class="fas fa-filter"></i>
                    </button>
                </div>
            </div>

            <div class="card-body">
                <TableFilter v-if="showFilter" @apply="applyFilters" @reset="resetFilters">
                    <div class="col-md-4">
                        <DynamicSelect name="country" :label="__('message.country')" apiEndpoint="/dependency/countries" dataKey="countries" :value="form.country" :onChange="v => form.country = v" />
                    </div>
                    <div class="col-md-4">
                        <DatePicker name="from" :label="__('message.suspended_from')" :value="form.from" :onChange="v => form.from = v" :placeholder="__('message.select_date')" />
                    </div>
                    <div class="col-md-4">
                        <DatePicker name="till" :label="__('message.suspended_till')" :value="form.till" :onChange="v => form.till = v" :placeholder="__('message.select_date')" />
                    </div>
                </TableFilter>

                <DataTable
                    ref="dtRef"
                    :url="apiUrl"
                    :dataColumns="columns"
                    :option="tableOptions"
                >
                    <template #table-tools>
                        <ColumnSelector entityType="suspended_users" :pinStart="['select']" :labels="tableOptions.headings" componentName="suspended-index" @change="onColumnsChange" />
                    </template>
                    <template #bulk-actions>
                        <BulkActionIcons v-if="selected.length > 0" :actions="[
                            { key: 'restore', icon: 'fas fa-rotate-left', label: __('message.restore'), onClick: bulkRestore },
                            { key: 'delete', icon: 'fas fa-trash', label: __('message.Delete'), onClick: confirmBulkDelete },
                        ]" />
                    </template>
                </DataTable>
            </div>
        </div>
    </div>

    <DeleteModal
        v-if="pendingBulkDelete"
        :showModal="true"
        :onClose="() => pendingBulkDelete = null"
        :deleteUrl="`${baseUrl}/permanent-delete-client`"
        :deleteData="pendingBulkDelete"
        :title="__('message.Delete')"
        :message="__('message.delete_selected_users_confirm', { count: pendingBulkDelete.user_ids.length })"
        :componentName="COMPONENT"
        @deleted="() => { pendingBulkDelete = null; selected = []; dtRef?.refresh() }"
    />
</template>

<script setup>
import { h, nextTick, onMounted, ref, reactive, watch } from 'vue'
import { useRoute } from 'vue-router'
import http from '@/plugins/axios'
import { errorHandler } from '@/helpers/responseHandler.js'
import { useDateTime } from '@/core/composables/useDateTime'
import SuspendedTableActions from './components/SuspendedTableActions.vue'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'
import BulkActionIcons from '@/components/Reusable/BulkActionIcons.vue'
import { useTableSelection } from '@/core/composables/useTableSelection'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import ColumnSelector from '@/components/Reusable/ColumnSelector.vue'
import TableFilter from '@/components/Reusable/TableFilter.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import { useTableFilters } from '@/core/composables/useTableFilters'
import DatePicker from '@/components/Reusable/FormField/DatePicker.vue'
import { makeRequestAdapter } from '@/helpers/tableUtils'

const { formatDate } = useDateTime()

const COMPONENT = 'suspended-index'

const baseUrl = useBaseUrl()
const apiUrl  = `/soft-delete`

const dtRef  = ref(null)
const route  = useRoute()

// The global search links a suspended client here as ?search=<e-mail>.
function searchFromRoute() {
    return typeof route.query.search === 'string' ? route.query.search.trim() : ''
}

onMounted(() => {
    if (searchFromRoute()) nextTick(() => dtRef.value?.search(searchFromRoute()))
})

// Picking another suspended client while already here changes only the query, not the page.
// Skip the change caused by navigating away (the route updates before this page unmounts).
const ownPath = route.path
watch(() => route.query.search, () => {
    if (route.path === ownPath) dtRef.value?.search(searchFromRoute())
})
const { selected, allSelected, toggleRow, toggleAll } = useTableSelection(dtRef)
const pendingBulkDelete = ref(null)

async function bulkRestore() {
    if (!selected.value.length) return
    try {
        const promises = selected.value.map(id => http.post(`/user/restore/${id}`))
        await Promise.all(promises)
        selected.value = []
        dtRef.value?.refresh()
    } catch (e) {
        errorHandler(e, COMPONENT)
    }
}

function confirmBulkDelete() {
    if (!selected.value.length) return
    pendingBulkDelete.value = { user_ids: [...selected.value] }
}

const { showFilter, form, filters, applyFilters, resetFilters } = useTableFilters(dtRef, ['country', 'from', 'till'])

// Same names as this list's report_columns, so the column picker's choice is used as is
const DEFAULT_COLUMNS = ['select', 'name', 'email', 'mobile', 'country', 'deleted_at', 'action']
const columns = ref([...DEFAULT_COLUMNS])

function onColumnsChange(keys) {
    columns.value = keys.length ? keys : [...DEFAULT_COLUMNS]
}

const tableOptions = reactive({
    headings: {
        select:     () => h('input', {
            type: 'checkbox',
            checked: allSelected.value,
            onChange: toggleAll,
        }),
        name:       __('message.name'),
        email:      __('message.email'),
        mobile:     __('message.mobile'),
        country:    __('message.country'),
        created_at: __('message.registered_on'),
        deleted_at: __('message.suspended_on'),
        action:     __('message.actions'),
    },

    columnsClasses: {
        select: 'dt-select',
        name: 'dt-name',
        email: 'dt-email',
        mobile: 'dt-mobile',
        country: 'dt-country',
        created_at: 'dt-date',
        deleted_at: 'dt-date',
        action: 'dt-action',
    },

    templates: {
        select:     (f, row) => h('input', {
            type:     'checkbox',
            checked:  selected.value.includes(row.id),
            onChange: () => toggleRow(row.id),
        }),
        name:       (f, row) => `${row.first_name ?? ''} ${row.last_name ?? ''}`.trim() || '—',
        mobile: (f, row) => {
            if (!row.mobile?.trim()) return '—'
            const code = row.mobile_code?.trim()
            return code ? `+${code} ${row.mobile.trim()}` : row.mobile.trim()
        },
        country:    (f, row) => row.country?.trim() || '—',
        created_at: (f, row) => row.created_at ? formatDate(row.created_at) : '—',
        deleted_at: (f, row) => row.deleted_at ? formatDate(row.deleted_at) : '—',
        action:     (f, row) => h(SuspendedTableActions, {
            userId:        row.id,
            baseUrl:       baseUrl,
            componentName: COMPONENT,
            onRestored:    () => dtRef.value?.refresh(),
            onDeleted:     () => dtRef.value?.refresh(),
        }),
    },

    sortable:   ['name', 'email', 'mobile', 'country', 'created_at', 'deleted_at'],
    filterable: true,

    requestAdapter: makeRequestAdapter('deleted_at', filters),

    orderBy: { column: 'deleted_at', ascending: false },
})
</script>
