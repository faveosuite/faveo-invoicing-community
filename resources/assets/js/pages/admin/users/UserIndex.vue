<template>
    <div>
        <AppAlert componentName="users-index" />
    <div class="card card-light">
        <div class="card-header">
            <h4 class="card-title">{{ __('message.all-contacts') }}</h4>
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
                    :disabled="exporting"
                    @click="exportAll"
                >
                    <i class="fas fa-paper-plane"></i>
                </button>
                <router-link
                    to="/users/create"
                    class="btn btn-tool"
                    v-tooltip="__('message.create_new_user')"
                >
                    <i class="fas fa-plus fw-bold"></i>
                </router-link>
            </div>
        </div>

        <div class="card-body">
            <UserFilter
                :show="showFilter"
                :baseUrl="baseUrl"
                :initialValues="activeFilters"
                @apply="onFilterApply"
                @reset="onFilterReset"
                @close="showFilter = false"
            />
            <output v-if="activeFilters.organization_id" class="alert alert-light border d-flex flex-wrap align-items-center gap-2 py-2" data-test="org-filter-banner">
                <i class="fas fa-building text-muted" aria-hidden="true"></i>
                <!-- A deleted or unknown organisation is said in words, never shown as a bare "#96". -->
                <span v-if="filterOrganizationMissing" data-test="org-filter-missing">{{ __('organizations.filter_organization_missing') }}</span>
                <span v-else>
                    {{ __('organizations.showing_members_of') }}
                    <RouterLink :to="`/organizations/${activeFilters.organization_id}`">{{ filterOrganizationName || '…' }}</RouterLink>
                </span>
                <button type="button" class="btn btn-xs btn-light ms-auto" data-test="clear-org-filter" @click="clearOrganizationFilter">{{ __('organizations.clear_organization_filter') }}</button>
            </output>
            <DataTable
                ref="dtRef"
                :url="apiUrl"
                :dataColumns="columns"
                :option="tableOptions"
            >
                <template #table-tools>
                    <ColumnSelector
                        :entityType="'users'"
                        :labels="columnLabels"
                        :componentName="COMPONENT"
                        @change="onColumnsChange"
                    />
                </template>
                <template #bulk-actions>
                    <BulkActionIcons v-if="selectedUsers.length > 0" :actions="[
                        { key: 'export', icon: 'fas fa-paper-plane', label: __('message.export_selected_records'), onClick: bulkExport },
                        { key: 'suspend', icon: 'fas fa-trash', label: __('message.Suspend'), onClick: confirmBulkDelete },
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
        :deleteUrl="`${baseUrl}/users`"
        :deleteData="pendingBulkDelete"
        :title="__('message.Suspend')"
        :message="__('message.suspend_selected_users_confirm', { count: pendingBulkDelete.user_ids.length })"
        :btnLabel="__('message.Suspend')"
        :componentName="COMPONENT"
        @deleted="() => { pendingBulkDelete = null; selectedUsers = []; dtRef?.refresh() }"
    />
</template>

<script setup>
import { h, ref, reactive, watch, withDirectives } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { vTooltip } from 'floating-vue'

import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { useDateTime } from '@/core/composables/useDateTime'
import UserTableActions from './components/UserTableActions.vue'
import UserFilter from './components/UserFilter.vue'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'
import ColumnSelector from '@/components/Reusable/ColumnSelector.vue'
import BulkActionIcons from '@/components/Reusable/BulkActionIcons.vue'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import { useTableSelection } from '@/core/composables/useTableSelection'
import { makeRequestAdapter } from '@/helpers/tableUtils'
import OrganizationChips from '../organizations/components/OrganizationChips.vue'

const { formatDate } = useDateTime()

const COMPONENT = 'users-index'

const baseUrl = useBaseUrl()
const apiUrl = `/users`
const route = useRoute()
const router = useRouter()

const dtRef = ref(null)
const { selected: selectedUsers, allSelected, toggleRow, toggleAll } = useTableSelection(dtRef)
const showFilter = ref(false)

