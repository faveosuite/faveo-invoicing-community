<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ __('organizations.all_organizations') }}</h4>
                <div class="card-tools">
                    <button class="btn btn-tool" data-test="toggle-filter" v-tooltip="__('message.filter')" @click="showFilter = !showFilter">
                        <i class="fas fa-filter"></i>
                    </button>
                    <router-link to="/organizations/suggestions" class="btn btn-tool" v-tooltip="__('organizations.suggestions')">
                        <i class="fas fa-lightbulb"></i>
                    </router-link>
                    <router-link to="/organizations/create" class="btn btn-tool" v-tooltip="__('organizations.create')">
                        <i class="fas fa-plus fw-bold"></i>
                    </router-link>
                </div>
            </div>

            <div class="card-body">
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
            :message="__('organizations.delete_selected_confirm', { count: pendingBulkDelete.ids.length })"
            :componentName="COMPONENT"
            @deleted="() => { pendingBulkDelete = null; selected.splice(0); dtRef?.refresh() }"
        />
    </div>
</template>

<script setup>
import { h, reactive, ref } from 'vue'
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

const filters = reactive({ domain: '', has_external: '' })
const activeFilters = ref({})

function applyFilters() {
    activeFilters.value = Object.fromEntries(Object.entries(filters).filter(([, v]) => v !== '' && v !== null))
    dtRef.value?.refresh()
}

function resetFilters() {
    Object.assign(filters, { domain: '', has_external: '' })
    activeFilters.value = {}
    dtRef.value?.refresh()
}

const columns = ['select', 'name', 'domains', 'members_count', 'account_manager', 'linked', 'created_at']

const tableOptions = reactive({
    headings: {
        select: () => h('input', { type: 'checkbox', checked: allSelected.value, onChange: toggleAll, 'aria-label': 'select all' }),
        name: __('organizations.name'),
        domains: __('organizations.domains'),
        members_count: __('organizations.members_count'),
        account_manager: __('organizations.account_manager'),
        linked: __('organizations.filter_linked'),
        created_at: __('message.created_at'),
    },
    templates: {
        select: (f, row) => h('input', { type: 'checkbox', checked: selected.value.includes(row.id), onChange: () => toggleRow(row.id) }),
        name: (f, row) => h(RouterLink, { to: `/organizations/${row.id}` }, () => row.name),
        domains: (f, row) => row.domains?.length ? row.domains.join(', ') : '—',
        members_count: (f, row) => String(row.members_count ?? 0),
        account_manager: (f, row) => row.account_manager?.name || '—',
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
