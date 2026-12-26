<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ __('organizations.all_organizations') }}</h4>
                <div class="card-tools">
                    <button type="button" class="btn btn-tool" data-test="toggle-filter" :aria-label="__('message.filter')" :aria-expanded="showFilter ? 'true' : 'false'" v-tooltip="__('message.filter')" @click="showFilter = !showFilter">
                        <i class="fas fa-filter" aria-hidden="true"></i>
                    </button>
                    <router-link to="/organizations/suggestions" class="btn btn-tool" :aria-label="__('organizations.suggestions')" v-tooltip="__('organizations.suggestions')">
                        <i class="fas fa-lightbulb" aria-hidden="true"></i>
                    </router-link>
                    <router-link to="/organizations/create" class="btn btn-tool" :aria-label="__('organizations.create')" v-tooltip="__('organizations.create')">
                        <i class="fas fa-plus fw-bold" aria-hidden="true"></i>
                    </router-link>
                </div>
            </div>

            <div class="card-body">
                <!-- First visit: say what organisations are for and where to start -->
                <div v-if="hasAny === false" class="alert alert-light border mb-3" data-test="onboarding">
                    <p class="mb-2"><strong>{{ __('organizations.no_organizations') }}</strong> {{ __('organizations.no_organizations_hint') }}</p>
                    <div class="d-flex flex-wrap gap-2">
                        <RouterLink to="/organizations/create" class="btn btn-sm btn-primary"><i class="fas fa-plus me-1" aria-hidden="true"></i>{{ __('organizations.create') }}</RouterLink>
                        <RouterLink to="/organizations/suggestions" class="btn btn-sm btn-light"><i class="fas fa-lightbulb me-1" aria-hidden="true"></i>{{ __('organizations.review_suggestions') }}</RouterLink>
                    </div>
                </div>
                <div v-if="showFilter" class="row g-2 mb-3 align-items-end" data-test="filters">
                    <div class="col-md-3">
                        <TextField name="domain" :label="__('organizations.domains')" :value="filters.domain" :onChange="(v) => filters.domain = v" placeholder="acme.test" />
                    </div>
                    <div class="col-md-3">
                        <label class="form-label fw-bold" for="has_external">{{ __('organizations.filter_linked') }}</label>
                        <select id="has_external" v-model="filters.has_external" class="form-select mb-3">
                            <option value="">{{ __('organizations.any') }}</option>
                            <option value="1">{{ __('organizations.linked') }}</option>
                            <option value="0">{{ __('organizations.not_linked') }}</option>
                        </select>
                    </div>
                    <div class="col-md-3" data-test="sales-manager-filter">
                        <DynamicSelect
                            name="sales_manager"
                            :label="__('organizations.sales_manager')"
                            apiEndpoint="/search-admins"
                            optionLabel="name"
                            :value="filters.sales_manager"
                            :onChange="(v) => filters.sales_manager = v"
                        />
                    </div>
                    <div class="col-md-3 mb-3">
                        <action-button action="apply" :label="__('message.apply')" @click="applyFilters" />
                        <action-button action="reset" class="ms-2" :label="__('message.reset')" @click="resetFilters" />
                    </div>
                </div>

                <DataTable ref="dtRef" :url="'/organizations'" :dataColumns="columns" :option="tableOptions">
                    <template #bulk-actions>
                        <BulkActionIcons v-if="selected.length > 0" :actions="[
                            { key: 'delete', icon: 'fas fa-trash', label: __('message.Delete'), onClick: () => pendingBulkDelete = { ids: [...selected] } },
                        ]" />
                    </template>
                </DataTable>
            </div>
        </div>

        <DeleteModal
            v-if="pendingBulkDelete"
            :showModal="true"
            :onClose="() => pendingBulkDelete = null"
            deleteUrl="/organizations"
            :deleteData="pendingBulkDelete"
            :message="__(pendingBulkDelete.ids.length === 1 ? 'organizations.delete_selected_confirm_one' : 'organizations.delete_selected_confirm', { count: pendingBulkDelete.ids.length })"
            :componentName="COMPONENT"
            @deleted="() => { pendingBulkDelete = null; selected.splice(0); dtRef?.refresh() }"
        />
    </div>