const allowedUserFilters = ['company', 'country', 'role', 'position', 'reg_from', 'reg_till', 'actmanager', 'salesmanager', 'mobile_verified', 'email_verified', 'is_2fa_enabled', 'organization_id']

function parseUserQuery(query) {
    const params = {}
    allowedUserFilters.forEach(k => { if (query[k]) params[k] = query[k] })
    return params
}

const activeFilters = ref(parseUserQuery(route.query))
const exporting = ref(false)
const pendingBulkDelete = ref(null)

// Skip the change caused by navigating away (the route updates before this page unmounts).
const ownPath = route.path
watch(() => route.query, (newQuery) => {
    if (route.path !== ownPath) return
    activeFilters.value = parseUserQuery(newQuery)
    dtRef.value?.refresh()
}, { deep: true })

// The address bar follows the filters (so it never claims a filter the list no longer applies);
// when it changes, the route watcher above reloads the table, otherwise reload it here.
function setFilters(params) {
    activeFilters.value = params
    const filters = Object.fromEntries(Object.entries(params).map(([k, v]) => [k, String(v)]))
    const others = Object.fromEntries(Object.entries(route.query).filter(([k]) => !allowedUserFilters.includes(k)))
    const same = (a, b) => JSON.stringify(Object.entries(a).sort()) === JSON.stringify(Object.entries(b).sort())
    if (!same(parseUserQuery(route.query), parseUserQuery(filters))) {
        router.replace({ query: { ...others, ...filters } })
        return
    }
    dtRef.value?.refresh()
}

function onFilterApply(params) {
    showFilter.value = false
    setFilters(params)
}

// The name of the organisation the list is narrowed to (from the filter or an organisation page link).
// Missing: the id is not a number, or the organisation was deleted or never existed (404).
const filterOrganizationName = ref('')
const filterOrganizationMissing = ref(false)
watch(() => activeFilters.value.organization_id, async (id) => {
    filterOrganizationName.value = ''
    filterOrganizationMissing.value = false
    if (!id) return
    if (!/^\d+$/.test(String(id))) {
        filterOrganizationMissing.value = true
        return
    }
    try {
        const res = await http.get(`/organizations/${id}`)
        if (activeFilters.value.organization_id !== id) return
        filterOrganizationName.value = res.data?.data?.name ?? ''
        filterOrganizationMissing.value = !filterOrganizationName.value
    } catch (e) {
        if (activeFilters.value.organization_id !== id) return
        filterOrganizationMissing.value = e?.response?.status === 404
        if (!filterOrganizationMissing.value) errorHandler(e, COMPONENT)
    }
}, { immediate: true })

function clearOrganizationFilter() {
    const rest = { ...activeFilters.value }
    delete rest.organization_id
    setFilters(rest)
}

function onFilterReset() {
    setFilters({})
}

async function exportAll() {
    if (exporting.value) return
    exporting.value = true
    try {
        const res = await http.get(`/export-users`, {
            params: { search_params: activeFilters.value, selected_columns: selectedReportColumns.value },
        })
        successHandler(res, COMPONENT)
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        exporting.value = false
    }
}

async function bulkExport() {
    if (!selectedUsers.value.length) return
    try {
        const res = await http.get(`/export-users`, {
            params: { search_params: { user_ids: selectedUsers.value }, selected_columns: selectedReportColumns.value },
        })
        successHandler(res, COMPONENT)
    } catch (e) {
        errorHandler(e, COMPONENT)
    }
}

function confirmBulkDelete() {
    if (!selectedUsers.value.length) return
    pendingBulkDelete.value = { user_ids: [...selectedUsers.value] }
}

// report_columns keys (type 'users') ↔ this table's internal column names.
const REPORT_TO_COL = {
    checkbox: 'select',
    name: 'name',
    email: 'email',
    mobile: 'mobile',
    country: 'country',
    created_at: 'created_at',
    active: 'account_info',
    action: 'action',
}

// Labels shown in the ColumnSelector dropdown (keyed by report_columns key).
const columnLabels = {
    name: __('message.name'),
    email: __('message.email'),
    mobile: __('message.mobile'),
    country: __('message.country'),
    created_at: __('message.registered_on'),
    active: __('message.account_info'),
}