</template>

<script setup>
import { h, onMounted, reactive, ref } from 'vue'
import http from '@/plugins/axios'
import { RouterLink } from 'vue-router'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'
import BulkActionIcons from '@/components/Reusable/BulkActionIcons.vue'
import { useTableSelection } from '@/core/composables/useTableSelection'
import { useDateTime } from '@/core/composables/useDateTime'
import { makeRequestAdapter } from '@/helpers/tableUtils'
import { externalRefLabel } from './organizationUtils.js'

const COMPONENT = 'organizations-index'
const { formatDate } = useDateTime()

const dtRef = ref(null)
const { selected, allSelected, toggleRow, toggleAll } = useTableSelection(dtRef)
const showFilter = ref(false)
const pendingBulkDelete = ref(null)
// null until known; false shows the first-visit guidance.
const hasAny = ref(null)

onMounted(async () => {
    try {
        const res = await http.get('/organizations', { params: { limit: 1 } })
        hasAny.value = (res.data?.data?.total ?? 0) > 0
    } catch {
        hasAny.value = null
    }
})

const EMPTY_FILTERS = { domain: '', has_external: '', sales_manager: null }
const filters = reactive({ ...EMPTY_FILTERS })
const activeFilters = ref({})

function applyFilters() {
    // The sales manager picker holds {id, name}; the list filters on its id.
    const { sales_manager: salesManager, ...rest } = filters
    const params = { ...rest, sales_manager_id: salesManager?.id ?? '' }
    activeFilters.value = Object.fromEntries(Object.entries(params).filter(([, v]) => v !== '' && v !== null))
    dtRef.value?.refresh()
}

function resetFilters() {
    Object.assign(filters, EMPTY_FILTERS)
    activeFilters.value = {}
    dtRef.value?.refresh()
}

const columns = ['select', 'name', 'domains', 'members_count', 'account_manager', 'sales_manager', 'linked', 'created_at']

const tableOptions = reactive({
    headings: {
        select: () => h('input', { type: 'checkbox', checked: allSelected.value, onChange: toggleAll, 'aria-label': __('message.select_all') }),
        name: __('organizations.name'),
        domains: __('organizations.domains'),
        members_count: __('organizations.members_count'),
        account_manager: __('organizations.account_manager'),
        sales_manager: __('organizations.sales_manager'),
        linked: __('organizations.filter_linked'),
        created_at: __('message.created_at'),
    },
    templates: {
        select: (f, row) => h('input', { type: 'checkbox', checked: selected.value.includes(row.id), onChange: () => toggleRow(row.id), 'aria-label': __('organizations.select_named', { name: row.name }) }),
        name: (f, row) => h(RouterLink, { to: `/organizations/${row.id}` }, () => row.name),
        domains: (f, row) => row.domains?.length ? row.domains.join(', ') : '—',
        members_count: (f, row) => String(row.members_count ?? 0),
        account_manager: (f, row) => row.account_manager?.name || '—',
        sales_manager: (f, row) => row.sales_manager?.name || '—',
        linked: (f, row) => row.external_refs?.length
            ? h('span', { class: 'badge bg-success' }, row.external_refs.map(externalRefLabel).join(', '))
            : h('span', { class: 'badge bg-secondary' }, __('organizations.not_linked')),
        created_at: (f, row) => row.created_at ? formatDate(row.created_at) : '—',
    },
    sortable: ['name', 'members_count', 'created_at'],
    filterable: true,
    requestAdapter: makeRequestAdapter('name', activeFilters),
    orderBy: { column: 'name', ascending: true },
})
</script>