const DEFAULT_COLUMNS = ['select', 'name', 'email', 'mobile', 'country', 'created_at', 'account_info', 'action']
const columns = ref([...DEFAULT_COLUMNS])

// Report_columns keys currently selected in the ColumnSelector — this is what
// gets sent to the export endpoint so the export matches what's on screen.
const selectedReportColumns = ref([])

// ColumnSelector emits ordered, visible report_columns keys — map them onto
// this table's column names so the DataTable shows/orders columns accordingly.
function onColumnsChange(reportKeys) {
    selectedReportColumns.value = reportKeys.filter(k => k !== 'checkbox' && k !== 'action')
    const mapped = reportKeys.map(k => REPORT_TO_COL[k]).filter(Boolean)
    columns.value = mapped.length ? mapped : [...DEFAULT_COLUMNS]
}

const statusIcon = (iconClass, active, activeTitle, inactiveTitle) =>
    withDirectives(
        h('i', { class: `${iconClass} ${active ? 'text-success' : 'text-danger'}` }),
        [[vTooltip, active ? activeTitle : inactiveTitle]],
    )

const tableOptions = reactive({
    headings: {
        select: () => h('input', {
            type: 'checkbox',
            checked: allSelected.value,
            onChange: toggleAll,
        }),
        name: __('message.name'),
        email: __('message.email'),
        mobile: __('message.mobile'),
        country: __('message.country'),
        created_at: __('message.registered_on'),
        account_info: __('message.account_info'),
        action: __('message.actions'),
    },

    columnsClasses: {
        select: 'dt-select',
        name: 'dt-name',
        email: 'dt-email',
        mobile: 'dt-mobile',
        country: 'dt-country',
        created_at: 'dt-date',
        action: 'dt-action',
    },

    templates: {
        select: (f, row) => h('input', {
            type: 'checkbox',
            checked: selectedUsers.value.includes(row.id),
            onChange: () => toggleRow(row.id),
        }),
        name: (f, row) => {
            const fullName = `${row.first_name ?? ''} ${row.last_name ?? ''}`.trim()
            const link = fullName && row.id ? h(RouterLink, { to: '/users/' + row.id }, () => fullName) : '—'
            // Staff list: the client's organisation(s) under the name, linking to each.
            if (!row.organizations?.length) return link
            return h('div', [link, h(OrganizationChips, { organizations: row.organizations, max: 2, class: 'mt-1' })])
        },
        email: (f, row) => {
            if (row.email && row.id) return h(RouterLink, { to: '/users/' + row.id }, () => row.email)
            return '—'
        },
        mobile: (f, row) => {
            if (!row.mobile?.trim()) return '—'
            const code = row.mobile_code?.trim()
            return code ? `+${code} ${row.mobile.trim()}` : row.mobile.trim()
        },
        country: (f, row) => row.country?.trim() || '—',
        created_at: (f, row) => row.created_at ? formatDate(row.created_at) : '—',
        account_info: (f, row) => h('div', { class: 'd-flex gap-2' }, [
            statusIcon('fas fa-envelope',              row.email_verified,  __('message.email_verified_tooltip'),  __('message.email_not_verified_tooltip')),
            statusIcon('fas fa-phone',                 row.mobile_verified, __('message.mobile_verified_tooltip'),           __('message.mobile_not_verified_tooltip')),
            statusIcon('fas fa-shield-halved',         row.is_2fa_enabled,  __('message.2fa_enabled_tooltip'),               __('message.2fa_not_enabled_tooltip')),
        ]),
        action: (f, row) => h(UserTableActions, {
            userId: row.id,
            baseUrl: baseUrl,
            onDeleted: () => dtRef.value?.refresh(),
        }),
    },

    sortable: ['name', 'email', 'mobile', 'country', 'created_at'],
    filterable: true,

    requestAdapter: (data) => ({ ...makeRequestAdapter('created_at', activeFilters)(data), with_organizations: 1 }),

    orderBy: { column: 'created_at', ascending: false },
})
</script>
